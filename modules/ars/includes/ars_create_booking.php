<?php
/**
 * ARS: create a reservation. This is the saving part of the New reservation page (booking_add.php), moved here
 * unchanged so the staff app (api/mobile/moves) creates a booking by exactly the same rules: availability check,
 * pricing and VAT, deposit, promo and discount, booking number, activity log and guest notification.
 *
 * $in uses the same keys as the New reservation form (unit_id, guest_id, check_in, check_out, num_guests,
 * rate_override, deposit_amount, pricing_mode, vat_mode, manual_total_amount, manual_discount_type / _value,
 * special_requests, internal_notes, booking_source, deposit_currency, deposit_fx_rate, ...).
 *
 * @return array{ok:bool,error:string,booking_id:?int,booking_number?:string}
 */

require_once __DIR__ . '/ars_helpers.php';
require_once __DIR__ . '/ars_availability.php';
require_once __DIR__ . '/ars_pricing.php';
require_once __DIR__ . '/ars_guest_notifications.php';
require_once __DIR__ . '/ars_permissions.php';
require_once __DIR__ . '/ars_financial_lock.php';
require_once __DIR__ . '/ars_activity.php';
require_once __DIR__ . '/ars_deposit.php';

if (!function_exists('ars_create_booking')) {
function ars_create_booking(PDO $conn, int $arsCompanyId, array $in, ?int $userId, array $settings): array
{
    $error = '';
    $newBookingId = null;
    $unitId       = (int)($in['unit_id'] ?? 0);
    $guestId      = (int)($in['guest_id'] ?? 0);
    $checkIn      = $in['check_in'] ?? '';
    $checkOut     = $in['check_out'] ?? '';
    $numGuests    = max(1, (int)($in['num_guests'] ?? 1));
    $rateOverride = ($in['rate_override'] ?? '') !== '' ? (float)$in['rate_override'] : null;
    $depositAmt   = max(0, (float)($in['deposit_amount'] ?? 0));
    $promoCode    = strtoupper(trim($in['promo_code'] ?? ''));
    $promoCodeId  = (int)($in['promo_code_id'] ?? 0);
    $promoDiscType = $in['promo_discount_type'] ?? '';
    $promoDiscVal  = (float)($in['promo_discount_value'] ?? 0);
    $promoMaxDiscAmt = ($in['promo_max_discount_amount'] ?? '') !== '' ? (float)$in['promo_max_discount_amount'] : null;
    $manualDiscType = $in['manual_discount_type'] ?? '';
    $manualDiscVal  = (float)($in['manual_discount_value'] ?? 0);
    $specialReqs  = trim($in['special_requests'] ?? '');
    $internalNote = trim($in['internal_notes'] ?? '');

    // Display-only rate shown on the booking page; never passed to pricing.
    $displayRateType = $in['display_rate_type'] ?? '';
    if (!in_array($displayRateType, ['nightly', 'weekly', 'monthly'], true)) {
        $displayRateType = '';
    }
    $displayRate = ($in['display_rate'] ?? '') !== '' ? max(0, (float)$in['display_rate']) : null;

    // Where the booking came from; a label only, never passed to pricing.
    $bookingSource = ($in['booking_source'] ?? '') === 'airbnb' ? 'airbnb' : 'direct';

    $pricingMode = $in['pricing_mode'] ?? 'nightly';
    if (!in_array($pricingMode, ['nightly', 'monthly_package', 'manual_total'], true)) {
        $pricingMode = 'nightly';
    }
    $vatMode = ars_normalize_vat_mode($in['vat_mode'] ?? 'exclusive');

    try {
        if ($unitId > 0) {
            ars_assert_unit_usable_for_ars($conn, $unitId, $arsCompanyId);
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
    $manualTotalAmount = max(0, (float)($in['manual_total_amount'] ?? 0));
    $isHistorical      = !empty($in['is_historical']);
    $historicalStatus  = $in['historical_status'] ?? 'confirmed';
    if (!in_array($historicalStatus, ['confirmed', 'checked_in', 'checked_out', 'completed'], true)) {
        $historicalStatus = 'confirmed';
    }

    if (!$unitId || !$guestId || !$checkIn || !$checkOut) {
        $error = 'All required fields must be filled.';
    } elseif ($checkOut <= $checkIn) {
        $error = 'Check-out must be after check-in.';
    } else {
        $nights = (int)((new DateTime($checkOut))->diff(new DateTime($checkIn))->days);
        if ($nights < 1) {
            $error = 'Minimum 1 night.';
        }
    }

    // The deposit can be taken in USD / EUR: typed in that currency, kept in AED at the rate given
    $depositCurrency = strtoupper(trim((string)($in['deposit_currency'] ?? 'AED'))) ?: 'AED';
    $depositFxAmount = null;
    $depositFxRate = null;
    if ($depositAmt > 0 && $depositCurrency !== 'AED') {
        $depositFxRate = round((float)($in['deposit_fx_rate'] ?? 0), 6);
        if (!isset(ars_deposit_currencies()[$depositCurrency])) {
            $error = $error ?: 'Choose AED, USD or EUR for the security deposit.';
        } elseif ($depositFxRate <= 0) {
            $error = $error ?: 'Enter the exchange rate for the security deposit: how many AED for 1 ' . $depositCurrency . '.';
        } else {
            $depositFxAmount = round($depositAmt, 2);
            $depositAmt = round($depositFxAmount * $depositFxRate, 2);
        }
    } else {
        $depositCurrency = 'AED';
    }

    if (!$error && !$isHistorical) {
        try {
            $minStayErr = ars_validate_minimum_stay($conn, $arsCompanyId, $unitId, $checkIn, $checkOut, $nights);
            if ($minStayErr) {
                $error = $minStayErr;
            }
        } catch (Exception $e) {
            $error = 'Pricing rule validation error: ' . $e->getMessage();
        }
    }

    if (!$error) {
        try {
            $conn->beginTransaction();
            $conn->prepare("SELECT id FROM re_units WHERE id = ? FOR UPDATE")->execute([$unitId]);

            if (!$isHistorical) {
                $avail = ars_check_availability($conn, $unitId, $checkIn, $checkOut);
                if (!$avail['available']) {
                    $conn->rollBack();
                    $conflictLabels = array_map(fn($c) => $c['label'], $avail['conflicts']);
                    $error = 'Unit not available: ' . implode(', ', $conflictLabels);
                }
            }

            if (!$error) {
                $stmt = $conn->prepare("SELECT nightly_rate, COALESCE(monthly_rate, 0) AS monthly_rate FROM re_units WHERE id = ?");
                $stmt->execute([$unitId]);
                $ur        = $stmt->fetch(PDO::FETCH_ASSOC);
                $baseRate  = (float)($ur['nightly_rate'] ?? 0);
                $monthlyRt = (float)($ur['monthly_rate'] ?? 0);

                $discountParam = [];
                if ($promoCodeId && $promoCode && $promoDiscVal > 0) {
                    $discountParam = [
                        'type' => 'promo', 'discount_type' => $promoDiscType,
                        'discount_value' => $promoDiscVal, 'max_discount_amount' => $promoMaxDiscAmt,
                        'promo_id' => $promoCodeId, 'label' => $promoCode,
                    ];
                } elseif ($manualDiscType && $manualDiscVal > 0) {
                    $discountParam = [
                        'type' => 'manual', 'discount_type' => $manualDiscType,
                        'discount_value' => $manualDiscVal,
                        'label' => 'Manual ' . ($manualDiscType === 'percentage' ? $manualDiscVal . '%' : 'AED ' . number_format($manualDiscVal, 2)),
                    ];
                }

                $pricing = ars_calculate_booking_price_v3(
                    $conn,
                    $arsCompanyId,
                    $unitId,
                    $baseRate,
                    $monthlyRt,
                    $nights,
                    $checkIn,
                    $checkOut,
                    $pricingMode === 'nightly' ? $rateOverride : null,
                    [],
                    (float) $settings['default_vat_rate'],
                    $discountParam,
                    [
                        'pricing_mode'         => $pricingMode,
                        'vat_mode'             => $vatMode,
                        'entered_amount'       => $manualTotalAmount,
                        'skip_length_discount' => true,
                    ]
                );

                if (!empty($pricing['calc_error'])) {
                    $conn->rollBack();
                    $error = $pricing['calc_error'];
                } else {
                    $bookingNumber = generateBookingNumber($conn, $arsCompanyId);
                    $newStatus     = $isHistorical ? $historicalStatus : 'pending';
                    $expiresAt     = $newStatus === 'pending'
                        ? date('Y-m-d H:i:s', strtotime('+' . (int) $settings['pending_expiry_hours'] . ' hours'))
                        : null;
                    $depStatus = $depositAmt > 0 ? 'pending' : 'none';

                    $lengthDiscAmt    = $pricing['length_discount_amount'] ?? 0;
                    $lengthDiscLabel  = $pricing['length_discount'] ? ($pricing['length_discount']['rule_name'] ?? null) : null;
                    $rulesAppliedJson = !empty($pricing['rules_applied']) ? json_encode($pricing['rules_applied']) : null;

                    $bDiscountType    = $pricing['discount_type'] ?? 'none';
                    $bDiscountLabel   = $pricing['discount_label'] ?? null;
                    $bDiscountPercent = $pricing['discount_percent'] ?? 0;
                    $bDiscountAmount  = $pricing['discount_amount'] ?? 0;
                    $bPromoCodeId     = $pricing['discount_promo_id'] ?? null;

                    $enteredStored = $pricing['entered_amount'] !== null ? $pricing['entered_amount'] : null;

                    $conn->prepare("
                        INSERT INTO ars_bookings
                            (company_id, unit_id, guest_id, booking_number, check_in, check_out, nights, num_guests,
                             status, nightly_rate, rate_override, subtotal, extras_total, vat_rate, vat_amount, net_amount,
                             length_discount_amount, length_discount_label, pricing_rules_applied,
                             pricing_mode, vat_mode, entered_amount,
                             discount_type, discount_label, discount_percent, discount_amount, promo_code_id,
                             total_amount, paid_amount, balance_due, payment_status, expires_at,
                             deposit_amount, deposit_status, deposit_currency, deposit_currency_amount, deposit_fx_rate, is_historical,
                             special_requests, internal_notes, created_by)
                        VALUES (
                            ?,?,?,?,?,?,?,?,
                            ?,?,?,?,0.00,?,?,?,
                            ?,?,?,
                            ?,?,?,
                            ?,?,?,?,?,
                            ?,?,?, 'unpaid', ?,
                            ?,?,?,?,?,?,?,?,?
                        )
                    ")->execute([
                        $arsCompanyId, $unitId, $guestId, $bookingNumber, $checkIn, $checkOut, $nights, $numGuests,
                        $newStatus,
                        $pricing['effective_rate'],
                        $pricingMode === 'nightly' ? $rateOverride : null,
                        $pricing['subtotal'],
                        $pricing['vat_rate'],
                        $pricing['vat_amount'],
                        $pricing['net_amount'],
                        $lengthDiscAmt, $lengthDiscLabel, $rulesAppliedJson,
                        $pricingMode, $vatMode, $enteredStored,
                        $bDiscountType, $bDiscountLabel, $bDiscountPercent, $bDiscountAmount, $bPromoCodeId ?: null,
                        $pricing['total_amount'], 0.00, $pricing['total_amount'], $expiresAt,
                        $depositAmt, $depStatus, $depositFxAmount !== null ? $depositCurrency : 'AED', $depositFxAmount, $depositFxAmount !== null ? $depositFxRate : null,
                        $isHistorical ? 1 : 0,
                        $specialReqs ?: null, $internalNote ?: null, $userId,
                    ]);

                    if ($bPromoCodeId) {
                        ars_increment_promo_usage($conn, $bPromoCodeId);
                    }
                    $newBookingId = (int) $conn->lastInsertId();
                    if ($displayRateType !== '' || $displayRate !== null) {
                        // Separate statement so the booking is still created if the display columns are missing.
                        try {
                            $conn->prepare("UPDATE ars_bookings SET display_rate_type = ?, display_rate = ? WHERE id = ? AND company_id = ?")
                                ->execute([$displayRateType ?: null, $displayRate, $newBookingId, $arsCompanyId]);
                        } catch (PDOException $e) {
                            error_log('ARS display rate not saved: ' . $e->getMessage());
                        }
                    }
                    if ($bookingSource !== 'direct') {
                        // Separate statement so the booking is still created if the source column is missing.
                        try {
                            $conn->prepare("UPDATE ars_bookings SET booking_source = ? WHERE id = ? AND company_id = ?")
                                ->execute([$bookingSource, $newBookingId, $arsCompanyId]);
                        } catch (PDOException $e) {
                            error_log('ARS booking source not saved: ' . $e->getMessage());
                        }
                    }
                    try {
                        require_once __DIR__ . '/../../../includes/AuditService.php';
                        AuditService::logEvent([
                            'action' => 'booking_created',
                            'module' => 'ars',
                            'company_id' => $arsCompanyId,
                            'object_type' => 'ars_bookings',
                            'object_id' => (string)$newBookingId,
                            'object_ref' => $bookingNumber ?: ('Booking #' . $newBookingId),
                            'summary' => 'Created booking ' . ($bookingNumber ?: ('#' . $newBookingId)),
                            'source' => 'user',
                            'success' => true,
                        ]);
                    } catch (Throwable $ignored) {}

                    if ($isHistorical && $newStatus === 'completed') {
                        $conn->prepare("
                            UPDATE ars_guests SET total_bookings = total_bookings + 1, total_spent = total_spent + ?
                            WHERE id = ? AND company_id = ?
                        ")->execute([(float) $pricing['total_amount'], $guestId, $arsCompanyId]);
                    }

                    $journalOk = true;
                    $journalErr = '';
                    if ($isHistorical && in_array($newStatus, ['confirmed', 'checked_in', 'checked_out', 'completed'], true)) {
                        require_once __DIR__ . '/ars_accounting.php';
                        $bRowStmt = $conn->prepare("SELECT * FROM ars_bookings WHERE id = ? AND company_id = ?");
                        $bRowStmt->execute([$newBookingId, $arsCompanyId]);
                        $bookingRow = $bRowStmt->fetch(PDO::FETCH_ASSOC);
                        if ($bookingRow) {
                            $jr = ars_post_booking_revenue($conn, $bookingRow, $userId);
                            if (empty($jr['success'])) {
                                $journalOk = false;
                                $journalErr = $jr['error'] ?? 'Could not post revenue journal.';
                            } else {
                                $bRowStmt->execute([$newBookingId, $arsCompanyId]);
                                $bookingRow = $bRowStmt->fetch(PDO::FETCH_ASSOC) ?: $bookingRow;
                                ars_booking_engage_financial_lock(
                                    $conn,
                                    $bookingRow,
                                    'Historical booking revenue posted',
                                    $userId,
                                    'invoice_created'
                                );
                            }
                        }
                    }

                    if (!$journalOk) {
                        $conn->rollBack();
                        $error = $journalErr;
                    } else {
                        $conn->commit();
                        ars_booking_activity_log($conn, [
                            'company_id' => $arsCompanyId,
                            'booking_id' => $newBookingId,
                            'booking_number' => $bookingNumber,
                            'event_category' => 'operational',
                            'event_type' => 'booking_created',
                            'title' => 'Booking created',
                            'new_value' => $newStatus,
                            'created_by' => $userId,
                        ]);
                        if (!$isHistorical) {
                            try {
                                $bNotify = $conn->prepare('SELECT * FROM ars_bookings WHERE id = ? LIMIT 1');
                                $bNotify->execute([$newBookingId]);
                                $bookingNotify = $bNotify->fetch(PDO::FETCH_ASSOC) ?: [];
                                if ($bookingNotify) {
                                    ars_guest_notification_create($conn, [
                                        'company_id' => $arsCompanyId,
                                        'guest_id' => $guestId,
                                        'booking_id' => $newBookingId,
                                        'event_type' => 'booking_created',
                                        'title' => 'Booking created',
                                        'message' => 'Your booking ' . $bookingNumber . ' has been created.',
                                        'cta_route' => '/guest/bookings/' . $newBookingId,
                                    ]);
                                    ars_guest_notifications_schedule_booking_reminders($conn, $bookingNotify);
                                }
                            } catch (Throwable $e) {
                                error_log('ARS booking created notification failed: ' . $e->getMessage());
                            }
                        }
                        return ['ok' => true, 'error' => '', 'booking_id' => $newBookingId, 'booking_number' => $bookingNumber];
                    }
                }
            }
        } catch (PDOException $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            $error = 'Database error: ' . $e->getMessage();
        }
    }

    return ['ok' => false, 'error' => $error ?: 'The booking was not created.', 'booking_id' => null];
}
}

<?php
/**
 * Check a guest out: the one place that does it, for the booking page (ajax_booking_actions.php, action "checkout")
 * and for the staff app's move-out. The caller has already checked the booking is checked in and, for a long stay,
 * that the keys are back. Planned check-out, nights and totals are not touched (no stay refund, BR-ARS-OPS-001).
 *
 * @param callable $audit function (string $action, string $summary): void
 * @return array{success:bool,error?:string,cleaning?:mixed,is_early_checkout?:bool,actual_check_out?:string,planned_check_out?:string}
 */
function ars_booking_check_out(PDO $conn, int $companyId, array $booking, string $actualOut, ?int $userId, callable $audit): array
{
    $bookingId = (int)$booking['id'];
    require_once __DIR__ . '/ars_early_checkout.php';
    ars_early_checkout_ensure_schema($conn);

    // Staff may check out after the day the guest actually left (an off
    // day, say), so the date can be typed; it defaults to today.
    $todayOut = (new DateTime('now', new DateTimeZone('Asia/Dubai')))->format('Y-m-d');
    $actualOut = trim($actualOut);
    if ($actualOut === '') {
        $actualOut = $todayOut;
    }
    $dOut = DateTime::createFromFormat('Y-m-d', $actualOut);
    if (!$dOut || $dOut->format('Y-m-d') !== $actualOut) {
        return ['success' => false, 'error' => 'Choose a valid check-out date.'];
    }
    if ($actualOut > $todayOut) {
        return ['success' => false, 'error' => 'Check-out date cannot be in the future.'];
    }
    if ($actualOut < (string)$booking['check_in']) {
        return ['success' => false, 'error' => 'Check-out date cannot be before check-in.'];
    }
    $plannedOut = ars_booking_planned_check_out($booking);
    $isEarly = ars_checkout_would_be_early($booking, $actualOut);

    // Do not change planned check_out / nights / totals (no stay refund — BR-ARS-OPS-001).
    $conn->prepare("
        UPDATE ars_bookings SET
            status = 'checked_out',
            actual_check_out = ?,
            is_early_checkout = ?,
            updated_at = NOW()
        WHERE id = ? AND company_id = ?
    ")->execute([$actualOut, $isEarly ? 1 : 0, $bookingId, $companyId]);

    $booking['actual_check_out'] = $actualOut;
    $booking['is_early_checkout'] = $isEarly ? 1 : 0;
    $booking['status'] = 'checked_out';

    $audit('status_change', 'Checked out booking ' . ($booking['booking_number'] ?? ('#' . $bookingId))
        . ($isEarly ? (' (early; actual ' . $actualOut . ', planned ' . $plannedOut . '; no stay refund)') : ''));

    $cleanResult = null;
    $settings = getArsSettings($conn, $companyId);
    if (!empty($settings['cleaning_company_id'])) {
        require_once __DIR__ . '/ars_cleaning_trigger.php';
        $stmt = $conn->prepare("SELECT * FROM re_units WHERE id = ?");
        $stmt->execute([$booking['unit_id']]);
        $unit = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($unit) {
            // The cleaning is still to be done, so its work order is dated
            // today even when the check-out itself is backdated.
            $cleanResult = ars_trigger_checkout_cleaning($conn, array_merge($booking, ['actual_check_out' => $todayOut]), $unit, $settings, $userId);
        } else {
            $cleanResult = [
                'success' => false,
                'order_id' => null,
                'error' => 'Unit not found for cleaning work order.',
                'service_date' => $actualOut,
                'is_early_checkout' => $isEarly,
            ];
        }
    } else {
        $cleanResult = [
            'success' => false,
            'order_id' => null,
            'error' => 'No cleaning company configured in ARS settings.',
            'service_date' => $actualOut,
            'is_early_checkout' => $isEarly,
        ];
    }

    ars_booking_activity_log($conn, [
        'company_id' => $companyId,
        'booking_id' => $bookingId,
        'booking_number' => $booking['booking_number'] ?? null,
        'event_category' => 'operational',
        'event_type' => $isEarly ? 'early_check_out' : 'check_out',
        'title' => $isEarly ? 'Guest checked out early' : 'Guest checked out',
        'description' => $isEarly
            ? ('Actual ' . $actualOut . '; planned ' . $plannedOut . '. No stay refund for unused nights.')
            : null,
        'previous_value' => 'checked_in',
        'new_value' => 'checked_out',
        'meta' => [
            'actual_check_out' => $actualOut,
            'planned_check_out' => $plannedOut,
            'is_early_checkout' => $isEarly,
            'stay_refund' => false,
        ],
        'created_by' => $userId,
    ]);

    // Dedicated Timeline event so operators can confirm HK WO creation (filter: Housekeeping).
    $cleanOk = !empty($cleanResult['success']) && !empty($cleanResult['order_id']);
    $serviceDate = (string)($cleanResult['service_date'] ?? $actualOut);
    $unitLabel = trim((string)($cleanResult['unit_label'] ?? ''));
    if ($cleanOk) {
        $hkDesc = 'Work order #' . (int)$cleanResult['order_id']
            . ' created for service date ' . $serviceDate
            . ($unitLabel !== '' ? (' · Unit ' . $unitLabel) : '')
            . ($isEarly ? ' (early checkout)' : '')
            . (!empty($cleanResult['worker_name']) ? ('. Assigned: ' . $cleanResult['worker_name']) : '')
            . '.';
        ars_booking_activity_log($conn, [
            'company_id' => $companyId,
            'booking_id' => $bookingId,
            'booking_number' => $booking['booking_number'] ?? null,
            'event_category' => 'housekeeping',
            'event_type' => 'cleaning_order_created',
            'title' => 'Cleaning work order created',
            'description' => $hkDesc,
            'related_entity_type' => 'housekeeping_order',
            'related_entity_id' => (int)$cleanResult['order_id'],
            'related_document_number' => 'WO #' . (int)$cleanResult['order_id'],
            'status' => 'confirmed',
            'source' => 'system',
            'dedupe_key' => 'cleaning_wo_checkout_' . $bookingId . '_' . (int)$cleanResult['order_id'],
            'meta' => [
                'cleaning' => $cleanResult,
                'service_date' => $serviceDate,
                'is_early_checkout' => $isEarly,
            ],
            'created_by' => $userId,
        ]);
    } else {
        ars_booking_activity_log($conn, [
            'company_id' => $companyId,
            'booking_id' => $bookingId,
            'booking_number' => $booking['booking_number'] ?? null,
            'event_category' => 'housekeeping',
            'event_type' => 'cleaning_order_failed',
            'title' => 'Cleaning work order not created',
            'description' => (string)($cleanResult['error'] ?? 'Cleaning order was not created.'),
            'status' => 'failed',
            'source' => 'system',
            'dedupe_key' => 'cleaning_wo_checkout_fail_' . $bookingId . '_' . $actualOut,
            'meta' => [
                'cleaning' => $cleanResult,
                'is_early_checkout' => $isEarly,
            ],
            'created_by' => $userId,
        ]);
    }

    return [
        'success' => true,
        'cleaning' => $cleanResult,
        'is_early_checkout' => $isEarly,
        'actual_check_out' => $actualOut,
        'planned_check_out' => $plannedOut,
    ];
}

/**
 * Check a guest in: the one place that does it, for the booking page and the staff app's move-in. The caller has
 * already checked the booking is confirmed and, for a long stay, that the keys are handed over.
 *
 * @param callable $audit function (string $action, string $summary): void
 */
function ars_booking_check_in(PDO $conn, int $companyId, array $booking, ?int $userId, callable $audit): void
{
    $bookingId = (int)$booking['id'];
    $conn->prepare("UPDATE ars_bookings SET status = 'checked_in', updated_at = NOW() WHERE id = ? AND company_id = ?")
        ->execute([$bookingId, $companyId]);
    ars_booking_activity_log($conn, [
        'company_id' => $companyId,
        'booking_id' => $bookingId,
        'booking_number' => $booking['booking_number'] ?? null,
        'event_category' => 'operational',
        'event_type' => 'check_in',
        'title' => 'Guest checked in',
        'previous_value' => 'confirmed',
        'new_value' => 'checked_in',
        'created_by' => $userId,
    ]);
    $audit('status_change', 'Checked in booking ' . ($booking['booking_number'] ?? ('#' . $bookingId)));
}

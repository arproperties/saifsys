<?php
/**
 * Booking Calendar — Airbnb-style multicalendar.
 *
 * Rows are units, columns are days. Every reservation renders as ONE continuous
 * pill that starts mid-way through the check-in day and ends mid-way through the
 * check-out day, so back-to-back stays interlock the way they do on Airbnb.
 * Free nights show the applicable nightly rate; blocked nights show the hatch.
 */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/includes/ars_helpers.php';
require_once __DIR__ . '/includes/ars_availability.php';
require_once __DIR__ . '/includes/ars_permissions.php';
require_once __DIR__ . '/includes/ars_shell.php';
require_once __DIR__ . '/includes/ars_ds.php';
require_once __DIR__ . '/includes/ars_pricing.php';
require_once __DIR__ . '/includes/ars_early_checkout.php';
require_once __DIR__ . '/includes/ars_payment_plan.php';
require_once __DIR__ . '/includes/ars_booking_balance.php';
require_once __DIR__ . '/includes/ars_calendar_settings.php';
require_once __DIR__ . '/includes/ars_unit_moves.php';
require_once __DIR__ . '/includes/ars_calendar_info.php';
require_once __DIR__ . '/includes/ars_permissions.php';
require_once __DIR__ . '/includes/ars_unit_tags.php';
require_once __DIR__ . '/includes/ars_booking_status.php';
require_once __DIR__ . '/includes/ars_booking_status_files.php';

$arsCompanyId = arsPageAuth($conn);
$brand = getBrandSettings($conn);
expirePendingBookings($conn, $arsCompanyId);
ars_early_checkout_ensure_schema($conn);

$year = (int)($_GET['year'] ?? date('Y'));
$month = (int)($_GET['month'] ?? date('n'));
if ($month < 1) {
    $month = 12;
    $year--;
}
if ($month > 12) {
    $month = 1;
    $year++;
}

$firstDay = sprintf('%04d-%02d-01', $year, $month);
$daysInMonth = (int)date('t', strtotime($firstDay));
$monthLabel = date('F Y', strtotime($firstDay));
$monthShort = date('M Y', strtotime($firstDay));
$monthEnd = date('Y-m-t', strtotime($firstDay));
$monthEndExclusive = date('Y-m-d', strtotime($monthEnd . ' +1 day'));
$todayStr = date('Y-m-d');

$prevMonth = $month - 1;
$prevYear = $year;
if ($prevMonth < 1) {
    $prevMonth = 12;
    $prevYear--;
}
$nextMonth = $month + 1;
$nextYear = $year;
if ($nextMonth > 12) {
    $nextMonth = 1;
    $nextYear++;
}

$currency = 'AED';
$curStmt = $conn->prepare('SELECT currency FROM ars_company_settings WHERE company_id = ? LIMIT 1');
$curStmt->execute([$arsCompanyId]);
$curVal = $curStmt->fetchColumn();
if ($curVal) {
    $currency = (string)$curVal;
}

$units = ars_fetch_short_term_units($conn, $arsCompanyId);

$unitMaps = [];
$nightlyByUnit = [];
foreach ($units as $u) {
    $uid = (int)$u['id'];
    $unitMaps[$uid] = ars_unit_month_availability($conn, $uid, $year, $month);

    $rates = [];
    $baseRate = (float)($u['nightly_rate'] ?? 0);
    if ($baseRate > 0) {
        foreach (ars_get_nightly_breakdown($conn, $arsCompanyId, $uid, $firstDay, $monthEndExclusive, $baseRate) as $night) {
            $rates[(string)$night['date']] = (float)$night['rate'];
        }
    }
    $nightlyByUnit[$uid] = $rates;
}

$occEndSql = 'COALESCE(b.actual_check_out, b.check_out)';
$bookingsByUnit = [];
$stmt = $conn->prepare("
    SELECT b.id, b.unit_id, b.booking_number, b.check_in, b.check_out, b.actual_check_out, b.is_early_checkout, b.status,
           b.balance_due, b.total_amount, b.paid_amount, b.payment_status, b.booking_source, b.channel_ref, b.pricing_mode,
           b.display_rate_type, b.display_rate, b.deposit_amount,
           {$occEndSql} AS occupancy_end,
           g.first_name, g.last_name, g.phone AS guest_phone
    FROM ars_bookings b
    LEFT JOIN ars_guests g ON g.id = b.guest_id
    WHERE b.company_id = ? AND b.status NOT IN ('cancelled','expired')
      AND b.check_in <= ? AND {$occEndSql} >= ?
    ORDER BY b.check_in
");
$stmt->execute([$arsCompanyId, $monthEnd, $firstDay]);
$calRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
// Balances as the booking page shows them (invoices / typed totals, not the
// saved column). On a monthly plan only months whose date has come are due, so
// the bar goes red for money due now, not for months still to come.
$calRows = ars_booking_rows_apply_balances($conn, $arsCompanyId, $calRows, true);
// A guest who moved units shows in each unit for the days he was there.
$unitNoForMoves = [];
foreach ($units as $uMv) {
    $unitNoForMoves[(int)$uMv['id']] = (string)($uMv['unit_number'] ?? '');
}
$calRows = ars_unit_moves_expand($calRows, ars_unit_moves_for_bookings($conn, $arsCompanyId, array_column($calRows, 'id')), $unitNoForMoves);
foreach ($calRows as $bk) {
    $bookingsByUnit[(int)$bk['unit_id']][] = $bk;
}
// Renewing or vacating, from the Renewals by Gmail cases, for the stays that are booked or in the unit.
$renewMap = ars_cal_renewal_map($conn, $arsCompanyId, array_column(array_filter($calRows, static function ($r) {
    return in_array(strtolower((string)$r['status']), ['confirmed', 'checked_in', 'checked-in'], true);
}), 'id'));
$stayTypeLabels = ars_cal_stay_type_labels();
$calSettings = ars_cs_get_map($conn, $arsCompanyId, array_column($calRows, 'id'));
$unitNumberOf = [];
foreach ($units as $uRow0) {
    $unitNumberOf[(int)$uRow0['id']] = (string)($uRow0['unit_number'] ?? '');
}
$statusNotes = ars_booking_status_map($conn, $arsCompanyId, array_column($calRows, 'id'));
$choiceNotes = ars_booking_choice_map($conn, $arsCompanyId, array_column($calRows, 'id'));
$typeChoices = ars_booking_staytype_map($conn, $arsCompanyId, array_column($calRows, 'id'));
$contractNotes = ars_contract_status_map($conn, $arsCompanyId, array_column($calRows, 'id'));
$contractLabels = ars_contract_statuses();
$leavingNotes = ars_leaving_on_map($conn, $arsCompanyId, array_column($calRows, 'id'));
// Which units are listed on Airbnb / have a DET permit (set in "Choose units"); only the office team may change them.
$unitTags = ars_unit_tags_map($conn, $arsCompanyId);
$canTag = ars_user_has_core($conn);
$tagIcon = static function (int $unitId, string $cls = '') use ($unitTags): string {
    $t = $unitTags[$unitId] ?? null;
    $h = '';
    if ($t && $t['airbnb']) {
        $h .= '<span class="abnb-tag abnb-tag--airbnb ' . $cls . '" title="Listed on Airbnb">' . ARS_CAL_AIRBNB_SVG . '</span>';
    }
    if ($t && $t['det']) {
        $h .= '<span class="abnb-tag abnb-tag--det ' . $cls . '" title="DET permit' . ($t['permit_no'] !== '' ? ' ' . h($t['permit_no']) : '') . '">DET</span>';
    }
    return $h;
};
// Units that become vacant in the next 60 days (the window is picked in the modal).
$vacRows = ars_cal_vacancies($conn, $arsCompanyId, 365, $todayStr);
$vacCandidates = ars_vacancy_candidates($conn, $arsCompanyId, $todayStr, array_map('intval', array_column($vacRows, 'id')));
$vacStatus = ars_booking_status_map($conn, $arsCompanyId, array_column($vacRows, 'id'));
$vacChoice = ars_booking_choice_map($conn, $arsCompanyId, array_column($vacRows, 'id'));
$vacFiles = ars_bsf_map($conn, $arsCompanyId, array_column($vacRows, 'id'));
$canStatusEdit = ars_user_has_core($conn) || ars_user_has_ops($conn);
$buildingOfUnit = [];
foreach ($units as $uRow) {
    $buildingOfUnit[(int)$uRow['id']] = (string)($uRow['building_name'] ?? '');
}
$vacantNow = ars_cal_vacant_now($conn, $arsCompanyId, $units, $todayStr);
$vacCount30 = count(array_filter($vacRows, static function ($r) {
    return $r['days_left'] <= 30;
}));

/** 1-based column index of a date inside the displayed month (may fall outside 1..daysInMonth). */
$columnOf = static function (string $date) use ($firstDay): int {
    $start = new DateTimeImmutable($firstDay);
    $target = new DateTimeImmutable($date);
    return (int)$start->diff($target)->format('%r%a') + 1;
};

/** @return array{class:string,label:string} */
$statusStyle = static function (string $status): array {
    $s = strtolower($status);
    if ($s === 'pending') {
        return ['class' => 'abnb-bar--pending', 'label' => 'Pending'];
    }
    if (in_array($s, ['checked_in', 'checked-in'], true)) {
        return ['class' => 'abnb-bar--inhouse', 'label' => 'Checked in'];
    }
    if (in_array($s, ['checked_out', 'checked-out', 'completed'], true)) {
        return ['class' => 'abnb-bar--done', 'label' => 'Checked out'];
    }
    return ['class' => 'abnb-bar--booked', 'label' => 'Confirmed'];
};

/**
 * Turn a unit's bookings into positioned bars for this month.
 *
 * @param list<array<string,mixed>> $bookings
 * @return list<array<string,mixed>>
 */
$buildBars = static function (array $bookings) use ($columnOf, $statusStyle, $daysInMonth, $renewMap, $stayTypeLabels, $todayStr, $statusNotes, $choiceNotes, $typeChoices, $contractNotes, $contractLabels, $leavingNotes, $year, $month, $calSettings, $unitNumberOf): array {
    $bars = [];
    foreach ($bookings as $bk) {
        $checkIn = (string)($bk['check_in'] ?? '');
        $occEnd = (string)($bk['occupancy_end'] ?? $bk['check_out'] ?? '');
        if ($checkIn === '' || $occEnd === '') {
            continue;
        }

        // Half-day track maths: day d owns tracks (2d-1, 2d), so its midday is
        // grid line 2d. A stay therefore runs from line 2*checkIn to 2*checkOut.
        // A moved stay draws only the part that is in this unit.
        $rawStart = $columnOf((string)($bk['seg_from'] ?? $checkIn));
        $rawEnd = $columnOf((string)($bk['seg_to'] ?? $occEnd));
        $openStart = $rawStart < 1;
        $openEnd = $rawEnd > $daysInMonth;
        $lineStart = $openStart ? 1 : 2 * $rawStart;
        $lineEnd = $openEnd ? (2 * $daysInMonth + 1) : 2 * $rawEnd;
        if ($lineEnd <= $lineStart) {
            continue;
        }

        $nights = (int)(new DateTimeImmutable($checkIn))->diff(new DateTimeImmutable($occEnd))->format('%a');
        $guest = trim((string)($bk['first_name'] ?? '') . ' ' . (string)($bk['last_name'] ?? ''));
        if ($guest === '') {
            $guest = 'Guest';
        }
        $style = $statusStyle((string)($bk['status'] ?? 'confirmed'));
        // Same "balance due" rule as the dashboard: confirmed or in-house with money owed.
        $balanceDue = (float)($bk['balance_due'] ?? 0);
        $isDue = $balanceDue > 0.009
            && in_array(strtolower((string)($bk['status'] ?? '')), ['confirmed', 'checked_in', 'checked-in'], true);
        // Only an in-house guest who owes goes red. A booked guest normally still
        // owes before arrival, so the bar stays gold; the tooltip carries the balance.
        $splitStyle = '';
        $splitNote = '';
        $paidDot = null;
        $tipPaidUntil = null;
        $tipNext = null;
        $owesStay = (float)($bk['balance_whole'] ?? $balanceDue) > 0.009;
        // Overview > Calendar box: a paid-until day the office set by hand, and its own colours.
        $setRow = $calSettings[(int)$bk['id']] ?? null;
        $paidUntilSet = $setRow['paid_until'] ?? null;
        $activeStay0 = in_array(strtolower((string)($bk['status'] ?? '')), ['confirmed', 'checked_in', 'checked-in'], true);
        // A booked guest shows green for the part that is paid too (money received, or a day set by hand).
        $splitBooked = $activeStay0 && $style['class'] !== 'abnb-bar--inhouse'
            && ($paidUntilSet !== null || (float)($bk['paid_amount'] ?? 0) > 0.009);
        if (empty($bk['seg_old']) && ($owesStay || $paidUntilSet !== null) && ($style['class'] === 'abnb-bar--inhouse' || $splitBooked)) {
            // In-house and still owing: green up to the first unpaid month,
            // solid red over months whose date has passed, striped red over
            // months still to come. Without a plan the whole balance is due
            // now, so green covers the nights the money received pays for.
            $paidUntil = $checkIn;
            $upcomingFrom = $occEnd;
            $schedule = $bk['plan_schedule'] ?? null;
            if ($schedule) {
                $firstUnpaid = null;
                foreach ($schedule['instalments'] as $inst) {
                    if ($firstUnpaid === null) {
                        if ($inst['state'] !== 'paid' && $inst['unpaid'] > 0.009) {
                            $firstUnpaid = $inst;
                            $paidUntil = $inst['due_date'];
                            if ($inst['state'] === 'upcoming') {
                                $upcomingFrom = $inst['due_date'];
                                break;
                            }
                        }
                        continue;
                    }
                    if ($inst['state'] === 'upcoming') {
                        $upcomingFrom = $inst['due_date'];
                        break;
                    }
                }
                if ($firstUnpaid !== null) {
                    $splitNote = ' · Paid until ' . date('j M', strtotime($paidUntil));
                    if (!empty($schedule['next_due_date'])) {
                        $splitNote .= ' · Next due ' . date('j M', strtotime($schedule['next_due_date']))
                            . ' ' . number_format((float)$schedule['next_due_amount'], 2);
                    }
                }
            } else {
                $stayTotal = (float)($bk['total_amount'] ?? 0);
                $paidShare = $stayTotal > 0.009
                    ? max(0.0, min(1.0, ($stayTotal - (float)$bk['balance_whole']) / $stayTotal))
                    : 0.0;
                $paidNights = (int)floor($nights * $paidShare + 0.0001);
                $paidUntil = date('Y-m-d', strtotime($checkIn . ' +' . $paidNights . ' days'));
                $splitNote = ' · Paid until ' . date('j M', strtotime($paidUntil));
            }
            // A day the office set by hand wins over the one worked out from the money.
            if ($paidUntilSet !== null) {
                $paidUntil = max($checkIn, min($paidUntilSet, $occEnd));
                $upcomingFrom = min($occEnd, max($paidUntil, $todayStr));
                $splitNote = ' · Paid until ' . date('j M', strtotime($paidUntil));
            }
            $tipPaidUntil = $paidUntil;
            if ($schedule && !empty($schedule['next_due_date'])) {
                $tipNext = date('j M', strtotime($schedule['next_due_date'])) . ' · ' . number_format((float)$schedule['next_due_amount'], 2);
            }
            $pctOf = static function (string $date) use ($columnOf, $lineStart, $lineEnd): float {
                $pct = (2 * $columnOf($date) - $lineStart) / ($lineEnd - $lineStart) * 100;
                return round(max(0.0, min(100.0, $pct)), 2);
            };
            $paidPct = $pctOf($paidUntil);
            $overduePct = max($paidPct, $pctOf($upcomingFrom));
            // Green dot: the payment that is due has been paid in part, so the money already covers some days of it.
            // That payment covers the days from its due date to the next due date; the dot sits on the last day paid.
            if ($paidUntilSet === null && $schedule && !empty($firstUnpaid) && $firstUnpaid['paid'] > 0.009 && $firstUnpaid['amount'] > 0.009) {
                $instList = array_values($schedule['instalments']);
                $at = array_search($firstUnpaid['seq'], array_column($instList, 'seq'));
                $nextDue = $instList[$at + 1]['due_date'] ?? $occEnd;
                $span = max(1, (int)round((strtotime($nextDue) - strtotime($firstUnpaid['due_date'])) / 86400));
                $daysPaid = (int)floor($span * min(1.0, $firstUnpaid['paid'] / $firstUnpaid['amount']) + 0.0001);
                if ($daysPaid >= 1) {
                    $dotDate = date('Y-m-d', strtotime($firstUnpaid['due_date'] . ' +' . ($daysPaid - 1) . ' days'));
                    // The tooltip says the same day as the dot: the days the part payment covers, not just the start of the unpaid month.
                    $splitNote = str_replace('Paid until ' . date('j M', strtotime($paidUntil)), 'Paid until ' . date('j M', strtotime($dotDate)), $splitNote);
                    $tipPaidUntil = $dotDate;
                    // The bar is green up to the same day the dot and the hover name, not only up to the start of the unpaid month.
                    $paidUntil = $dotDate;
                    $paidPct = $pctOf($paidUntil);
                    $overduePct = max($paidPct, $pctOf($upcomingFrom));
                    $dotPct = $pctOf($dotDate);
                    if ($dotPct > 0 && $dotPct < 100 && date('Y-m', strtotime($dotDate)) === sprintf('%04d-%02d', $year, $month)) {
                        $paidDot = [
                            'pct' => max(3.0, min(97.0, $dotPct)),
                            'text' => 'Part paid: ' . number_format((float)$firstUnpaid['paid'], 2) . ' of ' . number_format((float)$firstUnpaid['amount'], 2)
                                . ' for the payment due ' . date('j M', strtotime($firstUnpaid['due_date'])) . '. Paid till ' . date('j M', strtotime($dotDate)) . '.',
                        ];
                    }
                }
            }
            if ($paidPct < 100) {
                $style['class'] = 'abnb-bar--split';
                $splitStyle = ' --abnb-paid-end: ' . $paidPct . '%; --abnb-overdue-end: ' . $overduePct . '%;';
            } elseif ($splitBooked || $style['class'] === 'abnb-bar--inhouse') {
                $style['class'] = 'abnb-bar--paid';   // paid up to the end of the stay
            }
        } elseif (!$owesStay && $activeStay0 && (float)($bk['paid_amount'] ?? 0) > 0.009) {
            // Paid in full, booked or in the unit: green all the way.
            $style['class'] = 'abnb-bar--paid';
            $tipPaidUntil = $occEnd;
        }
        // This booking's own colours (Overview > Calendar). Unset = the calendar's usual green and red.
        if (!empty($setRow['paid_color'])) {
            $splitStyle .= ' --abnb-paid-c: ' . $setRow['paid_color'] . ';';
        }
        if (!empty($setRow['unpaid_color'])) {
            $splitStyle .= ' --abnb-unpaid-c: ' . $setRow['unpaid_color'] . ';'
                . ' --abnb-due-later: repeating-linear-gradient(135deg, rgba(255,255,255,0.16) 0 3px, transparent 3px 8px), linear-gradient(' . $setRow['unpaid_color'] . 'b3, ' . $setRow['unpaid_color'] . 'b3);';
        }

        if (($bk['booking_source'] ?? 'direct') === 'airbnb') {
            $guest .= ' (AIR-BNB)';
        }

        $stayType = ars_cal_stay_type($bk, $typeChoices[(int)$bk['id']] ?? '');
        $fromAirbnb = ($bk['booking_source'] ?? 'direct') === 'airbnb';
        $renew = $renewMap[(int)$bk['id']] ?? null;
        $activeStay = in_array(strtolower((string)($bk['status'] ?? '')), ['confirmed', 'checked_in', 'checked-in'], true);
        // Only stays ending within 45 days get a renewal line; a case, if one exists, always does.
        if (isset($choiceNotes[(int)$bk['id']])) {
            $renew = ['text' => $choiceNotes[(int)$bk['id']] === 'vacant' ? 'Vacating (set by the office)' : 'Renewing (set by the office)', 'tone' => 'none'];
        }
        if ($renew === null && $activeStay && strtotime($occEnd) <= strtotime($todayStr . ' +45 days') && strtotime($occEnd) >= strtotime($todayStr)) {
            $renew = ['text' => 'Not asked yet', 'tone' => 'none'];
        }
        // The lines this booking's hover card shows (Overview > Calendar box); default list when none was chosen.
        $hoverKeys = $setRow['hover'] ?? ars_cs_default_hover();
        if (!$hoverKeys) {
            $hoverKeys = ['name_no'];
        }
        $showHover = static function (string $k) use ($hoverKeys): bool {
            return in_array($k, $hoverKeys, true);
        };
        $tipLines = [];
        if ($showHover('name_no')) {
            $tipLines[] = $guest . ' · ' . ($bk['booking_number'] ?? '');
        }
        if ($showHover('unit_dates')) {
            $unitNo = $unitNumberOf[(int)$bk['unit_id']] ?? '';
            $tipLines[] = ($unitNo !== '' ? 'Unit ' . $unitNo . ' · ' : '')
                . date('j M', strtotime($checkIn)) . ' → ' . date('j M', strtotime($occEnd))
                . ' · ' . $nights . ' night' . ($nights === 1 ? '' : 's')
                . ' · ' . $stayTypeLabels[$stayType];
        }
        if (!empty($bk['moved_note'])) {
            $tipLines[] = (string)$bk['moved_note'];
        }
        if ($showHover('rent') && (float)($bk['display_rate'] ?? 0) > 0) {
            $rateNames = ['monthly' => 'Monthly rent', 'weekly' => 'Weekly rate', 'nightly' => 'Nightly rate'];
            $tipLines[] = ($rateNames[(string)($bk['display_rate_type'] ?? '')] ?? 'Rate') . ' AED ' . number_format((float)$bk['display_rate'], 2);
        }
        $statusParts = [];
        if ($showHover('status')) {
            $statusParts[] = $style['label'];
        }
        if ($showHover('paid_until') && $tipPaidUntil !== null) {
            $statusParts[] = 'Paid until ' . date('j M', strtotime($tipPaidUntil));
        }
        if ($showHover('balance')) {
            if ($isDue) {
                $statusParts[] = 'Balance due ' . number_format($balanceDue, 2);
            } elseif ($owesStay) {
                $statusParts[] = 'Balance ' . number_format((float)($bk['balance_whole'] ?? 0), 2) . ' (not due yet)';
            }
        }
        if ($statusParts) {
            $tipLines[] = implode(' · ', $statusParts);
        }
        if ($showHover('next_due') && $tipNext !== null) {
            $tipLines[] = 'Next due ' . $tipNext;
        }
        if ($showHover('received') && (float)($bk['paid_amount'] ?? 0) > 0.009) {
            $tipLines[] = 'Received AED ' . number_format((float)$bk['paid_amount'], 2);
        }
        if ($showHover('deposit') && (float)($bk['deposit_amount'] ?? 0) > 0.009) {
            $tipLines[] = 'Security deposit AED ' . number_format((float)$bk['deposit_amount'], 2);
        }
        if ($showHover('phone') && trim((string)($bk['guest_phone'] ?? '')) !== '') {
            $tipLines[] = 'Phone ' . trim((string)$bk['guest_phone']);
        }
        // Early check-out, leaving date and contract status are always shown: the team acts on them.
        if (!empty($bk['is_early_checkout'])) {
            $tipLines[] = 'Early check-out';
        }
        if (isset($leavingNotes[(int)$bk['id']]) && empty($bk['is_early_checkout'])) {
            $tipLines[] = 'Leaving on ' . date('d M Y', strtotime($leavingNotes[(int)$bk['id']]));
        }
        if ($showHover('renewal') && $renew !== null) {
            $tipLines[] = 'Renewal: ' . $renew['text'];
        }
        if (isset($contractNotes[(int)$bk['id']])) {
            $tipLines[] = 'Contract: ' . ($contractLabels[$contractNotes[(int)$bk['id']]] ?? '');
        }
        if ($showHover('latest') && isset($statusNotes[(int)$bk['id']])) {
            $tipLines[] = 'Latest status: ' . $statusNotes[(int)$bk['id']];
        }
        $tooltip = implode("\n", $tipLines);

        $bars[] = [
            'id' => (int)$bk['id'],
            'start' => $lineStart,
            'end' => $lineEnd,
            'class' => $style['class'],
            'split_style' => $splitStyle,
            'paid_dot' => $paidDot,
            'open_start' => $openStart,
            'open_end' => $openEnd,
            'narrow' => ($lineEnd - $lineStart) <= 2,
            'guest' => $guest,
            'nights' => $nights,
            'tooltip' => $tooltip,
            'type' => $stayType,
            'airbnb' => $fromAirbnb,
            'type_label' => $stayTypeLabels[$stayType],
        ];
    }
    return $bars;
};

$pageTitle = 'Calendar';
$calNavHtml = '<div class="ars-calendar-nav inline-flex flex-wrap items-center gap-2">'
    . ars_ui_icon_button('chevron-left', 'Previous month', ['href' => '?year=' . (int)$prevYear . '&month=' . (int)$prevMonth, 'variant' => 'outline', 'size' => 'sm'])
    . '<span class="min-w-[9rem] text-center text-ars-base font-bold tracking-tight text-ars-text">' . h($monthLabel) . '</span>'
    . ars_ui_icon_button('chevron-right', 'Next month', ['href' => '?year=' . (int)$nextYear . '&month=' . (int)$nextMonth, 'variant' => 'outline', 'size' => 'sm'])
    . ars_ui_button('Today', ['href' => '?year=' . date('Y') . '&month=' . date('n'), 'variant' => 'primary', 'size' => 'sm', 'icon' => 'calendar'])
    . ($canTag ? '<button type="button" class="abnb-pick-btn" id="abnbTagOpen" aria-haspopup="dialog">Choose units</button>' : '')
    . '<button type="button" class="abnb-vac-btn" id="abnbVacOpen" aria-haspopup="dialog">Upcoming vacancies <span class="abnb-vac-count">' . ((int)$vacCount30 + count($vacantNow)) . '</span></button>'
    . ars_ui_button('Blocked', ['href' => 'blocked_dates.php', 'variant' => 'danger-outline', 'size' => 'sm', 'icon' => 'calendar-off'])
    . '</div>';

ars_shell_begin([
    'title' => 'Booking Calendar',
    'subtitle' => $monthLabel,
    'breadcrumbs' => [
        ['label' => 'ARS', 'href' => 'index.php'],
        ['label' => 'Calendar'],
    ],
    'actions_html' => $calNavHtml,
    'legacy_bootstrap' => false,
]);

$calCssHref = rtrim(ars_ui_asset_base(), '/') . '/ars_calendar_cells.css?v=' . rawurlencode((string)@filemtime(__DIR__ . '/assets/ars_calendar_cells.css'));
$colsStyle = 'grid-template-columns: repeat(' . $daysInMonth . ', minmax(0, 1fr));';
$halfColsStyle = 'grid-template-columns: repeat(' . (2 * $daysInMonth) . ', minmax(0, 1fr));';
?>
<link rel="stylesheet" href="<?= h($calCssHref) ?>">

<div class="abnb-cal mb-4" style="--abnb-days: <?= (int)$daysInMonth ?>;">
    <div class="abnb-legend">
        <span class="abnb-legend-item"><span class="abnb-swatch abnb-swatch--available"></span> Available</span>
        <span class="abnb-legend-item"><span class="abnb-swatch abnb-swatch--booked"></span> Booked</span>
        <span class="abnb-legend-item"><span class="abnb-paid-dot-legend"></span> Part paid (hover the dot)</span>
        <span class="abnb-legend-item"><span class="abnb-swatch abnb-swatch--inhouse"></span> Checked in</span>
        <span class="abnb-legend-item"><span class="abnb-swatch abnb-swatch--pending"></span> Pending</span>
        <span class="abnb-legend-item"><span class="abnb-swatch abnb-swatch--due"></span> Payment overdue</span>
        <span class="abnb-legend-item"><span class="abnb-swatch abnb-swatch--due-later"></span> Unpaid, not due yet</span>
        <span class="abnb-legend-item"><span class="abnb-swatch abnb-swatch--done"></span> Checked out</span>
        <span class="abnb-legend-item"><span class="abnb-swatch abnb-swatch--blocked"></span> Blocked</span>
        <span class="abnb-legend-sep"></span>
        <span class="abnb-legend-item"><span class="abnb-type-badge abnb-type-badge--key">M</span> Monthly</span>
        <span class="abnb-legend-item"><span class="abnb-type-badge abnb-type-badge--key">N</span> Night stay</span>
        <span class="abnb-legend-hint">Bars run from check-in midday to check-out midday · prices in <?= h($currency) ?></span>
    </div>

    <div class="abnb-filter" role="group" aria-label="Show stays by type">
        <span class="abnb-filter-label">Show</span>
        <button type="button" class="abnb-chip is-on" data-type-filter="all">All</button>
        <button type="button" class="abnb-chip" data-type-filter="monthly">Monthly</button>
        <button type="button" class="abnb-chip" data-type-filter="nightly">Night stay</button>
        <span class="abnb-legend-sep"></span>
        <span class="abnb-filter-label">Units</span>
        <button type="button" class="abnb-chip" data-unit-filter="airbnb"><?= ARS_CAL_AIRBNB_SVG ?> On Airbnb</button>
        <button type="button" class="abnb-chip" data-unit-filter="det">DET permit</button>
    </div>

    <div class="abnb-vac" id="abnbVac" hidden>
        <div class="abnb-vac-backdrop" data-vac-close></div>
        <div class="abnb-vac-card" role="dialog" aria-modal="true" aria-labelledby="abnbVacTitle">
            <div class="abnb-vac-head">
                <h2 id="abnbVacTitle">Upcoming vacancies</h2>
                <div class="abnb-vac-tools">
                    <?php if ($canStatusEdit): ?>
                    <label class="abnb-vac-addbox">Add unit
                        <select id="abnbVacAddSel">
                            <option value="">Choose a unit...</option>
                            <?php foreach ($vacCandidates as $c): ?>
                            <option value="<?= (int)$c['id'] ?>"><?= h($c['unit_number']) ?> · <?= h($buildingOfUnit[(int)$c['unit_id']] ?? '') ?> · ends <?= h(date('j M Y', strtotime($c['ends_on']))) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="button" class="abnb-vac-copy" id="abnbVacAddBtn">Add</button>
                    </label>
                    <?php endif; ?>
                    <label>Next
                        <input type="number" id="abnbVacDays" min="1" max="365" value="30" class="abnb-vac-daysin" title="Type the number of days. It is remembered on this computer." inputmode="numeric"> days
                    </label>
                    <button type="button" class="abnb-vac-x" data-vac-close aria-label="Close">&times;</button>
                </div>
            </div>
            <div class="abnb-vac-body">
                <?php if (!$vacRows && !$vacantNow): ?>
                    <p class="abnb-vac-empty">No stay ends in the next year.</p>
                <?php else: ?>
                <table class="abnb-vac-table">
                    <thead><tr><th>Unit</th><th>Building</th><th>Guest</th><th>Ends</th><th>Renewal</th><th>Latest from mail</th><th>Airbnb</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($vacRows as $v):
                        $stNote = $vacStatus[(int)$v['id']] ?? '';
                    ?>
                        <tr data-days-left="<?= (int)$v['days_left'] ?>" data-booking-row="<?= (int)$v['id'] ?>"<?= !empty($v['pinned']) ? ' data-pinned="1"' : '' ?>>
                            <td class="abnb-vac-unit"><a href="booking_view.php?id=<?= (int)$v['id'] ?>" title="Open the booking"><?= h($v['unit_number']) ?></a> <?= $tagIcon((int)$v['unit_id']) ?>
                                <?php if (!empty($v['pinned'])): ?><span class="abnb-vac-pin" title="Added by hand">added</span><?php endif; ?>
                                <?php if ($canStatusEdit): ?><button type="button" class="abnb-vac-rm" data-booking="<?= (int)$v['id'] ?>" title="Take this unit off the list" aria-label="Remove unit <?= h($v['unit_number']) ?> from the list">&times;</button><?php endif; ?></td>
                            <td><?= h($buildingOfUnit[(int)$v['unit_id']] ?? '') ?></td>
                            <td><?= h($v['guest'] !== '' ? $v['guest'] : 'Guest') ?></td>
                            <td><?= h(date('j M Y', strtotime((string)$v['ends_on']))) ?>
                                <span class="abnb-vac-left"><?= (int)$v['days_left'] === 0 ? 'today' : (int)$v['days_left'] . ' d' ?></span></td>
                            <td class="abnb-vac-renewal">
                                <?php $ch = $vacChoice[(int)$v['id']] ?? ''; ?>
                                <?php if ($canStatusEdit): ?>
                                <select class="abnb-vac-choice abnb-vac-choice--<?= h($ch !== '' ? $ch : 'none') ?>" data-booking="<?= (int)$v['id'] ?>" aria-label="Renewing or vacant, unit <?= h($v['unit_number']) ?>">
                                    <option value=""<?= $ch === '' ? ' selected' : '' ?>>Choose...</option>
                                    <option value="renewing"<?= $ch === 'renewing' ? ' selected' : '' ?>>Renewing</option>
                                    <option value="vacant"<?= $ch === 'vacant' ? ' selected' : '' ?>>Vacant</option>
                                </select>
                                <?php else: ?><?= $ch === 'renewing' ? 'Renewing' : ($ch === 'vacant' ? 'Vacant' : '') ?><?php endif; ?>
                            </td>
                            <td class="abnb-vac-mail"><?= h($v['mail']) ?></td>
                            <td class="abnb-vac-airbnb">
                                <?php $aw = $v['airbnb']; $onAb = !empty($unitTags[(int)$v['unit_id']]['airbnb']); ?>
                                <?php if (!$onAb): ?><span class="abnb-vac-dash">Not on Airbnb</span>
                                <?php else: ?>
                                    <div><strong>Open</strong> <?= h(date('j M', strtotime((string)$v['ends_on']))) ?> &rarr; <?= $aw['open_until'] ? h(date('j M', strtotime((string)$aw['open_until']))) : 'no limit' ?></div>
                                    <div class="abnb-vac-next"><?= $aw['next']
                                        ? 'Next Airbnb: ' . h(date('j M', strtotime($aw['next']['check_in']))) . ' &ndash; ' . h(date('j M', strtotime($aw['next']['check_out']))) . ($aw['next']['guest'] !== '' ? ' (' . h($aw['next']['guest']) . ')' : '')
                                        : 'No Airbnb reservation after this' ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="abnb-vac-status">
                                <?php if ($canStatusEdit): ?>
                                <input type="text" class="abnb-vac-input" maxlength="500" data-booking="<?= (int)$v['id'] ?>"
                                       value="<?= h($stNote) ?>" data-orig="<?= h($stNote) ?>" placeholder="Write status..." aria-label="Status for unit <?= h($v['unit_number']) ?>">
                                <span class="abnb-vac-saved" aria-live="polite"></span>
                                <?php else: ?><?= h($stNote) ?><?php endif; ?>
                                <div class="abnb-vac-files" data-booking="<?= (int)$v['id'] ?>">
                                    <?php foreach ($vacFiles[(int)$v['id']] ?? [] as $f): ?>
                                    <span class="abnb-vac-file"><a href="booking_status_file.php?id=<?= (int)$f['id'] ?>" target="_blank" rel="noopener" title="<?= h($f['name']) ?>"><?= h(mb_strimwidth($f['name'], 0, 22, '...')) ?></a><?php if ($canStatusEdit): ?><button type="button" class="abnb-vac-file-x" data-file="<?= (int)$f['id'] ?>" aria-label="Remove <?= h($f['name']) ?>">&times;</button><?php endif; ?></span>
                                    <?php endforeach; ?>
                                    <?php if ($canStatusEdit): ?>
                                    <label class="abnb-vac-attach" title="Attach a file (up to 10 MB)">+ Attach<input type="file" class="abnb-vac-filein" data-booking="<?= (int)$v['id'] ?>" hidden></label>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php foreach ($vacantNow as $vn): ?>
                        <tr data-vacant="1" data-days-left="0">
                            <td class="abnb-vac-unit"><?= h($vn['unit_number']) ?> <?= $tagIcon((int)$vn['unit_id']) ?><span class="abnb-vac-pin" title="Nobody is staying in this unit today">vacant now</span></td>
                            <td><?= h($buildingOfUnit[(int)$vn['unit_id']] ?? '') ?></td>
                            <td>&mdash;</td>
                            <td>Vacant now<?php if (!empty($vn['since'])): ?> <span class="abnb-vac-left">since <?= h(date('j M Y', strtotime((string)$vn['since']))) ?></span><?php endif; ?></td>
                            <td class="abnb-vac-renewal"></td>
                            <td class="abnb-vac-mail"></td>
                            <td class="abnb-vac-airbnb"><?php if (empty($unitTags[(int)$vn['unit_id']]['airbnb'])): ?><span class="abnb-vac-dash">Not on Airbnb</span><?php else: ?>On Airbnb<?php endif; ?></td>
                            <td class="abnb-vac-status"><?= !empty($vn['next_arrival']) ? 'Next arrival ' . h(date('j M Y', strtotime((string)$vn['next_arrival']))) : 'No booking ahead' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>
            <div class="abnb-vac-foot">
                <span id="abnbVacTotal"></span>
                <button type="button" class="abnb-vac-copy" id="abnbVacCopy">Copy list</button>
            </div>
        </div>
    </div>
    <script>
    (function () {
        var vac = document.getElementById('abnbVac');
        var openBtn = document.getElementById('abnbVacOpen');
        if (!vac || !openBtn) { return; }
        var sel = document.getElementById('abnbVacDays');
        try { var saved = parseInt(localStorage.getItem('arsVacDays'), 10); if (saved >= 1 && saved <= 365) { sel.value = saved; } } catch (e) {}
        function apply() {
            var max = parseInt(sel.value, 10), shown = 0, vacNow = 0;
            if (!(max >= 1)) { max = 30; }
            if (max > 365) { max = 365; sel.value = 365; }
            try { localStorage.setItem('arsVacDays', String(max)); } catch (e) {}
            vac.querySelectorAll('tbody tr').forEach(function (tr) {
                var on = tr.hasAttribute('data-pinned') || tr.hasAttribute('data-vacant') || parseInt(tr.getAttribute('data-days-left'), 10) <= max;
                tr.hidden = !on;
                if (on) { shown++; if (tr.hasAttribute('data-vacant')) { vacNow++; } }
            });
            var bc = openBtn.querySelector('.abnb-vac-count'); if (bc) { bc.textContent = shown; }
            document.getElementById('abnbVacTotal').textContent = shown + (shown === 1 ? ' unit' : ' units') + ': ' + (shown - vacNow) + ' ending in the next ' + max + ' days, ' + vacNow + ' vacant now';
        }
        apply(); // the number on the button follows the days you chose, even before the popup is opened
        function open() { vac.hidden = false; apply(); }
        if (location.hash === '#vacancies') { history.replaceState(null, '', location.pathname + location.search); open(); }
        function close() { vac.hidden = true; openBtn.focus(); }
        openBtn.addEventListener('click', open);
        vac.querySelectorAll('[data-vac-close]').forEach(function (el) { el.addEventListener('click', close); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !vac.hidden) { close(); } });
        sel.addEventListener('change', apply);
        sel.addEventListener('input', apply);
        function post(fields, file) {
            var fd = new FormData();
            fd.append('_csrf', window.ARS_CSRF || '');
            Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
            if (file) { fd.append('file', file); }
            return fetch('ajax_booking_status.php', { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); });
        }
        // Add a unit to the list, or take one off. The page reloads with the list open again.
        function reopen() { location.hash = 'vacancies'; location.reload(); }
        var addBtn = document.getElementById('abnbVacAddBtn');
        if (addBtn) {
            addBtn.addEventListener('click', function () {
                var id = document.getElementById('abnbVacAddSel').value;
                if (!id) { alert('Choose a unit first.'); return; }
                post({ action: 'vac_add', booking_id: id }).then(function (d) { if (d.success) { reopen(); } else { alert(d.error || 'Not added'); } });
            });
        }
        vac.querySelectorAll('.abnb-vac-rm').forEach(function (b) {
            b.addEventListener('click', function () {
                if (!confirm('Take this unit off the list?')) { return; }
                post({ action: 'vac_remove', booking_id: b.getAttribute('data-booking') }).then(function (d) {
                    if (d.success) { b.closest('tr').remove(); apply(); } else { alert(d.error || 'Not removed'); }
                });
            });
        });
        // Renewal column: the office's decision, saved when changed.
        vac.querySelectorAll('.abnb-vac-choice').forEach(function (sel) {
            sel.addEventListener('change', function () {
                var v = sel.value;
                post({ action: 'choice', booking_id: sel.getAttribute('data-booking'), choice: v }).then(function (d) {
                    if (d.success) { sel.className = 'abnb-vac-choice abnb-vac-choice--' + (v || 'none'); }
                    else { alert(d.error || 'Not saved'); }
                });
            });
        });
        // Attachments: add a file, or remove one.
        function chip(box, f, canEdit) {
            var span = document.createElement('span'); span.className = 'abnb-vac-file';
            var a = document.createElement('a'); a.href = 'booking_status_file.php?id=' + f.id; a.target = '_blank'; a.rel = 'noopener';
            a.textContent = f.name.length > 22 ? f.name.slice(0, 19) + '...' : f.name; a.title = f.name; span.appendChild(a);
            var x = document.createElement('button'); x.type = 'button'; x.className = 'abnb-vac-file-x'; x.setAttribute('data-file', f.id); x.innerHTML = '&times;';
            span.appendChild(x); bindDelete(x);
            box.insertBefore(span, box.querySelector('.abnb-vac-attach'));
        }
        function bindDelete(x) {
            x.addEventListener('click', function () {
                if (!confirm('Remove this file?')) { return; }
                post({ action: 'delete_file', booking_id: 0, file_id: x.getAttribute('data-file') }).then(function (d) {
                    if (d.success) { x.parentNode.remove(); } else { alert(d.error || 'Not removed'); }
                });
            });
        }
        vac.querySelectorAll('.abnb-vac-file-x').forEach(bindDelete);
        vac.querySelectorAll('.abnb-vac-filein').forEach(function (inp) {
            inp.addEventListener('change', function () {
                if (!inp.files.length) { return; }
                var box = inp.closest('.abnb-vac-files'), lab = inp.closest('.abnb-vac-attach');
                lab.classList.add('is-busy');
                post({ action: 'upload', booking_id: inp.getAttribute('data-booking') }, inp.files[0]).then(function (d) {
                    lab.classList.remove('is-busy'); inp.value = '';
                    if (d.success) { chip(box, d.file, true); } else { alert(d.error || 'Not uploaded'); }
                }).catch(function () { lab.classList.remove('is-busy'); alert('Not uploaded'); });
            });
        });
        // Status column: saved when you leave the box or press Enter.
        vac.querySelectorAll('.abnb-vac-input').forEach(function (inp) {
            function save() {
                if (inp.value === inp.getAttribute('data-orig')) { return; }
                var note = inp.parentNode.querySelector('.abnb-vac-saved');
                var fd = new FormData();
                fd.append('_csrf', window.ARS_CSRF || '');
                fd.append('booking_id', inp.getAttribute('data-booking'));
                fd.append('status_text', inp.value);
                note.textContent = 'Saving...';
                fetch('ajax_booking_status.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (d) {
                        if (d.success) { inp.setAttribute('data-orig', d.text); inp.value = d.text; note.textContent = 'Saved'; }
                        else { note.textContent = d.error || 'Not saved'; }
                        setTimeout(function () { note.textContent = ''; }, 2000);
                    })
                    .catch(function () { note.textContent = 'Not saved'; });
            }
            inp.addEventListener('change', save);
            inp.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); inp.blur(); } });
        });
        document.getElementById('abnbVacCopy').addEventListener('click', function () {
            var lines = [];
            vac.querySelectorAll('tbody tr').forEach(function (tr) {
                if (tr.hidden) { return; }
                var c = tr.querySelectorAll('td');
                if (tr.hasAttribute('data-vacant')) { lines.push('Unit ' + c[0].textContent.replace(/vacant now/i, '').trim() + ' (' + c[1].textContent.trim() + ') - vacant now - ' + c[7].textContent.trim()); return; }
                var stat = c[7].querySelector('input') ? c[7].querySelector('input').value.trim() : c[7].textContent.trim();
                lines.push('Unit ' + (c[0].querySelector('a') ? c[0].querySelector('a').textContent.trim() : c[0].textContent.trim()) + ' (' + c[1].textContent.trim() + ') - ' + c[2].textContent.trim()
                    + ' - ends ' + c[3].textContent.replace(/\s+/g, ' ').trim() + ' - ' + (c[4].querySelector('select') ? (c[4].querySelector('select').value ? c[4].querySelector('select').selectedOptions[0].text : 'renewal not chosen') : c[4].textContent.trim())
                    + (c[5].textContent.trim() ? ' - mail: ' + c[5].textContent.trim() : '') + (c[6].textContent.replace(/\s+/g, ' ').trim() && c[6].textContent.indexOf('Not on Airbnb') === -1 ? ' - Airbnb: ' + c[6].textContent.replace(/\s+/g, ' ').trim() : '') + (stat ? ' - status: ' + stat : ''));
            });
            if (navigator.clipboard) { navigator.clipboard.writeText(lines.join('\n')); this.textContent = 'Copied'; var b = this; setTimeout(function () { b.textContent = 'Copy list'; }, 1500); }
        });
        // Stay-type filter: the bars that do not match are dimmed, nothing is hidden.
        var chips = document.querySelectorAll('[data-type-filter]');
        chips.forEach(function (chip) {
            chip.addEventListener('click', function () {
                var t = chip.getAttribute('data-type-filter');
                chips.forEach(function (c) { c.classList.toggle('is-on', c === chip); });
                document.querySelectorAll('.abnb-bar[data-stay-type]').forEach(function (bar) {
                    bar.classList.toggle('is-dim', t !== 'all' && bar.getAttribute('data-stay-type') !== t);
                });
            });
        });
    })();
    </script>

    <?php if ($canTag && $units): ?>
    <div class="abnb-vac" id="abnbTag" hidden>
        <div class="abnb-vac-backdrop" data-tag-close></div>
        <div class="abnb-vac-card abnb-tag-card" role="dialog" aria-modal="true" aria-labelledby="abnbTagTitle">
            <div class="abnb-vac-head">
                <h2 id="abnbTagTitle">Choose units</h2>
                <div class="abnb-vac-tools">
                    <input type="search" id="abnbTagSearch" placeholder="Find a unit" class="abnb-tag-search" autocomplete="off">
                    <button type="button" class="abnb-vac-x" data-tag-close aria-label="Close">&times;</button>
                </div>
            </div>
            <p class="abnb-tag-help">Tick the units that are <strong>listed on Airbnb</strong> and the units that have a <strong>DET permit</strong>. They show on the calendar next to the unit name.</p>
            <div class="abnb-vac-body">
                <table class="abnb-vac-table" id="abnbTagTable">
                    <thead><tr><th>Unit</th><th>Building</th><th class="abnb-c">Listed on Airbnb</th><th class="abnb-c">DET permit</th><th>Permit no.</th></tr></thead>
                    <tbody>
                    <?php foreach ($units as $u):
                        $uid2 = (int)$u['id'];
                        $t2 = $unitTags[$uid2] ?? ['airbnb' => false, 'det' => false, 'permit_no' => ''];
                    ?>
                        <tr data-unit-id="<?= $uid2 ?>" data-find="<?= h(strtolower(trim(($u['unit_number'] ?? '') . ' ' . ($u['building_name'] ?? '')))) ?>">
                            <td class="abnb-vac-unit"><?= h($u['unit_number'] ?? '') ?></td>
                            <td><?= h($u['building_name'] ?? '') ?></td>
                            <td class="abnb-c"><input type="checkbox" class="abnb-t-airbnb" <?= $t2['airbnb'] ? 'checked' : '' ?> aria-label="Listed on Airbnb"></td>
                            <td class="abnb-c"><input type="checkbox" class="abnb-t-det" <?= $t2['det'] ? 'checked' : '' ?> aria-label="DET permit"></td>
                            <td><input type="text" class="abnb-t-no" maxlength="60" value="<?= h($t2['permit_no']) ?>" placeholder="optional" <?= $t2['det'] ? '' : 'disabled' ?>></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="abnb-vac-foot">
                <span id="abnbTagMsg" aria-live="polite"></span>
                <span><button type="button" class="abnb-vac-copy" data-tag-close>Cancel</button>
                <button type="button" class="abnb-vac-save" id="abnbTagSave">Save</button></span>
            </div>
        </div>
    </div>
    <?php endif; ?>
    <script>
    (function () {
        // Unit filters: show only the unit rows that are on Airbnb / have a DET permit.
        var active = {};
        document.querySelectorAll('[data-unit-filter]').forEach(function (chip) {
            chip.addEventListener('click', function () {
                var k = chip.getAttribute('data-unit-filter');
                active[k] = !active[k];
                chip.classList.toggle('is-on', active[k]);
                document.querySelectorAll('.abnb-row').forEach(function (row) {
                    var ok = (!active.airbnb || row.getAttribute('data-airbnb') === '1') && (!active.det || row.getAttribute('data-det') === '1');
                    row.hidden = !ok;
                });
            });
        });
        var box = document.getElementById('abnbTag'), openBtn = document.getElementById('abnbTagOpen');
        if (!box || !openBtn) { return; }
        function open() { box.hidden = false; document.getElementById('abnbTagSearch').focus(); }
        function close() { box.hidden = true; openBtn.focus(); }
        openBtn.addEventListener('click', open);
        box.querySelectorAll('[data-tag-close]').forEach(function (el) { el.addEventListener('click', close); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !box.hidden) { close(); } });
        document.getElementById('abnbTagSearch').addEventListener('input', function () {
            var q = this.value.trim().toLowerCase();
            box.querySelectorAll('tbody tr').forEach(function (tr) { tr.hidden = q !== '' && tr.getAttribute('data-find').indexOf(q) === -1; });
        });
        box.querySelectorAll('.abnb-t-det').forEach(function (cb) {
            cb.addEventListener('change', function () { cb.closest('tr').querySelector('.abnb-t-no').disabled = !cb.checked; });
        });
        document.getElementById('abnbTagSave').addEventListener('click', function () {
            var rows = [], btn = this, msg = document.getElementById('abnbTagMsg');
            box.querySelectorAll('tbody tr').forEach(function (tr) {
                rows.push({ id: parseInt(tr.getAttribute('data-unit-id'), 10), airbnb: tr.querySelector('.abnb-t-airbnb').checked,
                    det: tr.querySelector('.abnb-t-det').checked, permit_no: tr.querySelector('.abnb-t-no').value });
            });
            var fd = new FormData();
            fd.append('_csrf', window.ARS_CSRF || '');
            fd.append('units', JSON.stringify(rows));
            btn.disabled = true; msg.textContent = 'Saving...';
            fetch('ajax_unit_tags.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    if (d.success) { msg.textContent = 'Saved'; window.location.reload(); }
                    else { msg.textContent = d.error || 'Could not save.'; btn.disabled = false; }
                })
                .catch(function () { msg.textContent = 'Could not save.'; btn.disabled = false; });
        });
    })();
    </script>

    <?php if (!$units): ?>
        <div class="abnb-empty"><?= ars_ui_empty_state('No units to show', 'Add short-term units to see occupancy.') ?></div>
    <?php else: ?>
    <div class="abnb-grid">
            <div class="abnb-head">
                <div class="abnb-head-unit"><?= h($monthShort) ?></div>
                <div class="abnb-head-days" style="<?= h($colsStyle) ?>">
                    <?php for ($d = 1; $d <= $daysInMonth; $d++):
                        $dateStr = sprintf('%04d-%02d-%02d', $year, $month, $d);
                        $dow = date('D', strtotime($dateStr));
                        $cls = 'abnb-head-day';
                        if (in_array($dow, ['Sat', 'Sun'], true)) {
                            $cls .= ' is-weekend';
                        }
                        if ($dateStr === $todayStr) {
                            $cls .= ' is-today';
                        } elseif ($dateStr < $todayStr) {
                            $cls .= ' is-past';
                        }
                    ?>
                    <div class="<?= $cls ?>">
                        <span class="abnb-dow"><?= substr($dow, 0, 3) ?></span>
                        <span class="abnb-dom"><?= $d ?></span>
                    </div>
                    <?php endfor; ?>
                </div>
            </div>

            <?php foreach ($units as $u):
                $uid = (int)$u['id'];
                $bars = $buildBars($bookingsByUnit[$uid] ?? []);
                $rates = $nightlyByUnit[$uid] ?? [];
                $unitNo = trim((string)($u['unit_number'] ?? ''));
                $unitTag = mb_substr(str_replace(' ', '', $unitNo) ?: '—', 0, 4);
                $unitName = trim((string)($u['listing_title'] ?? '')) !== ''
                    ? (string)$u['listing_title']
                    : ($unitNo !== '' ? 'Unit ' . $unitNo : 'Unit');
            ?>
            <?php $tg = $unitTags[$uid] ?? null; ?>
            <div class="abnb-row" data-airbnb="<?= $tg && $tg['airbnb'] ? '1' : '0' ?>" data-det="<?= $tg && $tg['det'] ? '1' : '0' ?>">
                <div class="abnb-unit">
                    <a href="unit_edit.php?id=<?= $uid ?>" title="<?= h(trim(($u['unit_number'] ?? '') . ' · ' . ($u['building_name'] ?? ''))) ?>">
                        <span class="abnb-unit-thumb" aria-hidden="true"><?= h($unitTag) ?></span>
                        <span class="abnb-unit-text">
                            <span class="abnb-unit-name"><?= h($unitName) ?> <?= $tagIcon($uid) ?></span>
                            <span class="abnb-unit-sub"><?= h($u['building_name'] ?? '') ?></span>
                        </span>
                    </a>
                </div>
                <div class="abnb-days" style="<?= h($colsStyle) ?>">
                    <?php if ($bars): ?>
                    <div class="abnb-bars" style="<?= h($halfColsStyle) ?>">
                        <?php foreach ($bars as $bar):
                            $barCls = 'abnb-bar ' . $bar['class']
                                . ($bar['open_start'] ? ' is-open-start' : '')
                                . ($bar['open_end'] ? ' is-open-end' : '')
                                . ($bar['narrow'] ? ' abnb-bar--narrow' : '')
                                . ' abnb-type-' . $bar['type'];
                        ?>
                        <a class="<?= h($barCls) ?>" data-stay-type="<?= h($bar['type']) ?>"
                           style="grid-column: <?= (int)$bar['start'] ?> / <?= (int)$bar['end'] ?>;<?= h($bar['split_style']) ?>"
                           href="booking_view.php?id=<?= (int)$bar['id'] ?>"
                           title="<?= h($bar['tooltip']) ?>">
                            <?php if (!empty($bar['paid_dot'])): $pd = $bar['paid_dot']; ?>
                            <span class="abnb-paid-dot" style="left: <?= h((string)$pd['pct']) ?>%;" title="<?= h($pd['text']) ?>">P</span>
                            <?php endif; ?>
                            <span class="abnb-bar-name"><?= h($bar['guest']) ?></span>
                            <span class="abnb-bar-meta"><span class="abnb-type-badge" title="<?= h($bar['type_label']) ?>"><?= h(strtoupper(substr($bar['type_label'], 0, 1))) ?></span><?php if (!empty($bar['airbnb'])): ?> <span class="abnb-type-badge abnb-type-badge--logo" title="Booked through Airbnb"><?= ARS_CAL_AIRBNB_SVG ?></span><?php endif; ?> <?= (int)$bar['nights'] ?>n</span>
                        </a>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

                    <?php for ($d = 1; $d <= $daysInMonth; $d++):
                        $dateStr = sprintf('%04d-%02d-%02d', $year, $month, $d);
                        $dow = date('D', strtotime($dateStr));
                        $dayAvail = $unitMaps[$uid][$dateStr] ?? 'available';
                        $isBlocked = in_array($dayAvail, ['maintenance', 'blocked'], true);

                        $cls = 'abnb-cell';
                        if (in_array($dow, ['Sat', 'Sun'], true)) {
                            $cls .= ' is-weekend';
                        }
                        if ($dateStr === $todayStr) {
                            $cls .= ' is-today';
                        } elseif ($dateStr < $todayStr) {
                            $cls .= ' is-past';
                        }
                        if ($isBlocked) {
                            $cls .= ' is-blocked';
                        }

                        // Airbnb shows a rate only on nights that are actually sellable.
                        $rate = $rates[$dateStr] ?? null;
                        $priceLabel = ($dayAvail === 'available' && $rate !== null && $rate > 0)
                            ? number_format($rate, 0)
                            : '';
                        $cellTitle = $isBlocked
                            ? 'Blocked · ' . date('j M Y', strtotime($dateStr))
                            : date('j M Y', strtotime($dateStr)) . ($priceLabel !== '' ? ' · ' . $currency . ' ' . $priceLabel : '');
                    ?>
                    <div class="<?= $cls ?>"
                         title="<?= h($cellTitle) ?>"
                         <?php if ($isBlocked): ?>
                             onclick="location.href='blocked_dates.php'"
                         <?php else: ?>
                             onclick="calCellClick(event, <?= $uid ?>, '<?= h($dateStr) ?>')"
                         <?php endif; ?>
                    ><?= h($priceLabel) ?></div>
                    <?php endfor; ?>

                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>

<div id="calCtxMenu" class="ars-cal-ctx" role="menu" aria-hidden="true">
    <a id="ctxBook" href="#" role="menuitem"><?= ars_ui_icon('calendar-plus', ['class' => 'h-4 w-4 text-ars-ink']) ?> New booking</a>
    <a id="ctxBlock" href="#" role="menuitem" class="is-danger"><?= ars_ui_icon('calendar-off', ['class' => 'h-4 w-4']) ?> Block date</a>
</div>

<?php
$pageScripts = <<<'JS'
<script>
const ctxMenu = document.getElementById('calCtxMenu');
let ctxVisible = false;

function calCellClick(e, unitId, dateStr) {
    e.stopPropagation();
    document.getElementById('ctxBook').href = 'booking_add.php?unit_id=' + unitId + '&check_in=' + dateStr;
    document.getElementById('ctxBlock').href = 'blocked_dates.php?prefill_unit=' + unitId + '&prefill_start=' + dateStr;
    ctxMenu.style.left = Math.min(e.clientX, window.innerWidth - 200) + 'px';
    ctxMenu.style.top = Math.min(e.clientY, window.innerHeight - 120) + 'px';
    ctxMenu.classList.add('show');
    ctxMenu.setAttribute('aria-hidden', 'false');
    ctxVisible = true;
}

document.addEventListener('click', function() {
    if (ctxVisible) {
        ctxMenu.classList.remove('show');
        ctxMenu.setAttribute('aria-hidden', 'true');
        ctxVisible = false;
    }
});
</script>
JS;
$GLOBALS['ars_shell_state']['pageScripts'] = $pageScripts;
ars_shell_end();

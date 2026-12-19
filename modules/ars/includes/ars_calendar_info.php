<?php
/**
 * Extra facts for the ARS calendar: what each stay's renewal looks like, what kind of stay it is,
 * and which units are about to become vacant. Read only: nothing here writes.
 */

/** A small Airbnb-style pin mark (our own drawing, in Airbnb's coral): marks Airbnb stays and Airbnb-listed units. */
const ARS_CAL_AIRBNB_SVG = '<svg class="abnb-ico" viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path fill="#ff385c" d="M12 2C8.1 2 5 5 5 8.8c0 4.7 5.1 10.7 6.4 12.1.3.3.9.3 1.2 0C13.9 19.5 19 13.5 19 8.8 19 5 15.900 2 12 2z"/><circle cx="12" cy="9" r="3" fill="#fff"/></svg>';

/**
 * The type the office set on the booking (monthly | nightly), or '' when nobody has chosen.
 * Without a choice: a monthly package, or any stay of 28 nights or more, is monthly; the rest is night stay.
 */
function ars_cal_stay_type_auto(array $b): string
{
    if (($b['pricing_mode'] ?? 'nightly') === 'monthly_package') {
        return 'monthly';
    }
    $nights = (int)floor((strtotime((string)$b['check_out']) - strtotime((string)$b['check_in'])) / 86400);
    return $nights >= 28 ? 'monthly' : 'nightly';
}

/** monthly | nightly: the office's choice if there is one, else the automatic type. */
function ars_cal_stay_type(array $b, string $override = ''): string
{
    return in_array($override, ['monthly', 'nightly'], true) ? $override : ars_cal_stay_type_auto($b);
}

/** @return array{monthly:string,nightly:string} */
function ars_cal_stay_type_labels(): array
{
    return ['monthly' => 'Monthly', 'nightly' => 'Night stay'];
}

/**
 * What the Renewals by Gmail case says for each booking: booking id => [text, tone].
 * tone: renew | leave | wait | none. Bookings with no case are left out.
 *
 * @param list<int> $bookingIds
 * @return array<int,array{text:string,tone:string}>
 */
function ars_cal_renewal_map(PDO $conn, int $companyId, array $bookingIds): array
{
    $bookingIds = array_values(array_unique(array_filter(array_map('intval', $bookingIds))));
    if (!$bookingIds) {
        return [];
    }
    try {
        if (!$conn->query("SHOW TABLES LIKE 'ars_renewal_case'")->fetch()) {
            return [];
        }
        $hasIntent = (bool)$conn->query("SHOW COLUMNS FROM ars_renewal_case LIKE 'reply_intent'")->fetch();
        $in = implode(',', array_fill(0, count($bookingIds), '?'));
        $sel = 'booking_id, stage, first_at, reminder_at, replied_at, contract_at, signed_at, paid_at, declined_at'
            . ($hasIntent ? ', reply_intent' : ", NULL AS reply_intent");
        $st = $conn->prepare("SELECT {$sel} FROM ars_renewal_case WHERE company_id = ? AND booking_id IN ({$in})");
        $st->execute(array_merge([$companyId], $bookingIds));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    foreach ($rows as $r) {
        $intent = (string)($r['reply_intent'] ?? '');
        if (!empty($r['declined_at'])) {
            $v = ['Vacating (confirmed not renewing)', 'leave'];
        } elseif (!empty($r['paid_at'])) {
            $v = ['Renewing (paid)', 'renew'];
        } elseif (!empty($r['signed_at'])) {
            $v = ['Renewing (contract signed)', 'renew'];
        } elseif (!empty($r['contract_at'])) {
            $v = ['Renewing (contract sent)', 'renew'];
        } elseif ($intent === 'renew') {
            $v = ['Wants to renew', 'renew'];
        } elseif ($intent === 'move_out') {
            $v = ['Vacating', 'leave'];
        } elseif ($intent === 'negotiating') {
            $v = ['Negotiating', 'wait'];
        } elseif (!empty($r['replied_at'])) {
            $v = ['Replied, not clear yet', 'wait'];
        } elseif (!empty($r['reminder_at'])) {
            $v = ['Reminder sent, waiting for reply', 'wait'];
        } elseif (!empty($r['first_at'])) {
            $v = ['1st email sent, waiting for reply', 'wait'];
        } else {
            $v = ['Not asked yet', 'none'];
        }
        $out[(int)$r['booking_id']] = ['text' => $v[0], 'tone' => $v[1]];
    }
    return $out;
}

/**
 * What the Gmail thread says for each booking: the guest's last reply (as Reem read it), or when we last wrote to them.
 *
 * @param list<int> $bookingIds
 * @return array<int,string> booking id => one line
 */
function ars_cal_mail_map(PDO $conn, int $companyId, array $bookingIds): array
{
    $bookingIds = array_values(array_unique(array_filter(array_map('intval', $bookingIds))));
    if (!$bookingIds) {
        return [];
    }
    try {
        if (!$conn->query("SHOW TABLES LIKE 'ars_renewal_case'")->fetch()) {
            return [];
        }
        $hasSummary = (bool)$conn->query("SHOW COLUMNS FROM ars_renewal_case LIKE 'reply_summary'")->fetch();
        $in = implode(',', array_fill(0, count($bookingIds), '?'));
        $st = $conn->prepare('SELECT booking_id, first_at, reminder_at, replied_at, ' . ($hasSummary ? 'reply_summary' : "'' AS reply_summary")
            . " FROM ars_renewal_case WHERE company_id = ? AND booking_id IN ({$in})");
        $st->execute(array_merge([$companyId], $bookingIds));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
    $d = static function ($v): string {
        return date('j M', strtotime((string)$v));
    };
    $out = [];
    foreach ($rows as $r) {
        if (!empty($r['replied_at'])) {
            $sum = trim((string)$r['reply_summary']);
            $out[(int)$r['booking_id']] = 'Guest replied ' . $d($r['replied_at']) . ($sum !== '' ? ': ' . $sum : '');
        } elseif (!empty($r['reminder_at'])) {
            $out[(int)$r['booking_id']] = 'Reminder sent ' . $d($r['reminder_at']) . ', no reply yet';
        } elseif (!empty($r['first_at'])) {
            $out[(int)$r['booking_id']] = 'Email sent ' . $d($r['first_at']) . ', no reply yet';
        }
    }
    return $out;
}

/**
 * For a unit that goes vacant on $from: the next Airbnb reservation after that day, and how long the unit stays open
 * (until the next booking of any kind or the next blocked date). From saifsys's own bookings and blocks,
 * not read from Airbnb itself.
 *
 * @return array{next:?array{check_in:string,check_out:string,guest:string},open_until:?string}
 */
function ars_cal_airbnb_window(PDO $conn, int $companyId, int $unitId, int $exceptBookingId, string $from): array
{
    $ab = $conn->prepare("SELECT b.check_in, b.check_out, g.first_name, g.last_name FROM ars_bookings b
        LEFT JOIN ars_guests g ON g.id = b.guest_id
        WHERE b.company_id = ? AND b.unit_id = ? AND b.id <> ? AND b.booking_source = 'airbnb' AND b.check_in >= ?
          AND b.status NOT IN ('cancelled','expired') ORDER BY b.check_in LIMIT 1");
    $ab->execute([$companyId, $unitId, $exceptBookingId, $from]);
    $r = $ab->fetch(PDO::FETCH_ASSOC);
    $next = $r ? ['check_in' => $r['check_in'], 'check_out' => $r['check_out'], 'guest' => trim($r['first_name'] . ' ' . $r['last_name'])] : null;

    $nb = $conn->prepare("SELECT MIN(check_in) FROM ars_bookings WHERE company_id = ? AND unit_id = ? AND id <> ? AND check_in >= ?
        AND status NOT IN ('cancelled','expired')");
    $nb->execute([$companyId, $unitId, $exceptBookingId, $from]);
    $until = $nb->fetchColumn() ?: null;
    try {
        $bl = $conn->prepare('SELECT MIN(start_date) FROM ars_blocked_dates WHERE company_id = ? AND unit_id = ? AND end_date >= ? AND start_date >= ?');
        $bl->execute([$companyId, $unitId, $from, $from]);
        $blk = $bl->fetchColumn();
        if ($blk && (!$until || $blk < $until)) {
            $until = $blk;
        }
    } catch (Throwable $e) {
        // no blocked-dates table: only bookings limit it
    }
    return ['next' => $next, 'open_until' => $until];
}

/**
 * Stays that end within $days days and the next arrival in the same unit, if any.
 *
 * @return list<array<string,mixed>>
 */
function ars_cal_vacancies(PDO $conn, int $companyId, int $days, string $today): array
{
    $end = date('Y-m-d', strtotime($today . ' +' . max(1, $days) . ' days'));
    $occEnd = 'COALESCE(b.actual_check_out, b.check_out)';
    $st = $conn->prepare("
        SELECT b.id, b.unit_id, b.booking_number, b.status, {$occEnd} AS ends_on,
               g.first_name, g.last_name, u.unit_number
        FROM ars_bookings b
        JOIN re_units u ON u.id = b.unit_id
        LEFT JOIN ars_guests g ON g.id = b.guest_id
        WHERE b.company_id = ? AND b.status IN ('confirmed','checked_in')
          AND {$occEnd} >= ? AND {$occEnd} <= ?
        ORDER BY {$occEnd}, u.unit_number
    ");
    $st->execute([$companyId, $today, $end]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) {
        return [];
    }
    $nextSt = $conn->prepare("
        SELECT MIN(check_in) FROM ars_bookings
        WHERE company_id = ? AND unit_id = ? AND id <> ? AND check_in >= ?
          AND status NOT IN ('cancelled','expired')
    ");
    $renew = ars_cal_renewal_map($conn, $companyId, array_column($rows, 'id'));
    $mail = ars_cal_mail_map($conn, $companyId, array_column($rows, 'id'));
    foreach ($rows as &$r) {
        $nextSt->execute([$companyId, (int)$r['unit_id'], (int)$r['id'], $r['ends_on']]);
        $next = $nextSt->fetchColumn();
        $r['next_arrival'] = $next ?: null;
        $r['days_left'] = (int)floor((strtotime($r['ends_on']) - strtotime($today)) / 86400);
        $r['renewal'] = $renew[(int)$r['id']] ?? ['text' => 'Not asked yet', 'tone' => 'none'];
        $r['mail'] = $mail[(int)$r['id']] ?? 'No email sent yet';
        $r['airbnb'] = ars_cal_airbnb_window($conn, $companyId, (int)$r['unit_id'], (int)$r['id'], (string)$r['ends_on']);
        $r['guest'] = trim((string)$r['first_name'] . ' ' . (string)$r['last_name']);
    }
    unset($r);
    return $rows;
}

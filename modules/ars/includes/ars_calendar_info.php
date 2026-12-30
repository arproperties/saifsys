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
 * The office's own changes to the Upcoming vacancies list: a booking added by hand (shown even when it ends later
 * than the window) or hidden (an automatic row taken off). Kept in ars_vacancy_pins; the table is made on first use.
 */
function ars_vacancy_pins_ensure(PDO $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $conn->exec("CREATE TABLE IF NOT EXISTS ars_vacancy_pins (
        company_id INT NOT NULL,
        booking_id INT NOT NULL,
        mode VARCHAR(4) NOT NULL DEFAULT 'add',
        created_by INT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (company_id, booking_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** @return array<int,string> booking id => 'add' | 'hide' */
function ars_vacancy_pins(PDO $conn, int $companyId): array
{
    ars_vacancy_pins_ensure($conn);
    $st = $conn->prepare('SELECT booking_id, mode FROM ars_vacancy_pins WHERE company_id = ?');
    $st->execute([$companyId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['booking_id']] = (string)$r['mode'];
    }
    return $out;
}

/**
 * Add a booking's unit to the list ('add'), or take its row off ('remove'). Removing a row that was added by hand
 * just forgets it; removing an automatic row hides that booking.
 */
function ars_vacancy_pin_change(PDO $conn, int $companyId, int $bookingId, string $action, int $userId, string $today): void
{
    ars_vacancy_pins_ensure($conn);
    $chk = $conn->prepare("SELECT COUNT(*) FROM ars_bookings WHERE id = ? AND company_id = ? AND status IN ('confirmed','checked_in')");
    $chk->execute([$bookingId, $companyId]);
    if (!(int)$chk->fetchColumn()) {
        throw new RuntimeException('That booking is not on the list of current or coming stays.');
    }
    $cur = ars_vacancy_pins($conn, $companyId)[$bookingId] ?? '';
    if ($action === 'add') {
        if ($cur === 'add') {
            return;
        }
        $conn->prepare("REPLACE INTO ars_vacancy_pins (company_id, booking_id, mode, created_by) VALUES (?, ?, 'add', ?)")
            ->execute([$companyId, $bookingId, $userId ?: null]);
        return;
    }
    if ($cur === 'add') {
        $conn->prepare('DELETE FROM ars_vacancy_pins WHERE company_id = ? AND booking_id = ?')->execute([$companyId, $bookingId]);
        return;
    }
    $conn->prepare("REPLACE INTO ars_vacancy_pins (company_id, booking_id, mode, created_by) VALUES (?, ?, 'hide', ?)")
        ->execute([$companyId, $bookingId, $userId ?: null]);
}

/**
 * Units that can be added to the list: for each unit, the stay that ends first from today on, left out when it is
 * already on the list (ids in $onList).
 *
 * @param list<int> $onList
 * @return list<array{id:int,unit_id:int,unit_number:string,guest:string,ends_on:string}>
 */
function ars_vacancy_candidates(PDO $conn, int $companyId, string $today, array $onList): array
{
    $occEnd = 'COALESCE(b.actual_check_out, b.check_out)';
    $st = $conn->prepare("
        SELECT b.id, b.unit_id, {$occEnd} AS ends_on, u.unit_number, g.first_name, g.last_name
        FROM ars_bookings b
        JOIN re_units u ON u.id = b.unit_id
        LEFT JOIN ars_guests g ON g.id = b.guest_id
        WHERE b.company_id = ? AND b.status IN ('confirmed','checked_in') AND {$occEnd} >= ?
        ORDER BY {$occEnd}, u.unit_number
    ");
    $st->execute([$companyId, $today]);
    $seen = [];
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $uid = (int)$r['unit_id'];
        if (isset($seen[$uid])) {
            continue; // only the stay that ends first
        }
        $seen[$uid] = true;
        if (in_array((int)$r['id'], $onList, true)) {
            continue;
        }
        $out[] = ['id' => (int)$r['id'], 'unit_id' => $uid, 'unit_number' => (string)$r['unit_number'],
            'guest' => trim((string)$r['first_name'] . ' ' . (string)$r['last_name']), 'ends_on' => (string)$r['ends_on']];
    }
    usort($out, function ($a, $b) { return strnatcasecmp($a['unit_number'], $b['unit_number']); });
    return $out;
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
    $pins = ars_vacancy_pins($conn, $companyId);
    $added = array_keys(array_filter($pins, function ($m) { return $m === 'add'; }));
    // The stays ending in the window, plus the ones added by hand (whenever they end).
    $orAdded = $added ? ' OR b.id IN (' . implode(',', array_map('intval', $added)) . ')' : '';
    $st = $conn->prepare("
        SELECT b.id, b.unit_id, b.booking_number, b.status, {$occEnd} AS ends_on,
               g.first_name, g.last_name, u.unit_number
        FROM ars_bookings b
        JOIN re_units u ON u.id = b.unit_id
        LEFT JOIN ars_guests g ON g.id = b.guest_id
        WHERE b.company_id = ? AND b.status IN ('confirmed','checked_in')
          AND (({$occEnd} >= ? AND {$occEnd} <= ?){$orAdded})
        ORDER BY {$occEnd}, u.unit_number
    ");
    $st->execute([$companyId, $today, $end]);
    $rows = array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC), function ($r) use ($pins) {
        return ($pins[(int)$r['id']] ?? '') !== 'hide'; // taken off by the office
    }));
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
        $r['pinned'] = ($pins[(int)$r['id']] ?? '') === 'add';
    }
    unset($r);
    return $rows;
}

/**
 * Units that are empty today: no confirmed / checked-in stay covers today (a stay ending today is on the ending list).
 * Each row: unit_id, unit_number, since (the last check-out, or null), next_arrival (the next check-in, or null).
 *
 * @param array<int,array<string,mixed>> $units the units the calendar shows
 */
function ars_cal_vacant_now(PDO $conn, int $companyId, array $units, string $today): array
{
    $ids = array_map('intval', array_column($units, 'id'));
    if (!$ids) {
        return [];
    }
    $in = implode(',', $ids);
    $occEnd = 'COALESCE(b.actual_check_out, b.check_out)';
    $busy = $conn->prepare("
        SELECT DISTINCT b.unit_id FROM ars_bookings b
        WHERE b.company_id = ? AND b.unit_id IN ({$in}) AND b.status IN ('confirmed','checked_in')
          AND b.check_in <= ? AND {$occEnd} >= ?
    ");
    $busy->execute([$companyId, $today, $today]);
    $busyIds = array_map('intval', $busy->fetchAll(PDO::FETCH_COLUMN));
    $info = $conn->prepare("
        SELECT MAX(CASE WHEN {$occEnd} < ? THEN {$occEnd} END) AS since, MIN(CASE WHEN b.check_in > ? THEN b.check_in END) AS next_arrival
        FROM ars_bookings b
        WHERE b.company_id = ? AND b.unit_id = ? AND b.status IN ('confirmed','checked_in','checked_out')
    ");
    $rows = [];
    foreach ($units as $u) {
        $uid = (int)$u['id'];
        if (in_array($uid, $busyIds, true)) {
            continue;
        }
        $info->execute([$today, $today, $companyId, $uid]);
        $i = $info->fetch(PDO::FETCH_ASSOC) ?: [];
        $rows[] = ['unit_id' => $uid, 'unit_number' => (string)($u['unit_number'] ?? ''), 'since' => $i['since'] ?? null, 'next_arrival' => $i['next_arrival'] ?? null];
    }
    usort($rows, function ($a, $b) { return strnatcasecmp($a['unit_number'], $b['unit_number']); });
    return $rows;
}

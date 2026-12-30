<?php
/**
 * Recurrent Income — calendar: a timeline of the month. One line for each room's bedspace,
 * one column for each day, a bar for each tenant's stay coloured by what has been paid.
 * Read only: nothing is saved here.
 *
 *   calendar.php?month=2026-12&building=3
 */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/../../includes/url_helper.php';
require_once __DIR__ . '/includes/rpay_helper.php';

require_login(get_application_web_root() . '/login');
$code = rpay_boot($conn);

$rpayBase = get_application_web_root() . '/modules/recurring_payments';

// Beds of a room that pay together (set by hand from the calendar): bed => group, kept in saifsys.
function rc_groups_ensure(PDO $conn): void
{
    $conn->exec("CREATE TABLE IF NOT EXISTS rpay_bed_pay_groups (
        bed_id INT NOT NULL PRIMARY KEY,
        room_id INT NOT NULL,
        group_key VARCHAR(32) NOT NULL,
        group_name VARCHAR(80) NOT NULL DEFAULT '',
        created_by INT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_room (room_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
/** room id => group key => ['name' => , 'beds' => [bed ids]] */
function rc_groups(PDO $conn): array
{
    $out = [];
    try {
        rc_groups_ensure($conn);
        foreach ($conn->query('SELECT bed_id, room_id, group_key, group_name FROM rpay_bed_pay_groups ORDER BY room_id, group_key')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['room_id']][$r['group_key']]['name'] = (string)$r['group_name'];
            $out[(int)$r['room_id']][$r['group_key']]['beds'][] = (int)$r['bed_id'];
        }
    } catch (PDOException $e) {
        error_log('recurrent income: bed groups could not be read: ' . $e->getMessage());
    }
    return $out;
}
/**
 * Whose a payment is: ['bed' => id] (one tenant), ['group' => key] (beds that pay together) or null (it names no one).
 * A bed number in the title wins; then a group's name in the title; a room with one group gives it the payments that name no bed.
 */
function rc_assign(array $occupied, array $groups, array $d): ?array
{
    $title = (string)($d['title'] ?? '');
    $memberOf = [];
    foreach ($groups as $k => $g) { foreach ($g['beds'] as $bid) { $memberOf[$bid] = $k; } }
    if (!$groups) {
        $t = rpay_payment_tenant($occupied, $title);
        return $t ? ['bed' => (int)$t['id']] : null;
    }
    if (preg_match('/(?:bed\s*space|partition)\s*#?\s*0*(\d{1,3})/i', $title, $m)) {
        foreach ($occupied as $t) {
            if ((int)$t['bed_no'] === (int)$m[1]) { return isset($memberOf[(int)$t['id']]) ? ['group' => $memberOf[(int)$t['id']]] : ['bed' => (int)$t['id']]; }
        }
    }
    foreach ($groups as $k => $g) {
        if ($g['name'] !== '' && stripos($title, $g['name']) !== false) { return ['group' => $k]; }
    }
    return count($groups) === 1 ? ['group' => (string)array_key_first($groups)] : null;
}

// Group beds that pay together / take them apart (this page's own small table; nothing goes to Reem).
if (in_array($_GET['ajax'] ?? '', ['savegroup', 'ungroup'], true)) {
    header('Content-Type: application/json; charset=utf-8');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify(false)) {
        http_response_code(419);
        echo json_encode(['error' => 'Please reload the page and try again.']);
        exit;
    }
    try {
        rc_groups_ensure($conn);
        $roomId = (int)($_POST['room'] ?? 0);
        $room = rpay_rooms($conn)[$roomId] ?? null;
        if (!$room) { throw new RuntimeException('That room could not be found.'); }
        $uid = (int)(function_exists('current_user_id') ? current_user_id() : 0) ?: null;
        if ($_GET['ajax'] === 'ungroup') {
            $key = preg_replace('/[^a-z0-9]/i', '', (string)($_POST['key'] ?? ''));
            $conn->prepare('DELETE FROM rpay_bed_pay_groups WHERE room_id = ? AND group_key = ?')->execute([$roomId, $key]);
            echo json_encode(['ok' => true]);
            exit;
        }
        $occIds = [];
        foreach (rpay_room_beds($conn, $roomId) as $b) { if ($b['status'] === 'occupied') { $occIds[] = (int)$b['id']; } }
        $beds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['beds'] ?? [])), function ($id) use ($occIds) { return in_array($id, $occIds, true); })));
        if (count($beds) < 2) { throw new RuntimeException('Tick at least two occupied beds to pay together.'); }
        $key = preg_replace('/[^a-z0-9]/i', '', (string)($_POST['key'] ?? ''));
        if ($key === '') { $key = 'g' . bin2hex(random_bytes(4)); }
        $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 80);
        $conn->beginTransaction();
        $conn->prepare('DELETE FROM rpay_bed_pay_groups WHERE room_id = ? AND group_key = ?')->execute([$roomId, $key]);
        $conn->prepare('DELETE FROM rpay_bed_pay_groups WHERE room_id = ? AND bed_id IN (' . implode(',', $beds) . ')')->execute([$roomId]);
        $put = $conn->prepare('INSERT INTO rpay_bed_pay_groups (bed_id, room_id, group_key, group_name, created_by) VALUES (?, ?, ?, ?, ?)');
        foreach ($beds as $bid) { $put->execute([$bid, $roomId, $key, $name, $uid]); }
        // a group left with a single bed is no group
        $conn->prepare('DELETE FROM rpay_bed_pay_groups WHERE room_id = ? AND group_key IN (SELECT k FROM (SELECT group_key AS k FROM rpay_bed_pay_groups WHERE room_id = ? GROUP BY group_key HAVING COUNT(*) < 2) x)')->execute([$roomId, $roomId]);
        $conn->commit();
        echo json_encode(['ok' => true, 'key' => $key]);
    } catch (Throwable $e) {
        if ($conn->inTransaction()) { $conn->rollBack(); }
        http_response_code(400);
        echo json_encode(['error' => $e instanceof RuntimeException ? $e->getMessage() : 'Could not save.']);
    }
    exit;
}

// The month shown and the building.
$month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string)($_GET['month'] ?? '')) ? (string)$_GET['month'] : date('Y-m');
$first = DateTime::createFromFormat('!Y-m-d', $month . '-01');
$last = DateTime::createFromFormat('!Y-m-d', $month . '-' . $first->format('t'));
// Or any From / To dates (up to about 3 months).
$rangeOn = false;
$fromQ = DateTime::createFromFormat('!Y-m-d', (string)($_GET['from'] ?? ''));
$toQ = DateTime::createFromFormat('!Y-m-d', (string)($_GET['to'] ?? ''));
if ($fromQ && $toQ && $toQ >= $fromQ) {
    $rangeOn = true;
    $first = $fromQ;
    $last = min($toQ, (clone $fromQ)->modify('+92 days'));
    $month = $first->format('Y-m');
}
$days = (int)$first->diff($last)->days + 1;
$firstS = $first->format('Y-m-d');
$lastS = $last->format('Y-m-d');
$prev = (clone $first)->modify('-1 month')->format('Y-m');
$next = (clone $first)->modify('+1 month')->format('Y-m');
// Previous / next of a custom range: the same number of days either side.
$prevRange = ['from' => (clone $first)->modify('-' . $days . ' days')->format('Y-m-d'), 'to' => (clone $first)->modify('-1 day')->format('Y-m-d')];
$nextRange = ['from' => (clone $last)->modify('+1 day')->format('Y-m-d'), 'to' => (clone $last)->modify('+' . $days . ' days')->format('Y-m-d')];
// The months the range touches, and the one before (its last payments run into the range).
$rangeMonths = [];
for ($mm = new DateTime($first->format('Y-m-01')); $mm <= $last; $mm->modify('+1 month')) { $rangeMonths[] = $mm->format('Y-m'); }
// The column (1..days) of a date, kept inside the range.
$col = function (string $ymd) use ($first, $days) {
    $dt = DateTime::createFromFormat('!Y-m-d', substr($ymd, 0, 10));
    if (!$dt) { return 1; }
    $n = (int)$first->diff($dt)->format('%r%a') + 1;
    return max(1, min($days, $n));
};
$inRange = function (string $ymd) use ($firstS, $lastS) { $y = substr($ymd, 0, 10); return $y >= $firstS && $y <= $lastS; };
$today = date('Y-m-d');
// One payment as a line of words for the hover box.
$dueText = function (array $d) use ($today): string {
    $amount = (float)($d['amount'] ?? 0);
    $got = (float)($d['received'] ?? 0);
    if (($d['status'] ?? '') === 'paid') {
        $st = 'Paid' . (!empty($d['paid_on']) ? ' ' . rpay_date($d['paid_on']) : '');
    } elseif ($got > 0) {
        $st = 'Part paid, ' . rpay_money($got) . ' received, ' . rpay_money($amount - $got) . ' left';
    } elseif ((string)$d['due_date'] <= $today) {
        $st = (string)$d['due_date'] === $today ? 'Due today' : 'Overdue ' . max(1, (int)((strtotime($today) - strtotime((string)$d['due_date'])) / 86400)) . ' days';
    } else {
        $st = 'Not due yet';
    }
    $more = [];
    if ($got > 0 && !empty($d['paid_by'])) { $more[] = 'Received by ' . $d['paid_by']; }
    if ($got > 0 && !empty($d['account']['name'])) { $more[] = 'Into ' . $d['account']['name']; }
    if (!empty($d['attachment']) || !empty($d['receipt_files'])) { $more[] = 'Has attachments'; }
    return 'Due ' . rpay_date($d['due_date'] ?? '') . ' · ' . rpay_money($amount) . ' · ' . $st . ($more ? "\n" . implode(' · ', $more) : '');
};

// One payment for the side panel (and the money details that go with it).
$payRow = function ($d) use ($rpayBase, $today) {
    $amount = (float)($d['amount'] ?? 0);
    $got = (float)($d['received'] ?? 0);
    $paid = ($d['status'] ?? '') === 'paid';
    $st = $paid ? 'Paid' : ($got > 0 ? 'Part paid' : ((string)$d['due_date'] <= $today ? ((string)$d['due_date'] === $today ? 'Due today' : 'Overdue') : 'Not due yet'));
    return ['title' => (string)($d['title'] ?? ''), 'date' => rpay_date($d['due_date'] ?? ''), 'amount' => rpay_money($amount),
        'received' => rpay_money($got), 'status' => $st, 'url' => $rpayBase . '/due_detail.php?due=' . (int)$d['id'],
        'by' => $got > 0 ? trim((!empty($d['paid_on']) ? rpay_date($d['paid_on']) : '') . (!empty($d['paid_by']) ? ' · ' . $d['paid_by'] : ''), ' ·') : '',
        'account' => $got > 0 ? (string)($d['account']['name'] ?? '') : '', 'files' => !empty($d['attachment']) || !empty($d['receipt_files']),
        'paid' => $paid, 'pay' => $rpayBase . '/pay.php?due=' . (int)$d['id'], 'edit' => $rpayBase . '/due_edit.php?due=' . (int)$d['id']];
};
// A line's payments as the panel lists them: still unpaid (oldest first), and received (newest first).
$splitDues = function (array $all) use ($payRow): array {
    usort($all, function ($x, $y) { return strcmp((string)$x['due_date'], (string)$y['due_date']); });
    $up = $hist = [];
    foreach ($all as $d) { if (($d['status'] ?? '') !== 'paid') { $up[] = $payRow($d); } }
    foreach (array_reverse($all) as $d) { if ((float)($d['received'] ?? 0) > 0 || ($d['status'] ?? '') === 'paid') { $hist[] = $payRow($d); } }
    return ['upcoming' => $up, 'history' => $hist];
};
// What was read from Reem is kept for 2 minutes in this person's session, so moving about does not read it again.
// A save made through this module empties it (rpay_reem); ?fresh=1 reads again.
$cacheGet = function (string $key, callable $load, int $ttl = 120) use ($code) {
    $k = md5($code . '|' . $key);
    $c = $_SESSION['rc_cache'][$k] ?? null;
    if ($c && $c['at'] > time() - $ttl && empty($_GET['fresh'])) {
        return $c['v'];
    }
    $v = $load();
    $_SESSION['rc_cache'][$k] = ['at' => time(), 'v' => $v];
    if (count($_SESSION['rc_cache']) > 40) {
        $_SESSION['rc_cache'] = array_slice($_SESSION['rc_cache'], -25, null, true);
    }
    return $v;
};
$monthDues = function (string $m, int $b) use ($code, $cacheGet): array {
    return $cacheGet('m' . $m . '|' . $b, function () use ($code, $m, $b) {
        return rpay_reem($code, 'GET', '?' . http_build_query(['month' => $m] + ($b ? ['building' => $b] : [])))['dues'] ?? [];
    });
};
$lineKey = function (array $d): string { return (string)((int)($d['entry_id'] ?? 0) ?: md5(($d['title'] ?? '') . '|' . ($d['unit'] ?? ''))); };
$groupsAll = rpay_all_groups($conn);
$headGroup = rpay_head_group_map($conn);
$roomHeads = [];
foreach ($headGroup as $hid => $g) {
    if (!empty($groupsAll[$g['id']]['has_rooms'])) {
        $roomHeads[$hid] = true; // the rooms show these
    }
}

// The side panel asks for a line's full history only when it is opened.
if (($_GET['ajax'] ?? '') === 'panel') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $all = [];
        if (($_GET['type'] ?? '') === 'bed') {
            $roomId = (int)($_GET['room'] ?? 0);
            $bedId = (int)($_GET['bed'] ?? 0);
            $room = rpay_rooms($conn)[$roomId] ?? null;
            if (!$room) { throw new BinvError('That room could not be found.', 404); }
            $pays = $cacheGet('room' . $roomId, function () use ($conn, $code, $roomId, $room) { return rpay_rooms_payments($conn, $code, [$roomId => $room])[$roomId] ?? []; });
            $occ = array_values(array_filter(rpay_room_beds($conn, $roomId), function ($b) { return $b['status'] === 'occupied'; }));
            $occIds = array_map('intval', array_column($occ, 'id'));
            $gNow = [];
            foreach ((rc_groups($conn)[$roomId] ?? []) as $gk => $g) { $g['beds'] = array_values(array_intersect($g['beds'], $occIds)); if (count($g['beds']) >= 2) { $gNow[$gk] = $g; } }
            $grpKey = preg_replace('/[^a-z0-9]/i', '', (string)($_GET['group'] ?? ''));
            foreach ($pays as $d) {
                $a = rc_assign($occ, $gNow, $d);
                if ($grpKey !== '') { if ($a && ($a['group'] ?? '') === $grpKey) { $all[] = $d; } }
                elseif (($a && ($a['bed'] ?? 0) === $bedId) || (!$a && $bedId === 0)) { $all[] = $d; }
            }
        } else {
            $key = (string)($_GET['key'] ?? '');
            $base = DateTime::createFromFormat('!Y-m-d', (preg_match('/^\d{4}-\d{2}$/', (string)($_GET['month'] ?? '')) ? $_GET['month'] : date('Y-m')) . '-01');
            for ($k = -5; $k <= 3; $k++) {
                foreach ($monthDues((clone $base)->modify(($k >= 0 ? '+' : '') . $k . ' month')->format('Y-m'), 0) as $d) {
                    if (!isset($roomHeads[(int)($d['head']['id'] ?? 0)]) && $lineKey($d) === $key) { $all[] = $d; }
                }
            }
        }
        echo json_encode($splitDues($all));
    } catch (BinvError $e) {
        http_response_code(502);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

try {
    $buildings = rpay_reem($code, 'GET', '/entries')['buildings'] ?? [];
} catch (BinvError $e) {
    rpay_stop($e);
}
$allRooms = rpay_rooms($conn);
$withRooms = array_unique(array_map(function ($r) { return (int)$r['building_id']; }, $allRooms));
$building = (int)($_GET['building'] ?? 0);
if ($building && !in_array($building, array_map(function ($b) { return (int)$b['id']; }, $buildings), true)) {
    $building = 0; // 0: all buildings
}
$rooms = rpay_rooms($conn, $building);

// This month's payments of these rooms (the same matching as the room pages: moved by hand, the entry's room, then the unit or title).
$payments = array_fill_keys(array_keys($rooms), []);
$payErr = '';
try {
    $moves = rpay_due_room_moves($conn);
    $entryRooms = rpay_entry_room_picks($conn);
    $byKey = [];
    foreach ($allRooms as $r) {
        $k = rpay_room_key((string)$r['name']);
        $byKey[$r['building_id'] . ':' . ($k !== '' ? $k : strtolower((string)$r['name']))] = (int)$r['id'];
    }
    $roomDues = [];
    foreach (array_merge([$prev], $rangeMonths) as $rm) { $roomDues = array_merge($roomDues, $monthDues($rm, 0)); }
    foreach ($roomDues as $d) {
        $id = (int)$d['id'];
        $room = 0;
        if (isset($moves[$id]) && isset($allRooms[$moves[$id]])) {
            $room = $moves[$id];
        } elseif (($picked = $entryRooms[(int)($d['entry_id'] ?? 0)] ?? 0) && isset($allRooms[$picked])) {
            $room = $picked;
        } elseif (isset($roomHeads[(int)($d['head']['id'] ?? 0)])) {
            foreach ([(string)($d['head']['name'] ?? ''), (string)($d['unit'] ?? ''), (string)($d['title'] ?? '')] as $str) {
                $k = rpay_room_key($str);
                if ($k !== '' && isset($byKey[(int)($d['building']['id'] ?? 0) . ':' . $k])) { $room = $byKey[(int)($d['building']['id'] ?? 0) . ':' . $k]; break; }
            }
        }
        if ($room && isset($payments[$room])) { $payments[$room][] = $d; }
    }
} catch (BinvError $e) {
    $payErr = $e->getMessage();
}
$empNames = [];
try {
    $empNames = $conn->query('SELECT id, full_name FROM employees')->fetchAll(PDO::FETCH_KEY_PAIR);
} catch (PDOException $e) {
}
$datesOn = rpay_bed_dates_ready($conn);

// The days a payment covers: its period when it has one, otherwise a month from its due date. And its status word.
$payPeriod = function (array $d) use ($conn) {
    $per = rpay_line_period($d, null, rpay_saved_periods($conn, [(int)$d['id']]));
    $pf = (string)($per['from'] ?: $d['due_date']);
    $pt = (string)($per['to'] ?: '');
    if ($pt === '' || $pt < $pf) { $pt = date('Y-m-d', strtotime($pf . ' +1 month -1 day')); }
    return [$pf, $pt];
};
$payState = function (array $d) use ($today) {
    $got = (float)($d['received'] ?? 0);
    if (($d['status'] ?? '') === 'paid') { return 'paid'; }
    if ($got > 0) { return 'part'; }
    return (string)$d['due_date'] <= $today ? 'late' : 'soon';
};
$lines = []; // one per bed: room, bed, who, bar (from, to day numbers) and the payments that fall in the month
$totals = ['due' => 0.0, 'paid' => 0.0, 'overdue' => 0];
$groupsByRoom = rc_groups($conn);
$rankOf = ['none' => 0, 'paid' => 1, 'soon' => 2, 'part' => 3, 'late' => 4];
// One row for payments that cover several beds together (a whole room, or a group of beds): its bars are the payments' own days.
$poolLine = function (array $room, array $pairs, string $rowName, string $rowSub, int $count, string $groupKey, string $groupName, array $members, array $allBeds) use ($col, $firstS, $lastS, $inRange, $payState, $dueText, $rpayBase, $month, &$totals, $rankOf) {
    $state = 'none'; $wbars = []; $inPays = [];
    usort($pairs, function ($x, $y) { return strcmp($x['pf'], $y['pf']); });
    foreach ($pairs as $w) {
        $d = $w['d']; $st = $payState($d);
        if ($inRange((string)$d['due_date'])) {
            $amount = (float)($d['amount'] ?? 0); $got = (float)($d['received'] ?? 0);
            $totals['due'] += $amount; $totals['paid'] += min($got, $amount);
            if ($st === 'late') { $totals['overdue']++; }
            $inPays[] = $d;
        }
        if ($rankOf[$st] > $rankOf[$state]) { $state = $st; }
        $wbars[] = ['from' => $col(max($w['pf'], $firstS)), 'to' => $col(min($w['pt'], $lastS)), 'st' => $st, 'open_start' => $w['pf'] < $firstS, 'open_end' => $w['pt'] > $lastS,
            'amount' => (float)($d['amount'] ?? 0), 'tip' => $dueText($d) . "\nCovers " . rpay_date($w['pf']) . ' – ' . rpay_date($w['pt']),
            'go' => $rpayBase . '/due_detail.php?' . http_build_query(['due' => (int)$d['id'], 'month' => $month])];
    }
    return ['room' => $room, 'bed' => ['id' => 0, 'bed_no' => '', 'rent' => null, 'status' => 'occupied', 'start_date' => null, 'end_date' => null],
        'occ' => true, 'type' => '', 'name' => $rowName, 'whole' => $count, 'rowname' => $room['name'] . ($groupKey !== '' ? ' · ' . ($groupName !== '' ? $groupName : 'Group') : ''),
        'rowsub' => $rowSub, 'group_key' => $groupKey, 'group_name' => $groupName, 'members' => $members, 'allbeds' => $allBeds,
        'from' => null, 'to' => null, 'bars' => $wbars, 'dues' => $inPays, 'state' => $state];
};
foreach ($rooms as $room) {
    $roomId = (int)$room['id'];
    $beds = rpay_room_beds($conn, $roomId);
    $occupied = array_values(array_filter($beds, function ($b) { return $b['status'] === 'occupied'; }));
    $occIds = array_map('intval', array_column($occupied, 'id'));
    $bedName = function ($b) use ($empNames) {
        return trim(((string)($b['occupant_type'] ?? '') === 'staff') ? (string)($empNames[(int)$b['employee_id']] ?? '') : (string)$b['occupant']);
    };
    // The beds set to pay together (only those still occupied; two at least).
    $groupsNow = [];
    foreach (($groupsByRoom[$roomId] ?? []) as $gk => $g) {
        $g['beds'] = array_values(array_intersect($g['beds'], $occIds));
        if (count($g['beds']) >= 2) { $groupsNow[$gk] = $g; }
    }
    $memberOf = [];
    foreach ($groupsNow as $gk => $g) { foreach ($g['beds'] as $bid) { $memberOf[$bid] = $gk; } }
    // Who each payment of the room belongs to: one bed, a group, or nobody (it names no bed).
    $assignedTo = ['bed' => [], 'group' => [], 'none' => []];
    foreach ($payments[$roomId] ?? [] as $d) {
        $a = rc_assign($occupied, $groupsNow, $d);
        if ($a && isset($a['bed'])) { $assignedTo['bed'][$a['bed']][] = $d; }
        elseif ($a && isset($a['group'])) { $assignedTo['group'][$a['group']][] = $d; }
        else { $assignedTo['none'][] = $d; }
    }
    $pairsOf = function (array $pays) use ($payPeriod, $lastS, $firstS) {
        $out = [];
        foreach ($pays as $d) { [$pf, $pt] = $payPeriod($d); if ($pf <= $lastS && $pt >= $firstS) { $out[] = ['d' => $d, 'pf' => $pf, 'pt' => $pt]; } }
        return $out;
    };
    $beddedPays = 0;
    foreach ($assignedTo['bed'] as $list) { foreach ($list as $d) { if ($inRange((string)$d['due_date'])) { $beddedPays++; } } }

    $members = function (array $ids) use ($beds, $bedName) {
        $out = [];
        foreach ($beds as $b) { if (in_array((int)$b['id'], $ids, true)) { $out[] = ['id' => (int)$b['id'], 'no' => (string)$b['bed_no'], 'name' => $bedName($b)]; } }
        return $out;
    };
    // Every bed of the room (vacant ones too) for the "pay together" list.
    $allBeds = array_map(function ($b) use ($bedName) {
        return ['id' => (int)$b['id'], 'no' => (string)$b['bed_no'], 'name' => $bedName($b), 'vac' => $b['status'] !== 'occupied'];
    }, $beds);
    if ($groupsNow) {
        // Each group is one row; the beds outside any group stay one row each (below).
        foreach ($groupsNow as $gk => $g) {
            $mem = $members($g['beds']);
            $names = array_values(array_filter(array_map(function ($m) { return $m['name']; }, $mem)));
            $sub = count($mem) . ' beds · pay together' . ($names ? ' · ' . implode(', ', array_slice($names, 0, 3)) . (count($names) > 3 ? '…' : '') : '');
            $lines[] = $poolLine($room, $pairsOf($assignedTo['group'][$gk] ?? []), $room['name'] . ' · ' . ($g['name'] !== '' ? $g['name'] : 'group'), $sub, count($mem), $gk, $g['name'], $mem, $allBeds);
        }
    } else {
        $whole = $pairsOf($assignedTo['none']);
        if (count($occupied) > 1 && $whole && !$beddedPays) {
            $mem = $members($occIds);
            $lines[] = $poolLine($room, $whole, $room['name'] . ' · whole room', 'Whole room · ' . count($occupied) . ' beds · one payment', count($occupied), '', '', $mem, $allBeds);
            continue;
        }
    }
    foreach ($beds as $b) {
        if (isset($memberOf[(int)$b['id']])) { continue; }
        $occ = $b['status'] === 'occupied';
        $type = (string)($b['occupant_type'] ?? '');
        $name = $occ ? $bedName($b) : '';
        $line = ['room' => $room, 'bed' => $b, 'occ' => $occ, 'type' => $type, 'name' => $name, 'from' => null, 'to' => null, 'dues' => []];
        if ($occ) {
            $s = $datesOn && !empty($b['start_date']) ? $b['start_date'] : $firstS;
            $e = $datesOn && !empty($b['end_date']) ? $b['end_date'] : $lastS;
            if ($s <= $lastS && $e >= $firstS) {
                $line['from'] = $col(max($s, $firstS));
                $line['to'] = $col(min($e, $lastS));
                $line['open_start'] = $s < $firstS;
                $line['open_end'] = $e > $lastS;
            }
            foreach ($assignedTo['bed'][(int)$b['id']] ?? [] as $d) {
                if ($inRange((string)$d['due_date'])) { $line['dues'][] = $d; }
            }
        }
        // No payment due in these days: an earlier payment of this bed may still cover them (paid last month = green now).
        if ($occ && !$line['dues']) {
            $best = null; $bestPf = '';
            foreach ($assignedTo['bed'][(int)$b['id']] ?? [] as $d) {
                if ($inRange((string)$d['due_date'])) { continue; }
                [$pf, $pt] = $payPeriod($d);
                if ($pf <= $lastS && $pt >= $firstS && $pf >= $bestPf) { $best = $d; $bestPf = $pf; }
            }
            if ($best) { $line['prior'] = $best; }
        }
        // The bar's colour: from its payments this month.
        $state = 'none';
        foreach ($line['dues'] as $d) {
            $amount = (float)($d['amount'] ?? 0);
            $got = (float)($d['received'] ?? 0);
            $totals['due'] += $amount;
            $totals['paid'] += min($got, $amount);
            $st = $payState($d);
            if ($st === 'late') { $totals['overdue']++; }
            if ($rankOf[$st] > $rankOf[$state]) { $state = $st; }
        }
        if ($state === 'none' && !empty($line['prior'])) { $state = $payState($line['prior']); }
        $line['state'] = $state;
        $line['members'] = $members($occIds);   // the beds of the room, for "pay together"
        $line['allbeds'] = $allBeds;
        $lines[] = $line;
    }
}

// Every other recurring income (DEWA, Car Wash, Security Deposit, ...): one line for each entry, grouped by its income group.
$gen = [];
$byMonth = []; // this month and the one before (its last payments run into this month)
try {
    foreach (array_merge([$prev], $rangeMonths) as $m) {
        $byMonth[$m] = $monthDues($m, $building);
    }
} catch (BinvError $e) {
    $payErr = $payErr !== '' ? $payErr : $e->getMessage();
}
$entryDues = [];  // line key => every payment of it in the months read
foreach ($byMonth as $m => $list) {
    foreach ($list as $d) {
        if (isset($roomHeads[(int)($d['head']['id'] ?? 0)])) {
            continue;
        }
        $key = $lineKey($d);
        $entryDues[$key][] = $d;
    }
}
$savedP = rpay_saved_periods($conn, array_map(function ($d) { return (int)$d['id']; }, array_merge(...array_values($byMonth ?: [[]]))));
foreach ($entryDues as $key => $list) {
    $inMonth = array_values(array_filter($list, function ($d) use ($inRange) { return $inRange((string)$d['due_date']); }));
    if (!$inMonth) {
        continue; // nothing due this month
    }
    $d0 = $inMonth[0];
    $gid = (int)($headGroup[(int)($d0['head']['id'] ?? 0)]['id'] ?? 0);
    $gname = $gid && isset($groupsAll[$gid]) ? $groupsAll[$gid]['name'] : 'Other';
    $bars = [];
    $state = 'none';
    $rank = ['none' => 0, 'paid' => 1, 'soon' => 2, 'part' => 3, 'late' => 4];
    foreach ($inMonth as $d) {
        $amount = (float)($d['amount'] ?? 0);
        $got = (float)($d['received'] ?? 0);
        $totals['due'] += $amount;
        $totals['paid'] += min($got, $amount);
        if (($d['status'] ?? '') === 'paid') { $st = 'paid'; }
        elseif ($got > 0) { $st = 'part'; }
        elseif ((string)$d['due_date'] <= $today) { $st = 'late'; $totals['overdue']++; }
        else { $st = 'soon'; }
        $per = rpay_line_period($d, null, $savedP);
        $from = max((string)($per['from'] ?: $d['due_date']), $firstS);
        $to = min((string)($per['to'] ?: $lastS), $lastS);
        if ($to < $from) { $to = $from; }
        $tip = array_filter([(string)($d['title'] ?? '') ?: (string)($d['head']['name'] ?? ''), trim((string)($d['head']['name'] ?? '') . ' · ' . (string)($d['building']['name'] ?? '') . (!empty($d['unit']) ? ' · ' . $d['unit'] : ''), ' ·'),
            $dueText($d), $per['text'] !== '' ? 'Period ' . $per['text'] : '']);
        $bars[] = ['go' => $rpayBase . '/due_detail.php?' . http_build_query(['due' => (int)$d['id'], 'month' => $month]), 'pay' => ($d['status'] ?? '') === 'paid' ? '' : $rpayBase . '/pay.php?due=' . (int)$d['id'], 'tip' => implode("\n", $tip), 'from' => $col($from), 'to' => $col($to), 'st' => $st, 'due_date' => (string)$d['due_date'], 'amount' => $amount, 'due' => $col((string)$d['due_date']),
                   'open_start' => (string)($per['from'] ?: $d['due_date']) < $firstS, 'open_end' => (string)($per['to'] ?: '') > $lastS];
        if ($rank[$st] > $rank[$state]) { $state = $st; }
    }
    // The end of an earlier payment's period that runs into this month (paid on the 5th for the month before: its bar goes on to the 4th).
    foreach ($list as $d) {
        if ((string)$d['due_date'] >= $firstS) { continue; }
        $per = rpay_line_period($d, null, $savedP);
        if ((string)$per['to'] === '' || (string)$per['to'] < $firstS) { continue; }
        $got = (float)($d['received'] ?? 0);
        if (($d['status'] ?? '') === 'paid') { $st = 'paid'; }
        elseif ($got > 0) { $st = 'part'; }
        elseif ((string)$d['due_date'] <= $today) { $st = 'late'; }
        else { $st = 'soon'; }
        $tip = array_filter([(string)($d['title'] ?? '') ?: (string)($d['head']['name'] ?? ''), $dueText($d), 'Period ' . $per['text']]);
        array_unshift($bars, ['go' => $rpayBase . '/due_detail.php?' . http_build_query(['due' => (int)$d['id'], 'month' => $month]), 'pay' => '', 'tip' => implode("\n", $tip), 'from' => 1, 'to' => $col(min((string)$per['to'], $lastS)), 'st' => $st,
            'amount' => (float)($d['amount'] ?? 0), 'due' => 0, 'carry' => true, 'open_start' => true, 'open_end' => false]);
        if ($rank[$st] > $rank[$state]) { $state = $st; }
    }
    $gen[$gname][] = ['key' => $key, 'title' => (string)($d0['title'] ?? ''), 'head' => (string)($d0['head']['name'] ?? ''), 'unit' => (string)($d0['unit'] ?? ''),
        'building' => (string)($d0['building']['name'] ?? ''), 'building_id' => (int)($d0['building']['id'] ?? 0), 'head_id' => (int)($d0['head']['id'] ?? 0),
        'bars' => $bars, 'state' => $state, 'inMonth' => $inMonth];
}
ksort($gen);

// By default everything of the month (paid, due, overdue); ?show=expecting keeps only what is still waiting for a payment.
$onlyExpecting = ($_GET['show'] ?? '') === 'expecting';
if ($onlyExpecting) {
    $expects = function (array $dues) {
        foreach ($dues as $d) {
            if (($d['status'] ?? '') !== 'paid') {
                return true;
            }
        }
        return false;
    };
    $lines = array_filter($lines, function ($L) use ($expects) { return $expects($L['dues']); });
    foreach ($gen as $gname => $items) {
        $gen[$gname] = array_values(array_filter($items, function ($it) use ($expects) { return $expects($it['inMonth']); }));
        if (!$gen[$gname]) {
            unset($gen[$gname]);
        }
    }
}

// What the side panel shows at once for each line; its payments come when it is opened (calendar.php?ajax=panel).
$panel = [];
foreach ($lines as $i => $L) {
    $b = $L['bed'];
    $panel[$i] = [
        'bed' => !empty($L['whole']) ? ($L['group_key'] !== '' ? 'Group of ' . $L['whole'] . ' beds' : 'Whole room') : 'Bed ' . $b['bed_no'], 'room' => (string)$L['room']['name'], 'occ' => $L['occ'],
        'room_id' => (int)$L['room']['id'], 'bed_id' => (int)$b['id'], 'group' => (string)($L['group_key'] ?? ''), 'group_name' => (string)($L['group_name'] ?? ''), 'whole' => !empty($L['whole']),
        'beds' => $L['allbeds'] ?? [],
        'in_group' => array_map(function ($m) { return $m['id']; }, ($L['group_key'] ?? '') !== '' ? $L['members'] : []),
        'name' => $L['name'] !== '' ? $L['name'] : ($L['occ'] ? 'Occupied' : 'Vacant'),
        'type' => $L['type'] === 'staff' ? 'Staff' : ($L['type'] === 'outsider' ? 'Outsider' : ''),
        'rent' => $b['rent'] !== null ? rpay_money($b['rent']) : '', 'due' => !empty($b['due_date']) ? rpay_date($b['due_date']) : '',
        'start' => $datesOn && !empty($b['start_date']) ? rpay_date($b['start_date']) : '', 'end' => $datesOn && !empty($b['end_date']) ? rpay_date($b['end_date']) : '',
        'note' => (string)($b['note'] ?? ''),
        'url' => $rpayBase . '/index.php?' . http_build_query(array_filter(['month' => $month, 'building' => $building,
            'unit' => (string)($L['dues'][0]['unit'] ?? $L['room']['name'])], function ($v) { return $v !== '' && $v !== 0; })),
        'lazy' => $L['occ'] ? http_build_query(['ajax' => 'panel', 'type' => 'bed', 'room' => (int)$L['room']['id'], 'bed' => (int)$b['id']] + (($L['group_key'] ?? '') !== '' ? ['group' => $L['group_key']] : [])) : '',
        'upcoming' => [], 'history' => [],
    ];
}
$gi = 0;
foreach ($gen as $gname => &$items) {
    foreach ($items as &$it) {
        $it['i'] = 'g' . $gi++;
        $panel[$it['i']] = [
            'bed' => $it['head'], 'room' => $gname, 'occ' => true, 'name' => $it['title'] !== '' ? $it['title'] : $it['head'],
            'type' => '', 'rent' => rpay_money($it['inMonth'][0]['amount'] ?? 0), 'due' => rpay_date($it['inMonth'][0]['due_date'] ?? ''),
            'start' => '', 'end' => '', 'note' => trim($it['building'] . ($it['unit'] !== '' ? ' · ' . $it['unit'] : ''), ' ·'),
            'url' => $rpayBase . '/index.php?' . http_build_query(array_filter(['month' => $month, 'building' => $it['building_id'], 'head' => $it['head_id'], 'unit' => $it['unit']], function ($v) { return $v !== '' && $v !== 0; })),
            'lazy' => http_build_query(['ajax' => 'panel', 'type' => 'line', 'key' => $it['key'], 'month' => $month]),
            'upcoming' => [], 'history' => [],
        ];
    }
    unset($it);
}
unset($items);

$stateWord = ['paid' => 'Paid', 'part' => 'Part paid', 'late' => 'Due', 'soon' => 'Pending', 'none' => ''];
$pageTitle = 'Calendar';
require __DIR__ . '/includes/rpay_layout_header.php';
$q = function (array $over) use ($month, $building, $rangeOn, $firstS, $lastS) {
    $base = $rangeOn ? ['from' => $firstS, 'to' => $lastS, 'building' => $building] : ['month' => $month, 'building' => $building];
    if (isset($over['month'])) { unset($base['from'], $base['to']); }
    return '?' . http_build_query(array_merge($base + (($_GET['show'] ?? '') === 'expecting' ? ['show' => 'expecting'] : []), $over));
};
?>
<style>
  .rc-wrap{ overflow:auto; margin-top:6px; border:1px solid #d5dbe3; border-radius:12px; background:#fff; max-height:calc(100vh - 230px); min-height:320px; }
  body.dark-mode .rc-wrap{ background:#0f172a; border-color:rgba(255,255,255,.1); }
  .rc-grid{ display:grid; grid-template-columns:200px repeat(<?= $days ?>, minmax(38px,1fr)); min-width:<?= 200 + $days * 40 ?>px; position:relative; }
  .rc-head{ position:sticky; top:0; z-index:3; background:#f4f1ea; text-align:center; font-size:.72rem; padding:4px 0; border-bottom:1px solid #d5dbe3; color:#6b7280; line-height:1.2; }
  body.dark-mode .rc-head{ background:#1e293b; }
  .rc-head b{ display:block; font-size:.9rem; color:#111827; }
  body.dark-mode .rc-head b{ color:#e5e7eb; }
  .rc-head.we{ background:#ece7db; } .rc-head.today b{ background:#b8860b; color:#fff; border-radius:50%; width:26px; height:26px; line-height:26px; margin:0 auto; }
  .rc-name{ position:sticky; left:0; z-index:2; background:#fff; padding:8px 10px; border-bottom:1px solid #e5e7eb; border-right:1px solid #d5dbe3; font-size:.85rem; }
  body.dark-mode .rc-name{ background:#0f172a; border-color:rgba(255,255,255,.1); }
  .rc-name.rc-corner{ top:0; z-index:4; background:#f4f1ea; font-weight:700; }
  .rc-name small{ display:block; color:#6b7280; }
  .rc-room{ grid-column:1 / -1; background:#faf8f3; font-weight:600; font-size:.8rem; padding:4px 10px; border-bottom:1px solid #e5e7eb; position:sticky; left:0; }
  body.dark-mode .rc-room{ background:#172033; }
  .rc-cell{ border-bottom:1px solid #eceff3; border-right:1px solid #f1f3f6; min-height:46px; }
  .rc-cell.we{ background:#faf8f3; } body.dark-mode .rc-cell.we{ background:#131c2e; }
  .rc-cell.today{ border-left:2px solid #b8860b; }
  .rc-bar{ align-self:center; margin:5px 0; height:34px; border-radius:17px; color:#fff; font-size:.8rem; padding:0 12px; display:flex; align-items:center; justify-content:space-between; gap:6px; overflow:hidden; white-space:nowrap; text-decoration:none; z-index:1; }
  .rc-click{ cursor:pointer; } .rc-name.rc-click:hover{ background:#f4f1ea; } .rc-sel{ background:#fff7dc !important; }
  .rc-side{ position:fixed; top:0; right:0; bottom:0; width:420px; max-width:100vw; background:#fff; z-index:1080; box-shadow:-8px 0 30px rgba(0,0,0,.18); overflow:auto; transform:translateX(105%); transition:transform .2s; }
  .rc-side.on{ transform:none; } body.dark-mode .rc-side{ background:#0f172a; color:#e5e7eb; }
  .rc-side h6{ font-size:.75rem; text-transform:uppercase; letter-spacing:.04em; color:#6b7280; margin:18px 0 6px; }
  .rc-pay{ display:block; border:1px solid #e5e7eb; border-radius:10px; padding:8px 10px; margin-bottom:6px; text-decoration:none; color:inherit; font-size:.85rem; }
  .rc-pay:hover{ background:#faf8f3; } .rc-pay b{ float:right; font-variant-numeric:tabular-nums; } .rc-pay small{ color:#6b7280; display:block; }
  .rc-tag{ font-size:.7rem; border-radius:20px; padding:1px 8px; color:#fff; } .rc-tag.Paid{ background:#0f9d6b; } .rc-tag.Overdue{ background:#c0264a; } .rc-tag.Due{ background:#c0264a; } .rc-tag.Part{ background:#d99a0b; } .rc-tag.Not{ background:#475569; }
  #rcTip{ position:fixed; z-index:1090; display:none; max-width:340px; background:#111827; color:#fff; border-radius:10px; padding:8px 12px; font-size:.8rem; line-height:1.45; white-space:pre-line; pointer-events:none; box-shadow:0 8px 24px rgba(0,0,0,.3); }
  #rcTip::first-line{ font-weight:700; }
  .rc-bar:hover{ color:#fff; filter:brightness(1.08); }
  .rc-bar.open-s{ border-top-left-radius:4px; border-bottom-left-radius:4px; } .rc-bar.open-e{ border-top-right-radius:4px; border-bottom-right-radius:4px; }
  .rc-bar span{ overflow:hidden; text-overflow:ellipsis; } .rc-bar em{ font-style:normal; opacity:.85; font-size:.72rem; }
  .rc-paid{ background:#0f9d6b; } .rc-part{ background:#d99a0b; } .rc-late{ background:#c0264a; }
  .rc-soon{ background:#475569; } .rc-none{ background:#8b95a5; }
  .rc-due[data-pay]:not([data-pay='']){ cursor:pointer; background:#0f9d6b; color:#fff; border-color:#0f9d6b; }
  .rc-due{ align-self:end; justify-self:center; z-index:2; font-size:.65rem; font-weight:700; padding:0 4px; margin-bottom:1px; border-radius:4px; background:#fff; color:#111; border:1px solid rgba(0,0,0,.25); }
  .rc-key{ display:inline-flex; align-items:center; gap:5px; font-size:.8rem; margin-right:14px; }
  .rc-key i{ width:14px; height:14px; border-radius:7px; display:inline-block; }
  .rc-stats{ display:flex; flex-wrap:wrap; gap:10px; }
  .rc-stats div{ border:1px solid #d5dbe3; border-radius:10px; padding:3px 12px; background:#fff; }
  body.dark-mode .rc-stats div{ background:#0f172a; border-color:rgba(255,255,255,.1); }
  .rc-stats span{ display:block; font-size:.72rem; color:#6b7280; } .rc-stats b{ font-size:1.05rem; font-variant-numeric:tabular-nums; }
</style>

<div class="d-flex flex-wrap align-items-center gap-3 mb-2">
  <div class="page-header-label mb-0">Calendar</div>
  <div class="rc-stats ms-auto">
    <div><span><?= $rangeOn ? 'Due in this period' : 'Due this month' ?></span><b><?= h(rpay_money($totals['due'])) ?></b></div>
    <div><span>Paid</span><b class="text-success"><?= h(rpay_money($totals['paid'])) ?></b></div>
    <div><span>Still to pay</span><b><?= h(rpay_money($totals['due'] - $totals['paid'])) ?></b></div>
    <div><span>Overdue</span><b class="<?= $totals['overdue'] ? 'text-danger' : '' ?>"><?= (int)$totals['overdue'] ?></b></div>
  </div>
</div>

<div class="d-flex flex-wrap align-items-center gap-2 mb-2 position-relative">
  <form method="get" class="d-flex flex-nowrap gap-2 align-items-center m-0">
    <a class="btn btn-sm btn-light border" href="<?= h($rangeOn ? $q($prevRange) : $q(['month' => $prev])) ?>" title="<?= $rangeOn ? 'Earlier' : 'Previous month' ?>"><i class="bi bi-chevron-left"></i></a>
    <input type="date" name="from" value="<?= h($firstS) ?>" class="form-control form-control-sm" style="width:140px" title="From" onchange="this.form.submit()">
    <span class="small text-muted">to</span>
    <input type="date" name="to" value="<?= h($lastS) ?>" class="form-control form-control-sm" style="width:140px" title="To (up to about 3 months)" onchange="this.form.submit()">
    <a class="btn btn-sm btn-light border" href="<?= h($rangeOn ? $q($nextRange) : $q(['month' => $next])) ?>" title="<?= $rangeOn ? 'Later' : 'Next month' ?>"><i class="bi bi-chevron-right"></i></a>
    <a class="btn btn-sm btn-light border" href="<?= h($q(['month' => date('Y-m')])) ?>">Today</a>
    <?php if ($onlyExpecting): ?><input type="hidden" name="show" value="expecting"><?php endif; ?>
    <select name="building" class="form-select form-select-sm" style="width:auto;min-width:150px" onchange="this.form.submit()">
      <option value="0">All buildings</option>
      <?php foreach ($buildings as $b): ?><option value="<?= (int)$b['id'] ?>"<?= (int)$b['id'] === $building ? ' selected' : '' ?>><?= h($b['name']) ?></option><?php endforeach; ?>
    </select>
  </form>
  <a class="btn btn-sm <?= $onlyExpecting ? 'btn-primary' : 'btn-light border' ?>" href="<?= h($q(['show' => $onlyExpecting ? '' : 'expecting'])) ?>" title="<?= $onlyExpecting ? 'Showing only what is waiting for payment. Click to show everything.' : 'Showing everything. Click to show only what is waiting for payment.' ?>"><i class="bi bi-hourglass-split"></i> <?= $onlyExpecting ? 'Only expecting payment' : 'Only show expecting payment' ?></a>
  <a class="btn btn-sm btn-light border" href="<?= h($q(['fresh' => 1])) ?>" title="Read everything from Reem again"><i class="bi bi-arrow-clockwise"></i></a>
  <button type="button" class="btn btn-sm btn-light border" id="rcPickBtn"><i class="bi bi-sliders"></i> Show &amp; order</button>
  <div class="ms-auto d-none d-xl-block">
    <span class="rc-key"><i class="rc-paid"></i>Paid</span><span class="rc-key"><i class="rc-part"></i>Part paid</span><span class="rc-key"><i class="rc-soon"></i>Not due yet</span><span class="rc-key"><i class="rc-late"></i>Due / overdue</span><span class="rc-key"><i class="rc-none"></i>No payment</span>
  </div>
  <div class="card card-round p-2" id="rcPick" style="display:none;position:absolute;z-index:1070;width:330px;max-width:92vw;top:100%;right:0;max-height:70vh;overflow:auto;box-shadow:0 10px 30px rgba(0,0,0,.2)">
    <div class="small text-muted mb-1">Tick what to show; open a group with the arrow to pick each bed or line. Use the arrows to set the order. Saved on this computer.</div>
    <div id="rcPickList"></div>
    <button type="button" class="btn btn-sm btn-light border mt-2" id="rcPickReset">Reset</button>
  </div>
</div>

<?php if ($payErr !== ''): ?><div class="alert alert-warning py-2">The payments could not be read, so the bars show no colour: <?= h($payErr) ?></div><?php endif; ?>
<div class="rc-wrap">
  <?php if (!$lines && !$gen): ?>
    <div class="text-muted text-center py-5"><?= $onlyExpecting ? "Nothing is waiting for payment this month." : "Nothing is due this month." ?></div>
  <?php else: ?>
  <div class="rc-grid">
    <div class="rc-name rc-corner"><?= h($first->format('M Y') . ($first->format('Y-m') !== $last->format('Y-m') ? ' – ' . $last->format('M Y') : '')) ?></div>
    <?php for ($d = 1; $d <= $days; $d++):
      $dt = (clone $first)->modify('+' . ($d - 1) . ' days'); ?>
      <div class="rc-head<?= in_array($dt->format('N'), ['6', '7'], true) ? ' we' : '' ?><?= $dt->format('Y-m-d') === $today ? ' today' : '' ?>"><?= h($dt->format('D')) ?><b><?= $dt->format('j') ?></b><?= $dt->format('j') === '1' || $d === 1 ? '<small style="display:block;font-size:.6rem">' . h($dt->format('M')) . '</small>' : '' ?></div>
    <?php endfor; ?>

    <?php
    // Blocks: one for each income group. Rooms' beds go under their group, then the other groups. Rows are numbered
    // inside their block (data-r); the page script puts the blocks in the chosen order and hides the unticked ones.
    $blockList = [];
    $cell = function ($i, $key, $r) use ($days, $first, $today) {
        for ($d = 1; $d <= $days; $d++) {
            $ymd = (clone $first)->modify('+' . ($d - 1) . ' days')->format('Y-m-d');
            $dow = (int)date('N', strtotime($ymd));
            echo '<div class="rc-el rc-cell rc-click' . ($dow >= 6 ? ' we' : '') . ($ymd === $today ? ' today' : '') . '" data-g="' . h($key) . '" data-r="' . $r . '" data-i="' . h((string)$i) . '" style="grid-column:' . ($d + 1) . '"></div>';
        }
    };
    $bedTip = function ($L) use ($dueText, $datesOn) {
        $b = $L['bed'];
        $t = [($L['name'] !== '' ? $L['name'] : 'Occupied') . ($L['type'] === 'staff' ? ' (staff)' : ''), !empty($L['whole']) ? ($L['group_key'] !== '' ? $L['room']['name'] . ' · ' . $L['whole'] . ' beds paying together' : $L['room']['name'] . ' · one payment for the whole room (' . $L['whole'] . ' beds)') : $L['room']['name'] . ' · Bed ' . $b['bed_no']];
        if ($b['rent'] !== null) { $t[] = 'Rent ' . rpay_money($b['rent']) . ' a month'; }
        if ($datesOn && (!empty($b['start_date']) || !empty($b['end_date']))) { $t[] = 'Stay ' . (!empty($b['start_date']) ? rpay_date($b['start_date']) : '…') . ' – ' . (!empty($b['end_date']) ? rpay_date($b['end_date']) : '…'); }
        foreach ($L['dues'] as $d) { $t[] = $dueText($d); }
        if (!$L['dues'] && !empty($L['prior'])) { $t[] = 'Earlier payment still covering these days:'; $t[] = $dueText($L['prior']); }
        elseif (!$L['dues']) { $t[] = 'No payment this month'; }
        return implode("\n", $t);
    };
    $bedGo = function ($L) use ($rpayBase, $month) {
        $pick = !empty($L['prior']) && !$L['dues'] ? $L['prior'] : null;
        foreach ($L['dues'] as $d) { if (!$pick || (($d['status'] ?? '') !== 'paid' && ($pick['status'] ?? '') === 'paid')) { $pick = $d; } }
        return $pick ? $rpayBase . '/due_detail.php?' . http_build_query(['due' => (int)$pick['id'], 'month' => $month]) : '';
    };
    $bedBlocks = [];
    foreach ($lines as $i => $L) {
        $gid = (int)($L['room']['group_id'] ?? 0);
        $bedBlocks[$gid][] = $i;
    }
    foreach ($bedBlocks as $gid => $idx):
      $key = 'r' . $gid;
      $gName = isset($groupsAll[$gid]) ? $groupsAll[$gid]['name'] : 'Rooms';
      $blockList[] = ['key' => $key, 'name' => $gName];
      $r = 1; ?>
      <div class="rc-el rc-room" data-g="<?= h($key) ?>" data-r="1"><?= h($gName) ?> · <?= count($idx) ?> beds</div>
      <?php foreach ($idx as $i): $L = $lines[$i]; $r++;
        $rent = $L['bed']['rent'] !== null ? rpay_money($L['bed']['rent']) : ''; ?>
        <div class="rc-el rc-name rc-click" data-g="<?= h($key) ?>" data-r="<?= $r ?>" data-i="<?= $i ?>" style="grid-column:1"><?= h($L['rowname'] ?? ($L['room']['name'] . ' · Bed ' . $L['bed']['bed_no'])) ?><small><?= isset($L['rowsub']) ? h($L['rowsub']) : ($L['occ'] ? h($L['name'] !== '' ? $L['name'] : 'Occupied') : 'Vacant') ?></small></div>
        <?php $cell($i, $key, $r); ?>
        <?php foreach ($L['bars'] ?? [] as $wb): ?>
          <a class="rc-el rc-bar rc-click rc-<?= h($wb['st']) ?><?= $wb['open_start'] ? ' open-s' : '' ?><?= $wb['open_end'] ? ' open-e' : '' ?>" data-g="<?= h($key) ?>" data-r="<?= $r ?>" data-i="<?= $i ?>" data-go="<?= h($wb['go']) ?>" data-tip="<?= h($wb['tip']) ?>"
             style="grid-column:<?= $wb['from'] + 1 ?> / <?= $wb['to'] + 2 ?>"><span><?= h($L['room']['name']) ?> · whole room</span><em><?= h($stateWord[$wb['st']] . ' · ' . rpay_money($wb['amount'])) ?></em></a>
        <?php endforeach; ?>
        <?php if ($L['from'] !== null): ?>
          <a class="rc-el rc-bar rc-click rc-<?= h($L['state']) ?><?= !empty($L['open_start']) ? ' open-s' : '' ?><?= !empty($L['open_end']) ? ' open-e' : '' ?>" data-g="<?= h($key) ?>" data-r="<?= $r ?>" data-i="<?= $i ?>" data-go="<?= h($bedGo($L)) ?>" data-tip="<?= h($bedTip($L)) ?>"
             style="grid-column:<?= $L['from'] + 1 ?> / <?= $L['to'] + 2 ?>"><span><?= h($L['name'] !== '' ? $L['name'] : 'Occupied') ?></span><em><?= h(trim($stateWord[$L['state']] . ' · ' . $rent, ' ·')) ?></em></a>
        <?php endif; ?>
        <?php foreach ($L['dues'] as $d): ?>
          <div class="rc-el rc-due" data-g="<?= h($key) ?>" data-r="<?= $r ?>" data-tip="<?= h($dueText($d)) ?>" data-pay="<?= h(($d['status'] ?? '') === 'paid' ? '' : $rpayBase . '/pay.php?due=' . (int)$d['id']) ?>" style="grid-column:<?= $col((string)$d['due_date']) + 1 ?>"><?= h(number_format((float)($d['amount'] ?? 0), 0)) ?></div>
        <?php endforeach; ?>
      <?php endforeach; ?>
    <?php endforeach; ?>

    <?php foreach ($gen as $gname => $items):
      $key = 'g' . substr(md5($gname), 0, 8);
      $blockList[] = ['key' => $key, 'name' => $gname];
      $gTotal = 0; foreach ($items as $it) { foreach ($it['inMonth'] as $d) { $gTotal += (float)($d['amount'] ?? 0); } }
      $r = 1; ?>
      <div class="rc-el rc-room" data-g="<?= h($key) ?>" data-r="1"><?= h($gname) ?> · <?= count($items) ?> · <?= h(rpay_money($gTotal)) ?></div>
      <?php foreach ($items as $it): $r++; $label = $it['title'] !== '' ? $it['title'] : $it['head']; ?>
        <div class="rc-el rc-name rc-click" data-g="<?= h($key) ?>" data-r="<?= $r ?>" data-i="<?= h($it['i']) ?>" style="grid-column:1"><?= h($label) ?><small><?= h(trim(($building ? '' : $it['building'] . ' · ') . $it['head'] . ($it['unit'] !== '' ? ' · ' . $it['unit'] : ''), ' ·')) ?></small></div>
        <?php $cell($it['i'], $key, $r); ?>
        <?php foreach ($it['bars'] as $bar): ?>
          <a class="rc-el rc-bar rc-click rc-<?= h($bar['st']) ?><?= $bar['open_start'] ? ' open-s' : '' ?><?= $bar['open_end'] ? ' open-e' : '' ?>" data-g="<?= h($key) ?>" data-r="<?= $r ?>" data-i="<?= h($it['i']) ?>" data-go="<?= h($bar['go']) ?>" data-tip="<?= h($bar['tip']) ?>"
             style="grid-column:<?= $bar['from'] + 1 ?> / <?= $bar['to'] + 2 ?>"><span><?= h($label) ?></span><em><?= h($stateWord[$bar['st']] . ' · ' . rpay_money($bar['amount'])) ?></em></a>
 <?php if (empty($bar['carry'])): ?><div class="rc-el rc-due" data-g="<?= h($key) ?>" data-r="<?= $r ?>" data-tip="<?= h($bar['tip']) ?>" data-pay="<?= h($bar['pay']) ?>" style="grid-column:<?= $bar['due'] + 1 ?>"><?= h(number_format($bar['amount'], 0)) ?></div><?php endif; ?>
        <?php endforeach; ?>
      <?php endforeach; ?>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

<div id="rcTip"></div>
<div class="rc-side" id="rcSide" aria-hidden="true"></div>
<script>
(function () {
  var blocks = <?= json_encode($blockList, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
  var LS = 'rcCalendar';
  var st; try { st = JSON.parse(localStorage.getItem(LS) || '{}'); } catch (e) { st = {}; }
  st.order = st.order || []; st.hidden = st.hidden || []; st.rows = st.rows || [];
  var openG = {};
  function escA(t) { return String(t).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  // The rows (beds / lines) of one block, read from the page: [{r, key, label}]
  // Until you change the bed list yourself, only the occupied beds are shown (vacant ones are off).
  function hid(x) { return st.rowsSet ? st.rows.indexOf(x.key) > -1 : x.sub === 'Vacant'; }
  function touch() {
    if (st.rowsSet) return;
    st.rows = []; st.rowsSet = true;
    blocks.forEach(function (b) { rowsOf(b.key).forEach(function (x) { if (x.sub === 'Vacant') st.rows.push(x.key); }); });
  }
  function rowsOf(k) {
    var out = [];
    document.querySelectorAll('.rc-name[data-g="' + k + '"]').forEach(function (e) {
      var sm = e.querySelector('small'), lab = (e.firstChild ? e.firstChild.textContent : '').trim(), sub = sm ? sm.textContent.trim() : '';
      out.push({r: parseInt(e.getAttribute('data-r'), 10), key: k + '|' + lab + '|' + sub, label: lab, sub: sub});
    });
    return out;
  }
  function ordered() {
    var keys = blocks.map(function (b) { return b.key; });
    var out = st.order.filter(function (k) { return keys.indexOf(k) > -1; });
    keys.forEach(function (k) { if (out.indexOf(k) < 0) out.push(k); });
    return out;
  }
  function save() { try { localStorage.setItem(LS, JSON.stringify(st)); } catch (e) {} }
  function layout() {
    var row = 2; // row 1 is the days
    ordered().forEach(function (k) {
      var els = document.querySelectorAll('.rc-el[data-g="' + k + '"]'), blockHide = st.hidden.indexOf(k) > -1;
      var pos = {1: 0}, n = 0, hideR = {};
      rowsOf(k).forEach(function (x) { if (hid(x)) hideR[x.r] = true; else pos[x.r] = ++n; });
      if (n === 0 && rowsOf(k).length) blockHide = true; // every row of the block is unticked
      els.forEach(function (e) {
        var r = parseInt(e.getAttribute('data-r'), 10);
        e.style.display = (blockHide || hideR[r]) ? 'none' : '';
        e.style.gridRow = String(row + (pos[r] !== undefined ? pos[r] : r - 1));
      });
      if (!blockHide) row += 1 + n;
    });
  }
  function drawPick() {
    var name = {}; blocks.forEach(function (b) { name[b.key] = b.name; });
    var o = ordered();
    document.getElementById('rcPickList').innerHTML = o.map(function (k, n) {
      var rs = rowsOf(k), on = rs.filter(function (x) { return !hid(x); }).length, open = !!openG[k];
      var head = '<div class="d-flex align-items-center gap-2 py-1 border-bottom"><input type="checkbox" class="form-check-input mt-0" data-k="' + escA(k) + '"' + (st.hidden.indexOf(k) > -1 ? '' : ' checked') + '>' +
        '<span class="flex-grow-1 small">' + escA(name[k]) + (rs.length ? ' <span class="text-muted">(' + on + '/' + rs.length + ')</span>' : '') + '</span>' +
        (rs.length ? '<button type="button" class="btn btn-sm btn-light border py-0" data-x="' + escA(k) + '" title="Choose each one"><i class="bi bi-chevron-' + (open ? 'up' : 'down') + '"></i></button>' : '') +
        '<button type="button" class="btn btn-sm btn-light border py-0" data-up="' + n + '"' + (n === 0 ? ' disabled' : '') + '><i class="bi bi-arrow-up"></i></button>' +
        '<button type="button" class="btn btn-sm btn-light border py-0" data-down="' + n + '"' + (n === o.length - 1 ? ' disabled' : '') + '><i class="bi bi-arrow-down"></i></button></div>';
      if (!open) return head;
      var sub = '<div class="ps-4 py-1 border-bottom"><div class="small mb-1"><a href="#" data-all="' + escA(k) + '">All</a> · <a href="#" data-none="' + escA(k) + '">None</a></div>' + rs.map(function (x) {
        return '<label class="d-flex align-items-center gap-2 small py-0"><input type="checkbox" class="form-check-input mt-0" data-rk="' + escA(x.key) + '"' + (hid(x) ? '' : ' checked') + '><span>' + escA(x.label) + (x.sub ? ' <span class="text-muted">· ' + escA(x.sub) + '</span>' : '') + '</span></label>';
      }).join('') + '</div>';
      return head + sub;
    }).join('');
  }
  document.getElementById('rcPickBtn').onclick = function (e) { e.stopPropagation(); var p = document.getElementById('rcPick'); p.style.display = p.style.display === 'none' ? '' : 'none'; drawPick(); };
  document.getElementById('rcPick').onclick = function (e) {
    e.stopPropagation();
    var t = e.target.closest('button,input,a'); if (!t) return;
    var o = ordered(), n, k, at;
    if (t.tagName === 'A') e.preventDefault();
    if (t.hasAttribute('data-k')) { k = t.getAttribute('data-k'); at = st.hidden.indexOf(k); if (t.checked) { if (at > -1) st.hidden.splice(at, 1); } else if (at < 0) st.hidden.push(k); }
    else if (t.hasAttribute('data-rk')) { touch(); k = t.getAttribute('data-rk'); at = st.rows.indexOf(k); if (t.checked) { if (at > -1) st.rows.splice(at, 1); } else if (at < 0) st.rows.push(k); }
    else if (t.hasAttribute('data-x')) { k = t.getAttribute('data-x'); openG[k] = !openG[k]; }
    else if (t.hasAttribute('data-all') || t.hasAttribute('data-none')) {
      touch(); k = t.getAttribute('data-all') || t.getAttribute('data-none');
      var keys = rowsOf(k).map(function (x) { return x.key; });
      st.rows = st.rows.filter(function (x) { return keys.indexOf(x) < 0; });
      if (t.hasAttribute('data-none')) st.rows = st.rows.concat(keys);
      st.hidden = st.hidden.filter(function (x) { return x !== k; });
    }
    else if (t.hasAttribute('data-up') || t.hasAttribute('data-down')) {
      n = parseInt(t.getAttribute('data-up') || t.getAttribute('data-down'), 10); var m = t.hasAttribute('data-up') ? n - 1 : n + 1;
      var x = o[n]; o[n] = o[m]; o[m] = x; st.order = o;
    } else if (t.id === 'rcPickReset') { st = {order: [], hidden: [], rows: []}; }
    save(); layout(); drawPick();
  };
  document.addEventListener('click', function () { document.getElementById('rcPick').style.display = 'none'; });
  layout();
  var tip = document.getElementById('rcTip');
  document.addEventListener('mouseover', function (e) {
    var t = e.target.closest('[data-tip]');
    if (!t) { tip.style.display = 'none'; return; }
    tip.textContent = t.getAttribute('data-tip'); tip.style.display = 'block';
  });
  document.addEventListener('mousemove', function (e) {
    if (tip.style.display !== 'block') return;
    var x = e.clientX + 16, y = e.clientY + 16;
    if (x + tip.offsetWidth > window.innerWidth - 8) x = e.clientX - tip.offsetWidth - 16;
    if (y + tip.offsetHeight > window.innerHeight - 8) y = e.clientY - tip.offsetHeight - 16;
    tip.style.left = Math.max(8, x) + 'px'; tip.style.top = Math.max(8, y) + 'px';
  });
  var data = <?= json_encode($panel, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
  var side = document.getElementById('rcSide');
  function esc(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : t; return d.innerHTML.replace(/"/g, '&quot;'); }
  function list(rows, empty) {
    if (!rows.length) return '<div class="text-muted small">' + empty + '</div>';
    return rows.map(function (r) {
      var late = r.status === 'Overdue' || r.status === 'Due today';
      return '<div class="rc-pay"><a href="' + esc(r.url) + '" class="text-decoration-none text-reset d-block"><b>' + esc(r.amount) + '</b>' + esc(r.date) +
        ' <span class="rc-tag ' + esc(r.status.split(' ')[0]) + '">' + esc(r.status) + '</span>' +
        (r.by ? '<small class="text-success"><i class="bi bi-check2-circle"></i> ' + esc(r.by) + '</small>' : '') + (r.account ? '<small><i class="bi bi-wallet2"></i> ' + esc(r.account) + '</small>' : '') + (r.files ? '<small><i class="bi bi-paperclip"></i> Attachments</small>' : '') +
        '<small>' + esc(r.title) + (r.received !== r.amount && r.status !== 'Not due yet' && r.status !== 'Overdue' && r.status !== 'Due today' ? ' · received ' + esc(r.received) : '') + '</small></a>' +
        (r.paid ? '' : '<div class="d-flex flex-wrap gap-1 mt-2">' +
          '<a class="btn btn-sm btn-success py-0" href="' + esc(r.pay) + '"><i class="bi bi-cash-coin"></i> Record payment</a>' +
          '<a class="btn btn-sm btn-light border py-0" href="' + esc(r.edit) + '" title="' + (late ? 'Move the due date so it is no longer overdue' : 'Change the due date or amount') + '"><i class="bi bi-calendar-event"></i> ' + (late ? 'Not overdue' : 'Change date') + '</a>' +
          '<a class="btn btn-sm btn-outline-danger py-0" href="' + esc(r.edit) + '#delete" title="Delete this payment line"><i class="bi bi-x-circle"></i> Cancel</a></div>') + '</div>';
    }).join('');
  }
  var CSRF = <?= json_encode(csrf_token()) ?>;
  // "Pay together": tick the beds of the room that pay one payment together, and save.
  function groupBox(p) {
    if (!p.room_id || !p.beds || p.beds.length < 2) return '';
    var nOcc = p.beds.filter(function (b) { return !b.vac; }).length;
    var inG = p.in_group || [];
    var rows = p.beds.map(function (b) {
      var on = inG.indexOf(b.id) > -1 || (!inG.length && !p.whole && b.id === p.bed_id);
      return '<label class="d-flex align-items-center gap-2 small py-0' + (b.vac ? ' text-muted' : '') + '"><input type="checkbox" class="form-check-input mt-0 rc-gb" value="' + b.id + '"' + (on ? ' checked' : '') + (b.vac ? ' disabled' : '') + '> Bed ' + esc(b.no) + (b.vac ? ' · vacant' : (b.name ? ' · ' + esc(b.name) : '')) + '</label>';
    }).join('');
    return '<div class="border rounded p-2 mt-3"><div class="fw-semibold small"><i class="bi bi-people"></i> Pay together</div>' +
      '<div class="small text-muted mb-1">Tick the beds that pay one payment together. The others stay one row each. ' + (nOcc < p.beds.length ? 'Vacant beds cannot be grouped: mark the bed as occupied (with its tenant) on the room page first.' : '') + '</div>' + rows +
      '<input type="text" class="form-control form-control-sm mt-2" id="rcGName" maxlength="80" placeholder="Group name (optional)" value="' + esc(p.group_name || '') + '">' +
      '<div class="d-flex gap-2 mt-2"><button type="button" class="btn btn-sm btn-primary" id="rcGSave">Save group</button>' +
      (p.group ? '<button type="button" class="btn btn-sm btn-outline-danger" id="rcGDel">Take apart</button>' : '') + '</div><div class="small mt-1" id="rcGMsg"></div></div>';
  }
  function wireGroup(p) {
    var save = document.getElementById('rcGSave'), del = document.getElementById('rcGDel'), msg = document.getElementById('rcGMsg');
    function send(action, fd) {
      fd.append('_csrf', CSRF); fd.append('room', p.room_id); fd.append('key', p.group || '');
      msg.textContent = 'Saving…';
      fetch('?ajax=' + action, {method: 'POST', body: fd, credentials: 'same-origin'}).then(function (r) { return r.json(); })
        .then(function (j) { if (j.ok) { location.reload(); } else { msg.textContent = j.error || 'Could not save.'; msg.style.color = '#c0264a'; } })
        .catch(function () { msg.textContent = 'Could not save.'; msg.style.color = '#c0264a'; });
    }
    if (save) save.onclick = function () {
      var fd = new FormData();
      document.querySelectorAll('.rc-gb:checked').forEach(function (c) { fd.append('beds[]', c.value); });
      fd.append('name', document.getElementById('rcGName').value);
      send('savegroup', fd);
    };
    if (del) del.onclick = function () { if (confirm('Take this group apart? Each bed goes back to its own row.')) { send('ungroup', new FormData()); } };
  }
  function open(i) {
    var p = data[i]; if (!p) return;
    if (p.lazy && !p.loaded) {
      p.loaded = 'loading';
      fetch('?' + p.lazy, {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (j) {
        if (j.error) { p.loaded = 'error'; p.err = j.error; } else { p.upcoming = j.upcoming; p.history = j.history; p.loaded = 'done'; }
        if (side.getAttribute('data-open') === String(i)) open(i);
      }).catch(function () { p.loaded = 'error'; p.err = 'The payments could not be loaded.'; if (side.getAttribute('data-open') === String(i)) open(i); });
    }
    side.setAttribute('data-open', i);
    var wait = p.lazy && p.loaded !== 'done' && p.loaded !== 'error';
    var facts = [['Rent a month', p.rent], ['Due day', p.due], ['Starts', p.start], ['Ends', p.end], ['Type', p.type], ['Note', p.note]]
      .filter(function (f) { return f[1]; }).map(function (f) { return '<div class="d-flex justify-content-between small py-1 border-bottom"><span class="text-muted">' + f[0] + '</span><span>' + esc(f[1]) + '</span></div>'; }).join('');
    side.innerHTML = '<div class="p-3">' +
      '<div class="d-flex justify-content-between align-items-start"><div><div class="fs-5 fw-bold">' + esc(p.name) + '</div><div class="text-muted small">' + esc(p.room) + ' · ' + esc(p.bed) + '</div></div>' +
      '<button type="button" class="btn-close" id="rcClose" aria-label="Close"></button></div>' +
      (p.upcoming.length ? '<a class="btn btn-success w-100 mt-3" href="' + esc(p.upcoming[0].pay) + '"><i class="bi bi-cash-coin"></i> Record payment · ' + esc(p.upcoming[0].amount) + ' due ' + esc(p.upcoming[0].date) + '</a>' : '') +
      '<div class="mt-3">' + (facts || '<div class="text-muted small">No details yet.</div>') + '</div>' +
      (wait ? '<div class="text-muted small mt-4"><span class="spinner-border spinner-border-sm"></span> Loading the payments…</div>' : p.loaded === 'error' ? '<div class="alert alert-warning mt-3 small">' + esc(p.err) + '</div>' : '<h6>Upcoming and unpaid</h6>' + list(p.upcoming, p.occ ? 'Nothing is waiting to be paid.' : 'Vacant.') + '<h6>Payment history</h6>' + list(p.history, 'No payment received yet.')) +
      groupBox(p) +
      '<a class="btn btn-sm btn-light border mt-3" href="' + esc(p.url) + '"><i class="bi bi-cash-coin"></i> See in Payments</a></div>';
    side.classList.add('on'); side.setAttribute('aria-hidden', 'false');
    document.querySelectorAll('.rc-sel').forEach(function (e) { e.classList.remove('rc-sel'); });
    document.querySelectorAll('.rc-name[data-i="' + i + '"]').forEach(function (e) { e.classList.add('rc-sel'); });
    document.getElementById('rcClose').onclick = close;
    wireGroup(p);
  }
  function close() { side.classList.remove('on'); side.setAttribute('aria-hidden', 'true'); document.querySelectorAll('.rc-sel').forEach(function (e) { e.classList.remove('rc-sel'); }); }
  document.addEventListener('click', function (e) {
    var bar = e.target.closest('.rc-bar[data-go]');
    if (bar && bar.getAttribute('data-go')) { window.location.href = bar.getAttribute('data-go'); return; }
    var dp = e.target.closest('.rc-due[data-pay]');
    if (dp && dp.getAttribute('data-pay')) { window.location.href = dp.getAttribute('data-pay'); return; }
    var t = e.target.closest('.rc-click');
    if (t) { e.preventDefault(); open(t.getAttribute('data-i')); }
    else if (!e.target.closest('#rcSide')) close();
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
})();
</script>

<?php require __DIR__ . '/../building_inventory/includes/binv_layout_footer.php'; ?>

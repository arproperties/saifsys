<?php
/**
 * Jarvis API v1 — Staff audit: who did what in saifsys over a period, what saifsys has
 * given each person to do, and what of that is still waiting past its date.
 *
 * Loaded only by ../index.php, after the key has been checked; opened directly it
 * answers nothing. $conn, $action and the jarvis_api_* helpers come from there.
 *
 * View only: every action reads, none writes. In Reem only the master can run it.
 *
 *   ?module=audit&action=staff&from=YYYY-MM-DD&to=YYYY-MM-DD
 *        one row per active login that either did something in the period or owns open
 *        work: who they are (name, emails, job title, roles), what they did (from
 *        audit_log, counted by module and by action, the days they worked, actions
 *        outside the office or late at night, reversals, deletions and overrides), and
 *        what they own that is still open (renewals, jobs, maintenance, tasks, legal
 *        cases, preventive maintenance). Plus the open work nobody owns.
 *        At most 92 days; no dates = the last 30.
 *
 * Attendance is left out on purpose: the audit is about the work, not the clock.
 * Left out too: salaries, tenant phones and emails, ID numbers.
 */

declare(strict_types=1);

if (!defined('JARVIS_API')) {
    http_response_code(404);
    exit;
}

date_default_timezone_set('Asia/Dubai');

const JARVIS_AUDIT_EXAMPLES = 8;   // open items listed per person and kind
const JARVIS_AUDIT_TOP = 15;       // action types listed per person

if ($action !== 'staff') {
    jarvis_api_error('not_found', 'Unknown action. Try action=staff.', 404);
}

function jarvis_audit_date(string $name, string $fallback): string
{
    $v = trim((string)($_GET[$name] ?? ''));
    if ($v === '') {
        return $fallback;
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
        jarvis_api_error('bad_request', "$name must be YYYY-MM-DD.", 400);
    }
    return $v;
}

/** Rows for a query, or [] when a table the query needs is not on this server yet. */
function jarvis_audit_rows(PDO $conn, string $sql, array $args = []): array
{
    try {
        $st = $conn->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

$today = date('Y-m-d');
$to = jarvis_audit_date('to', $today);
$from = jarvis_audit_date('from', date('Y-m-d', strtotime("$to -29 days")));
if ($from > $to) {
    jarvis_api_error('bad_request', 'from must be on or before to.', 400);
}
if ((strtotime($to) - strtotime($from)) / 86400 > 92) {
    jarvis_api_error('bad_request', 'At most 92 days at a time.', 400);
}
$start = "$from 00:00:00";
$end = date('Y-m-d', strtotime("$to +1 day")) . ' 00:00:00';

// ---------- what each login did ----------

// The company's own internet lines (office, camps, sites): the ones several people work
// from. Anything else is a phone on mobile data or someone working from home.
$officeIps = array_column(jarvis_audit_rows($conn, "
    SELECT ip_address FROM audit_log
    WHERE created_at >= ? AND created_at < ? AND source = 'user' AND ip_address IS NOT NULL AND ip_address <> ''
    GROUP BY ip_address HAVING COUNT(DISTINCT user_id) >= 3 AND COUNT(*) >= 50
", [$start, $end]), 'ip_address');
$officeIn = $officeIps ? implode(',', array_fill(0, count($officeIps), '?')) : "''";

$totals = jarvis_audit_rows($conn, "
    SELECT user_id,
           COUNT(*) AS total,
           COUNT(DISTINCT DATE(created_at)) AS days,
           SUM(action = 'login' OR action_label = 'Signed in') AS sign_ins,
           SUM(success = 0) AS failed,
           SUM(action LIKE '%revers%' OR action_label LIKE '%revers%') AS reversals,
           SUM(action LIKE '%delet%' OR action_label LIKE '%delet%' OR action LIKE '%void%' OR action_label LIKE '%void%') AS deletes,
           SUM(action LIKE '%override%' OR action_label LIKE '%override%') AS overrides,
           SUM(HOUR(created_at) < 6 OR HOUR(created_at) >= 22) AS late_night,
           SUM(ip_address IS NOT NULL AND ip_address <> '' AND ip_address NOT IN ($officeIn)) AS outside,
           COUNT(DISTINCT ip_address) AS ips,
           COUNT(DISTINCT user_agent) AS devices,
           MIN(created_at) AS first_at, MAX(created_at) AS last_at
    FROM audit_log
    WHERE created_at >= ? AND created_at < ? AND source = 'user' AND user_id IS NOT NULL
    GROUP BY user_id
", array_merge($officeIps, [$start, $end]));

$byModule = jarvis_audit_rows($conn, "
    SELECT user_id, COALESCE(NULLIF(module, ''), 'other') AS module, COUNT(*) AS n
    FROM audit_log
    WHERE created_at >= ? AND created_at < ? AND source = 'user' AND user_id IS NOT NULL
    GROUP BY user_id, module
", [$start, $end]);

$byAction = jarvis_audit_rows($conn, "
    SELECT user_id, COALESCE(NULLIF(module, ''), 'other') AS module,
           COALESCE(NULLIF(action_label, ''), action) AS label, COUNT(*) AS n
    FROM audit_log
    WHERE created_at >= ? AND created_at < ? AND source = 'user' AND user_id IS NOT NULL
    GROUP BY user_id, module, label
    ORDER BY n DESC
", [$start, $end]);

// Where outside work came from, so the master can tell a home line from a phone.
$outsideIps = jarvis_audit_rows($conn, "
    SELECT user_id, ip_address, COUNT(*) AS n, MIN(created_at) AS first_at, MAX(created_at) AS last_at
    FROM audit_log
    WHERE created_at >= ? AND created_at < ? AND source = 'user' AND user_id IS NOT NULL
      AND ip_address IS NOT NULL AND ip_address <> '' AND ip_address NOT IN ($officeIn)
    GROUP BY user_id, ip_address
    ORDER BY n DESC
", array_merge([$start, $end], $officeIps));

// The riskiest single actions, written out so the master can look them up.
$flagged = jarvis_audit_rows($conn, "
    SELECT user_id, created_at, module, COALESCE(NULLIF(action_label, ''), action) AS label, object_ref, LEFT(summary, 200) AS summary, ip_address
    FROM audit_log
    WHERE created_at >= ? AND created_at < ? AND source = 'user' AND user_id IS NOT NULL
      AND (action LIKE '%override%' OR action_label LIKE '%override%'
           OR action LIKE '%delet%' OR action_label LIKE '%delet%'
           OR action LIKE '%void%' OR action_label LIKE '%void%'
           OR action LIKE '%revers%' OR action_label LIKE '%revers%')
    ORDER BY created_at DESC
    LIMIT 400
", [$start, $end]);

// ---------- what each login owns that is still open ----------
// Some tables give work to a login (user.id), others to an employee (employees.id);
// employees.user_id joins the two.

$renewals = jarvis_audit_rows($conn, "
    SELECT rw.id, rw.assigned_to AS user_id, rw.status, rw.target_renewal_date, rw.updated_at,
           CONCAT(COALESCE(b.name, ''), ' ', COALESCE(u.unit_number, '')) AS place
    FROM re_lease_renewal_workflows rw
    LEFT JOIN re_units u ON u.id = rw.unit_id
    LEFT JOIN re_buildings b ON b.id = COALESCE(rw.building_id, u.building_id)
    WHERE rw.status NOT IN ('converted', 'rejected', 'cancelled', 'completed', 'closed')
    ORDER BY rw.target_renewal_date
");

$jobs = jarvis_audit_rows($conn, "
    SELECT j.id, j.assigned_to AS user_id, j.title, j.job_type, j.location, j.scheduled_date, j.status
    FROM ops_jobs j
    WHERE j.status IN ('open', 'in_progress') AND j.scheduled_date < ?
    ORDER BY j.scheduled_date
", [$today]);

$maintenance = jarvis_audit_rows($conn, "
    SELECT mr.id, e.user_id, mr.assigned_to AS employee_id, mr.status, mr.request_date, mr.category, mr.priority,
           CONCAT(COALESCE(b.name, bu.name, ''), ' ', COALESCE(u.unit_number, '')) AS place,
           LEFT(mr.description, 100) AS what
    FROM re_maintenance_requests mr
    LEFT JOIN employees e ON e.id = mr.assigned_to
    LEFT JOIN re_units u ON u.id = mr.unit_id
    LEFT JOIN re_buildings bu ON bu.id = u.building_id
    LEFT JOIN re_buildings b ON b.id = mr.building_id
    WHERE mr.status IN ('pending', 'in_progress')
    ORDER BY mr.request_date
");

$tasks = jarvis_audit_rows($conn, "
    SELECT t.id, e.user_id, t.task_title AS title, t.status, t.due_date, t.priority
    FROM re_tasks t
    JOIN (SELECT task_id, employee_id FROM re_task_assignees
          UNION SELECT id, assigned_to FROM re_tasks WHERE assigned_to IS NOT NULL) a ON a.task_id = t.id
    LEFT JOIN employees e ON e.id = a.employee_id
    WHERE t.status IN ('pending', 'in_progress') AND t.due_date IS NOT NULL AND t.due_date < ?
    ORDER BY t.due_date
", [$today]);

$legal = jarvis_audit_rows($conn, "
    SELECT c.id, c.assigned_to AS user_id, c.case_number, c.title, c.status, c.next_action_date, c.deadline_date, c.updated_at
    FROM re_legal_cases c
    WHERE c.deleted_at IS NULL AND c.status = 'open'
    ORDER BY COALESCE(c.deadline_date, c.next_action_date)
");

$preventive = jarvis_audit_rows($conn, "
    SELECT s.id, e.user_id, s.schedule_name AS title, s.next_due_date
    FROM re_preventive_maintenance_schedules s
    LEFT JOIN employees e ON e.id = s.assigned_to
    WHERE s.is_active = 1 AND s.next_due_date IS NOT NULL AND s.next_due_date < ?
", [$today]);

$pendingOvertime = jarvis_audit_rows($conn, "SELECT COUNT(*) AS n, MIN(ot_date) AS oldest FROM overtime_entries WHERE status = 'pending'");
$pendingLeave = jarvis_audit_rows($conn, "SELECT COUNT(*) AS n, MIN(date_from) AS oldest FROM leave_requests WHERE status = 'pending'");

// ---------- who the people are ----------

$ids = [];
foreach ([$totals, $renewals, $jobs, $maintenance, $tasks, $legal, $preventive] as $rows) {
    foreach ($rows as $r) {
        if (!empty($r['user_id'])) {
            $ids[(int)$r['user_id']] = true;
        }
    }
}
$ids = array_keys($ids);

$people = [];
if ($ids) {
    $in = implode(',', array_fill(0, count($ids), '?'));
    foreach (jarvis_audit_rows($conn, "
        SELECT u.id, COALESCE(NULLIF(TRIM(e.full_name), ''), NULLIF(TRIM(u.fullname), ''), u.username) AS name,
               u.username, u.email, e.email AS work_email, COALESCE(NULLIF(e.position_title, ''), u.job_title) AS job_title,
               u.department, u.is_active, u.last_login, e.date_joined,
               (SELECT GROUP_CONCAT(r.name ORDER BY r.name SEPARATOR ', ') FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = u.id) AS roles
        FROM user u
        LEFT JOIN employees e ON e.user_id = u.id AND e.status = 'active'
        WHERE u.id IN ($in) AND u.is_active = 1
    ", $ids) as $u) {
        $people[(int)$u['id']] = [
            'user_id' => (int)$u['id'],
            'name' => (string)$u['name'],
            'username' => (string)$u['username'],
            'emails' => array_values(array_unique(array_filter(array_map(
                fn($e) => strtolower(trim((string)$e)), [$u['email'], $u['work_email']]
            )))),
            'job_title' => $u['job_title'] !== null ? (string)$u['job_title'] : null,
            'department' => $u['department'] !== null ? (string)$u['department'] : null,
            'roles' => $u['roles'] ? explode(', ', (string)$u['roles']) : [],
            'last_login' => $u['last_login'],
            'joined' => $u['date_joined'],
            'activity' => null,
            'owned' => [],
        ];
    }
}

foreach ($totals as $t) {
    $id = (int)$t['user_id'];
    if (!isset($people[$id])) {
        continue;
    }
    $people[$id]['activity'] = [
        'total' => (int)$t['total'], 'days' => (int)$t['days'], 'sign_ins' => (int)$t['sign_ins'],
        'failed' => (int)$t['failed'], 'reversals' => (int)$t['reversals'], 'deletes' => (int)$t['deletes'],
        'overrides' => (int)$t['overrides'], 'late_night' => (int)$t['late_night'], 'outside_office' => (int)$t['outside'],
        'ips' => (int)$t['ips'], 'devices' => (int)$t['devices'], 'first_at' => $t['first_at'], 'last_at' => $t['last_at'],
        'by_module' => [], 'top' => [], 'outside_ips' => [], 'flagged' => [],
    ];
}
foreach ($byModule as $m) {
    $id = (int)$m['user_id'];
    if (isset($people[$id]['activity'])) {
        $people[$id]['activity']['by_module'][$m['module']] = (int)$m['n'];
    }
}
foreach ($byAction as $a) {
    $id = (int)$a['user_id'];
    if (isset($people[$id]['activity']) && count($people[$id]['activity']['top']) < JARVIS_AUDIT_TOP) {
        $people[$id]['activity']['top'][] = ['module' => $a['module'], 'label' => (string)$a['label'], 'n' => (int)$a['n']];
    }
}
foreach ($outsideIps as $o) {
    $id = (int)$o['user_id'];
    if (isset($people[$id]['activity']) && count($people[$id]['activity']['outside_ips']) < 3) {
        $people[$id]['activity']['outside_ips'][] = ['ip' => $o['ip_address'], 'n' => (int)$o['n'], 'first_at' => $o['first_at'], 'last_at' => $o['last_at']];
    }
}
foreach ($flagged as $f) {
    $id = (int)$f['user_id'];
    if (isset($people[$id]['activity']) && count($people[$id]['activity']['flagged']) < 10) {
        $people[$id]['activity']['flagged'][] = [
            'at' => $f['created_at'], 'module' => $f['module'], 'label' => $f['label'],
            'ref' => $f['object_ref'], 'summary' => $f['summary'], 'outside_office' => !in_array($f['ip_address'], $officeIps, true),
        ];
    }
}

/** Groups open rows by owner: [count, overdue count, the oldest few] per person; the rest go to nobody. */
$nobody = [];
$own = function (string $kind, array $rows, callable $isLate, callable $show) use (&$people, &$nobody, $today) {
    $seen = []; // one item counted once per person (a task can list the same person twice)
    foreach ($rows as $r) {
        $id = (int)($r['user_id'] ?? 0);
        $owner = $id && isset($people[$id]) ? $id : 0;
        if (isset($seen[$owner][(int)$r['id']])) {
            continue;
        }
        $seen[$owner][(int)$r['id']] = true;
        $late = $isLate($r);
        if ($id && isset($people[$id])) {
            $o = &$people[$id]['owned'][$kind];
            $o = $o ?? ['open' => 0, 'late' => 0, 'items' => []];
            $o['open']++;
            if ($late) {
                $o['late']++;
            }
            if (count($o['items']) < JARVIS_AUDIT_EXAMPLES && $late) {
                $o['items'][] = $show($r);
            }
            unset($o);
        } else {
            $n = &$nobody[$kind];
            $n = $n ?? ['open' => 0, 'late' => 0, 'items' => []];
            $n['open']++;
            if ($late) {
                $n['late']++;
            }
            if (count($n['items']) < JARVIS_AUDIT_EXAMPLES && $late) {
                $n['items'][] = $show($r);
            }
            unset($n);
        }
    }
};

$daysAgo = fn(?string $d) => $d ? (int)floor((strtotime($today) - strtotime(substr($d, 0, 10))) / 86400) : null;
$staleCut = date('Y-m-d H:i:s', strtotime('-14 days'));

$own('renewals', $renewals,
    fn($r) => ($r['target_renewal_date'] && $r['target_renewal_date'] < $today) || ($r['updated_at'] && $r['updated_at'] < $staleCut),
    fn($r) => ['id' => (int)$r['id'], 'what' => trim((string)$r['place']), 'status' => $r['status'],
        'due' => $r['target_renewal_date'], 'untouched_days' => $daysAgo($r['updated_at'])]);
$own('jobs', $jobs,
    fn($r) => true,
    fn($r) => ['id' => (int)$r['id'], 'what' => trim($r['title'] . ($r['location'] ? ' · ' . $r['location'] : '')), 'status' => $r['status'],
        'due' => $r['scheduled_date'], 'days_late' => $daysAgo($r['scheduled_date'])]);
$own('maintenance', $maintenance,
    fn($r) => $r['request_date'] && $daysAgo($r['request_date']) > 7,
    fn($r) => ['id' => (int)$r['id'], 'what' => trim($r['place'] . ' · ' . ($r['category'] ?: '') . ' · ' . ($r['what'] ?: '')), 'status' => $r['status'],
        'since' => $r['request_date'], 'days_open' => $daysAgo($r['request_date'])]);
$own('tasks', $tasks,
    fn($r) => true,
    fn($r) => ['id' => (int)$r['id'], 'what' => (string)$r['title'], 'status' => $r['status'], 'due' => $r['due_date'], 'days_late' => $daysAgo($r['due_date'])]);
$own('legal', $legal,
    fn($r) => ($r['deadline_date'] && $r['deadline_date'] < $today) || ($r['next_action_date'] && $r['next_action_date'] < $today),
    fn($r) => ['id' => (int)$r['id'], 'what' => trim($r['case_number'] . ' ' . $r['title']), 'status' => $r['status'],
        'deadline' => $r['deadline_date'], 'next_action' => $r['next_action_date'], 'untouched_days' => $daysAgo($r['updated_at'])]);
$own('preventive', $preventive,
    fn($r) => true,
    fn($r) => ['id' => (int)$r['id'], 'what' => (string)$r['title'], 'due' => $r['next_due_date'], 'days_late' => $daysAgo($r['next_due_date'])]);

$nobody['overtime_waiting'] = ['open' => (int)($pendingOvertime[0]['n'] ?? 0), 'oldest' => $pendingOvertime[0]['oldest'] ?? null];
$nobody['leave_waiting'] = ['open' => (int)($pendingLeave[0]['n'] ?? 0), 'oldest' => $pendingLeave[0]['oldest'] ?? null];

// Busiest first; people who own late work but did nothing still come through.
$list = array_values(array_map(function ($p) {
    $p['owned'] = (object)$p['owned']; // {} not [] when they own nothing
    return $p;
}, $people));
usort($list, fn($a, $b) => (($b['activity']['total'] ?? 0) <=> ($a['activity']['total'] ?? 0)) ?: strcmp($a['name'], $b['name']));

jarvis_api_send([
    'ok' => true,
    'from' => $from,
    'to' => $to,
    'office_ips' => $officeIps,
    'people' => $list,
    'nobody' => (object)$nobody,
]);

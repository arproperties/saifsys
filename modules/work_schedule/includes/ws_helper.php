<?php
/**
 * Daily Work Schedule — shared helpers.
 *
 * Who works where each day, where each worker lives, and the drive time from
 * where staff live to each site. The advice compares two teams on the same day
 * and says when swapping their sites would save driving (for example Umer &
 * Usman live in Park Place but go to Ayla, while the Jebel Ali team goes to
 * Park Place). It only advises; the person making the schedule decides.
 *
 * Tables: ws_places, ws_travel, ws_workers, ws_days, ws_blocks, ws_lines,
 * ws_line_workers (migrations/work_schedule_tables.sql).
 */

if (session_status() !== PHP_SESSION_ACTIVE) session_start();
require_once dirname(__DIR__, 3) . '/includes/auth.php';
require_once dirname(__DIR__, 3) . '/includes/db_connect.php';
require_once dirname(__DIR__, 3) . '/includes/branding.php';
require_once dirname(__DIR__, 3) . '/includes/company_helper.php';
require_once dirname(__DIR__, 3) . '/includes/module_access.php';
require_once dirname(__DIR__, 3) . '/includes/rbac_department.php';
require_once dirname(__DIR__, 3) . '/includes/url_helper.php';
// The line to Reem (key, employee code, errors) is Building Inventory's; reused, not copied.
require_once dirname(__DIR__, 3) . '/modules/building_inventory/includes/binv_helper.php';

// The schedule is about Dubai days; live PHP runs in UTC.
date_default_timezone_set('Asia/Dubai');

/** Smallest saving (minutes of driving, whole team) worth suggesting a swap for. */
const WS_SWAP_MIN_SAVING = 20;
/** A single drive this long or longer is shown in orange. */
const WS_FAR_MINUTES = 45;

if (!function_exists('h')) {
    function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
}

function ws_require_access(PDO $conn): void
{
    require_login();
    require_department_access(MODULE_WORK_SCHEDULE, DEPT_WORK_SCHEDULE, $conn);
}

function ws_base(): string
{
    return get_application_web_root() . '/modules/work_schedule';
}

/** A Y-m-d string, or today when the input is not a real date. */
function ws_clean_date(?string $d): string
{
    $d = trim((string)$d);
    $dt = DateTime::createFromFormat('!Y-m-d', $d);
    if ($dt && $dt->format('Y-m-d') === $d) {
        return $d;
    }
    return date('Y-m-d');
}

/* ───────────── Places, drive times, workers ───────────── */

/** @return array<int, array> id => place row */
function ws_places(PDO $conn, bool $activeOnly = false): array
{
    $sql = 'SELECT id, name, area, kind, reem_project_id, is_active, sort_order FROM ws_places'
        . ($activeOnly ? ' WHERE is_active = 1' : '')
        . ' ORDER BY sort_order, name';
    $out = [];
    foreach ($conn->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $r['id'] = (int)$r['id'];
        $r['reem_project_id'] = $r['reem_project_id'] !== null ? (int)$r['reem_project_id'] : null;
        $out[$r['id']] = $r;
    }
    return $out;
}

/** @return array<string,int> "a-b" (smaller id first) => minutes */
function ws_travel_map(PDO $conn): array
{
    $out = [];
    foreach ($conn->query('SELECT place_a, place_b, minutes FROM ws_travel')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['place_a'] . '-' . (int)$r['place_b']] = (int)$r['minutes'];
    }
    return $out;
}

/** Drive minutes between two places; 0 for the same place, null when not set. */
function ws_minutes(array $travel, ?int $from, ?int $to): ?int
{
    if (!$from || !$to) return null;
    if ($from === $to) return 0;
    $key = min($from, $to) . '-' . max($from, $to);
    return $travel[$key] ?? null;
}

/**
 * Active HR employees (all companies), with this module's home and short name.
 * @return array<int, array{id:int,full_name:string,position_title:string,company:string,home_place_id:?int,short_name:string}>
 */
function ws_employees(PDO $conn): array
{
    $sql = "SELECT e.id, e.full_name, e.nickname, e.position_title, c.name AS company,
                   w.home_place_id, w.short_name
            FROM employees e
            LEFT JOIN companies c ON c.id = e.company_id
            LEFT JOIN ws_workers w ON w.employee_id = e.id
            WHERE e.status IN ('active','on_leave','notice_period')
            ORDER BY e.full_name";
    $out = [];
    foreach ($conn->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $id = (int)$r['id'];
        $out[$id] = [
            'id' => $id,
            'full_name' => trim((string)$r['full_name']),
            'position_title' => trim((string)$r['position_title']),
            'company' => trim((string)$r['company']),
            'home_place_id' => $r['home_place_id'] !== null ? (int)$r['home_place_id'] : null,
            'short_name' => ws_short_name($r),
            'own_short' => trim((string)$r['short_name']),
            'skills' => [],
        ];
    }
    foreach ($conn->query('SELECT employee_id, skill_id FROM ws_worker_skills')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $eid = (int)$r['employee_id'];
        if (isset($out[$eid])) $out[$eid]['skills'][] = (int)$r['skill_id'];
    }
    return $out;
}

/** @return array<int, array{id:int,name:string,is_active:int}> id => skill */
function ws_skills(PDO $conn, bool $activeOnly = false): array
{
    $out = [];
    $sql = 'SELECT id, name, is_active FROM ws_skills' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY sort_order, name';
    foreach ($conn->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $r['id'] = (int)$r['id'];
        $r['is_active'] = (int)$r['is_active'];
        $out[$r['id']] = $r;
    }
    return $out;
}

/** True when the person has the skill, or when no skill is asked for. */
function ws_has_skill(array $employees, int $eid, ?int $skillId): bool
{
    return !$skillId || in_array($skillId, $employees[$eid]['skills'] ?? [], true);
}

/** The name used in the message: the one set here, else HR nickname, else first name. */
function ws_short_name(array $r): string
{
    foreach (['short_name', 'nickname'] as $k) {
        $v = trim((string)($r[$k] ?? ''));
        if ($v !== '') return $v;
    }
    $first = preg_split('/\s+/', trim((string)($r['full_name'] ?? '')))[0] ?? '';
    return $first === '' ? '' : mb_convert_case(mb_strtolower($first), MB_CASE_TITLE, 'UTF-8');
}

/* ───────────── A day's schedule ───────────── */

/**
 * @return array{day:?array, blocks:list<array>}
 * blocks: [{place_id, site_name, time_text, notes, lines:[{task, workers:[{employee_id, name}]}]}]
 */
function ws_load_day(PDO $conn, string $date): array
{
    $st = $conn->prepare('SELECT * FROM ws_days WHERE work_date = ?');
    $st->execute([$date]);
    $day = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$day) {
        return ['day' => null, 'blocks' => []];
    }
    return ['day' => $day, 'blocks' => ws_load_blocks($conn, (int)$day['id'])];
}

function ws_load_blocks(PDO $conn, int $dayId): array
{
    $st = $conn->prepare('SELECT id, place_id, site_name, time_text, notes FROM ws_blocks WHERE day_id = ? ORDER BY sort_order, id');
    $st->execute([$dayId]);
    $blocks = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$blocks) return [];

    $blockIds = array_map(fn($b) => (int)$b['id'], $blocks);
    $in = implode(',', array_fill(0, count($blockIds), '?'));
    $st = $conn->prepare("SELECT id, block_id, task, skill_id FROM ws_lines WHERE block_id IN ($in) ORDER BY sort_order, id");
    $st->execute($blockIds);
    $lines = $st->fetchAll(PDO::FETCH_ASSOC);

    $workersByLine = [];
    if ($lines) {
        $lineIds = array_map(fn($l) => (int)$l['id'], $lines);
        $in2 = implode(',', array_fill(0, count($lineIds), '?'));
        $st = $conn->prepare("SELECT line_id, employee_id, name FROM ws_line_workers WHERE line_id IN ($in2) ORDER BY sort_order, id");
        $st->execute($lineIds);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $w) {
            $workersByLine[(int)$w['line_id']][] = [
                'employee_id' => $w['employee_id'] !== null ? (int)$w['employee_id'] : null,
                'name' => (string)$w['name'],
            ];
        }
    }
    $linesByBlock = [];
    foreach ($lines as $l) {
        $linesByBlock[(int)$l['block_id']][] = [
            'task' => (string)$l['task'],
            'skill_id' => $l['skill_id'] !== null ? (int)$l['skill_id'] : null,
            'workers' => $workersByLine[(int)$l['id']] ?? [],
        ];
    }
    $out = [];
    foreach ($blocks as $b) {
        $out[] = [
            'place_id' => $b['place_id'] !== null ? (int)$b['place_id'] : null,
            'site_name' => (string)$b['site_name'],
            'time_text' => (string)$b['time_text'],
            'notes' => (string)$b['notes'],
            'lines' => $linesByBlock[(int)$b['id']] ?? [],
        ];
    }
    return $out;
}

/** Clean what the page sent: drop empty parts, trim and cap text, keep known ids only. */
function ws_clean_blocks($raw, array $places, array $employees, array $skills = []): array
{
    $out = [];
    if (!is_array($raw)) return $out;
    $cut = fn($s, $n) => mb_substr(trim((string)$s), 0, $n);
    foreach ($raw as $b) {
        if (!is_array($b)) continue;
        $placeId = (int)($b['place_id'] ?? 0);
        $placeId = isset($places[$placeId]) ? $placeId : null;
        $siteName = $cut($b['site_name'] ?? '', 150);
        if ($siteName === '' && $placeId) $siteName = $places[$placeId]['name'];
        $lines = [];
        foreach ((array)($b['lines'] ?? []) as $l) {
            if (!is_array($l)) continue;
            $workers = [];
            $seen = [];
            foreach ((array)($l['workers'] ?? []) as $w) {
                if (!is_array($w)) continue;
                $eid = (int)($w['employee_id'] ?? 0);
                $eid = isset($employees[$eid]) ? $eid : null;
                $name = $cut($w['name'] ?? '', 150);
                if ($name === '' && $eid) $name = $employees[$eid]['short_name'];
                if ($name === '') continue;
                $key = $eid ? 'e' . $eid : 'n' . mb_strtolower($name);
                if (isset($seen[$key])) continue;
                $seen[$key] = true;
                $workers[] = ['employee_id' => $eid, 'name' => $name];
            }
            $task = $cut($l['task'] ?? '', 500);
            if ($task === '' && !$workers) continue;
            $skillId = (int)($l['skill_id'] ?? 0);
            $lines[] = ['task' => $task, 'skill_id' => isset($skills[$skillId]) ? $skillId : null, 'workers' => $workers];
        }
        $notes = $cut($b['notes'] ?? '', 2000);
        if ($siteName === '' && !$lines && $notes === '') continue;
        if ($siteName === '') $siteName = 'Site';
        $out[] = [
            'place_id' => $placeId,
            'site_name' => $siteName,
            'time_text' => $cut($b['time_text'] ?? '', 60),
            'notes' => $notes,
            'lines' => $lines,
        ];
    }
    return $out;
}

/** Replace the whole day. Returns the day id. */
function ws_save_day(PDO $conn, string $date, string $greeting, array $blocks, int $userId): int
{
    $conn->beginTransaction();
    try {
        $st = $conn->prepare('SELECT id FROM ws_days WHERE work_date = ? FOR UPDATE');
        $st->execute([$date]);
        $dayId = (int)($st->fetchColumn() ?: 0);
        if ($dayId) {
            $conn->prepare('UPDATE ws_days SET greeting = ?, updated_by = ? WHERE id = ?')
                ->execute([$greeting, $userId, $dayId]);
            ws_delete_blocks($conn, $dayId);
        } else {
            $conn->prepare('INSERT INTO ws_days (work_date, greeting, created_by, updated_by) VALUES (?, ?, ?, ?)')
                ->execute([$date, $greeting, $userId, $userId]);
            $dayId = (int)$conn->lastInsertId();
        }
        $insB = $conn->prepare('INSERT INTO ws_blocks (day_id, place_id, site_name, time_text, notes, sort_order) VALUES (?, ?, ?, ?, ?, ?)');
        $insL = $conn->prepare('INSERT INTO ws_lines (block_id, task, skill_id, sort_order) VALUES (?, ?, ?, ?)');
        $insW = $conn->prepare('INSERT INTO ws_line_workers (line_id, employee_id, name, sort_order) VALUES (?, ?, ?, ?)');
        foreach ($blocks as $bi => $b) {
            $insB->execute([$dayId, $b['place_id'], $b['site_name'], $b['time_text'] ?: null, $b['notes'] ?: null, $bi]);
            $blockId = (int)$conn->lastInsertId();
            foreach ($b['lines'] as $li => $l) {
                $insL->execute([$blockId, $l['task'] ?: null, $l['skill_id'] ?? null, $li]);
                $lineId = (int)$conn->lastInsertId();
                foreach ($l['workers'] as $wi => $w) {
                    $insW->execute([$lineId, $w['employee_id'], $w['name'], $wi]);
                }
            }
        }
        $conn->commit();
        return $dayId;
    } catch (Throwable $e) {
        $conn->rollBack();
        throw $e;
    }
}

function ws_delete_blocks(PDO $conn, int $dayId): void
{
    $conn->prepare('DELETE w FROM ws_line_workers w JOIN ws_lines l ON l.id = w.line_id JOIN ws_blocks b ON b.id = l.block_id WHERE b.day_id = ?')->execute([$dayId]);
    $conn->prepare('DELETE l FROM ws_lines l JOIN ws_blocks b ON b.id = l.block_id WHERE b.day_id = ?')->execute([$dayId]);
    $conn->prepare('DELETE FROM ws_blocks WHERE day_id = ?')->execute([$dayId]);
}

/** The most recent saved day before $date, or null. */
function ws_previous_day(PDO $conn, string $date): ?array
{
    $st = $conn->prepare('SELECT * FROM ws_days WHERE work_date < ? ORDER BY work_date DESC LIMIT 1');
    $st->execute([$date]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/* ───────────── The WhatsApp message ───────────── */

/** "Umer", "Umer & Usman", "Ahmad, Riyad & Mahfouz" */
function ws_join_names(array $names): string
{
    $names = array_values(array_filter(array_map('trim', $names), fn($n) => $n !== ''));
    $n = count($names);
    if ($n === 0) return '';
    if ($n === 1) return $names[0];
    return implode(', ', array_slice($names, 0, $n - 1)) . ' & ' . $names[$n - 1];
}

/** "THURSDAY, 31ST DECEMBER 2026" */
function ws_heading_date(string $date): string
{
    return strtoupper(date('l, jS F Y', strtotime($date)));
}

function ws_message_text(string $date, string $greeting, array $blocks): string
{
    $out = [];
    if (trim($greeting) !== '') {
        $out[] = trim($greeting);
        $out[] = '';
    }
    $out[] = 'WORK ACTIVITIES – ' . ws_heading_date($date);
    foreach ($blocks as $i => $b) {
        $out[] = '';
        $head = ($i + 1) . '. ' . mb_strtoupper($b['site_name']);
        if (trim((string)$b['time_text']) !== '') {
            $head .= ' (' . trim($b['time_text']) . ')';
        }
        $out[] = $head;
        foreach (preg_split('/\R/', trim((string)$b['notes'])) as $note) {
            if (trim($note) !== '') $out[] = '    ' . trim($note);
        }
        foreach ($b['lines'] as $l) {
            $names = ws_join_names(array_column($l['workers'], 'name'));
            $task = trim((string)$l['task']);
            $text = $names !== '' && $task !== '' ? $names . ' – ' . $task : ($names !== '' ? $names : $task);
            $out[] = '    ' . $text;
        }
    }
    return implode("\n", $out);
}

/* ───────────── Advice ───────────── */

/**
 * Advice for one day: team swaps that save driving, people booked twice,
 * and missing setup (homes, drive times).
 *
 * @return list<array{type:string,title:string,message:string,swap?:array}>
 */
function ws_insights(array $blocks, array $employees, array $travel, array $places, array $skills = []): array
{
    $out = [];
    $skillName = fn(?int $id) => $id && isset($skills[$id]) ? $skills[$id]['name'] : '';

    // Teams: one per line that sits on a known site and has workers with a home.
    $teams = [];
    $where = [];         // employee_id => list of site names (double booking)
    $noHome = [];        // employee_id => name
    $noTravel = [];      // "home → site" => true
    $noSkills = [];      // employee_id => name (no skills ticked at all)
    $wrongSkill = [];    // list of "Name (needs AC at Park Place)"
    foreach ($blocks as $bi => $b) {
        foreach ($b['lines'] as $li => $l) {
            $members = [];
            $empIds = [];
            $need = $l['skill_id'] ?? null;
            foreach ($l['workers'] as $w) {
                $eid = $w['employee_id'];
                if (!$eid || !isset($employees[$eid])) continue;
                $where[$eid][] = $b['site_name'];
                $empIds[] = $eid;
                if (!$employees[$eid]['skills']) {
                    $noSkills[$eid] = $w['name'];
                } elseif (!ws_has_skill($employees, $eid, $need)) {
                    $wrongSkill[] = $w['name'] . ' (' . $b['site_name'] . ' needs ' . $skillName($need) . ')';
                }
                $home = $employees[$eid]['home_place_id'];
                if (!$home) {
                    $noHome[$eid] = $w['name'];
                    continue;
                }
                if ($b['place_id'] && ws_minutes($travel, $home, $b['place_id']) === null) {
                    $noTravel[($places[$home]['name'] ?? '?') . ' → ' . ($places[$b['place_id']]['name'] ?? '?')] = true;
                }
                $members[] = ['id' => $eid, 'name' => $w['name'], 'home' => $home];
            }
            if ($b['place_id'] && $members) {
                $teams[] = ['bi' => $bi, 'li' => $li, 'site' => $b['place_id'], 'site_name' => $b['site_name'], 'members' => $members,
                    'names' => array_column($l['workers'], 'name'), 'need' => $need, 'emp' => $empIds];
            }
        }
    }

    // Swaps between two teams at different sites.
    $swaps = [];
    $blocked = [];
    $n = count($teams);
    for ($i = 0; $i < $n; $i++) {
        for ($j = $i + 1; $j < $n; $j++) {
            $A = $teams[$i];
            $B = $teams[$j];
            if ($A['site'] === $B['site']) continue;
            $now = ws_team_minutes($A['members'], $A['site'], $travel);
            $nowB = ws_team_minutes($B['members'], $B['site'], $travel);
            $altA = ws_team_minutes($A['members'], $B['site'], $travel);
            $altB = ws_team_minutes($B['members'], $A['site'], $travel);
            if ($now === null || $nowB === null || $altA === null || $altB === null) continue;
            $saving = ($now + $nowB) - ($altA + $altB);
            if ($saving < WS_SWAP_MIN_SAVING) continue;
            // Only when each team can do the other job (skills ticked on the Setup page).
            $missing = [];
            foreach ($A['emp'] as $eid) if (!ws_has_skill($employees, $eid, $B['need'])) $missing[] = $employees[$eid]['short_name'] . ' (' . $skillName($B['need']) . ')';
            foreach ($B['emp'] as $eid) if (!ws_has_skill($employees, $eid, $A['need'])) $missing[] = $employees[$eid]['short_name'] . ' (' . $skillName($A['need']) . ')';
            if ($missing) {
                $blocked[] = ['saving' => $saving, 'A' => $A, 'B' => $B, 'missing' => $missing];
                continue;
            }
            $swaps[] = ['saving' => $saving, 'A' => $A, 'B' => $B, 'now' => $now + $nowB, 'alt' => $altA + $altB];
        }
    }
    usort($swaps, fn($x, $y) => $y['saving'] <=> $x['saving']);
    $used = [];
    foreach ($swaps as $s) {
        $ka = $s['A']['bi'] . ':' . $s['A']['li'];
        $kb = $s['B']['bi'] . ':' . $s['B']['li'];
        if (isset($used[$ka]) || isset($used[$kb])) continue; // one suggestion per team
        $used[$ka] = $used[$kb] = true;
        $an = ws_join_names($s['A']['names']);
        $bn = ws_join_names($s['B']['names']);
        $needs = [];
        if ($s['A']['need']) $needs[] = $s['A']['site_name'] . ' needs ' . $skillName($s['A']['need']);
        if ($s['B']['need']) $needs[] = $s['B']['site_name'] . ' needs ' . $skillName($s['B']['need']);
        $skillNote = $needs
            ? ' Skills match (' . implode(', ', $needs) . ').'
            : ' No skill is set on these jobs, so check both teams can do the other job.';
        $out[] = [
            'type' => 'warning',
            'title' => 'Closer team: save about ' . $s['saving'] . ' min of driving',
            'message' => 'Send ' . $an . ' to ' . $s['B']['site_name'] . ' and ' . $bn . ' to ' . $s['A']['site_name']
                . '. Driving for both teams goes from ' . $s['now'] . ' to ' . $s['alt']
                . ' min (one way, people with a home set).' . $skillNote
                . ((count($s['A']['names']) > count($s['A']['emp']) || count($s['B']['names']) > count($s['B']['emp'])) ? ' Typed names (not in HR) are not checked.' : ''),
            'swap' => ['a' => [$s['A']['bi'], $s['A']['li']], 'b' => [$s['B']['bi'], $s['B']['li']]],
        ];
    }

    usort($blocked, fn($x, $y) => $y['saving'] <=> $x['saving']);
    foreach (array_slice($blocked, 0, 2) as $s) {
        $ka = $s['A']['bi'] . ':' . $s['A']['li'];
        $kb = $s['B']['bi'] . ':' . $s['B']['li'];
        if (isset($used[$ka]) || isset($used[$kb])) continue;
        $out[] = [
            'type' => 'info',
            'title' => 'Closer team, but skills missing',
            'message' => 'Swapping ' . ws_join_names($s['A']['names']) . ' (' . $s['A']['site_name'] . ') with ' . ws_join_names($s['B']['names'])
                . ' (' . $s['B']['site_name'] . ') would save about ' . $s['saving'] . ' min, but these are not marked for the other job: '
                . implode(', ', array_unique($s['missing'])) . '. If they can do it, tick the skill on the Setup page.',
            'link' => 'setup.php#workers',
        ];
    }

    foreach ($where as $eid => $sites) {
        if (count($sites) > 1) {
            $out[] = [
                'type' => 'danger',
                'title' => 'Booked twice',
                'message' => $employees[$eid]['short_name'] . ' is on ' . count($sites) . ' lines: ' . implode(', ', array_unique($sites)) . '.',
            ];
        }
    }
    if ($wrongSkill) {
        $out[] = [
            'type' => 'danger',
            'title' => 'Skill does not match',
            'message' => 'Not marked for this job: ' . implode('; ', array_unique($wrongSkill)) . '. Change the team, or tick the skill on the Setup page if they can do it.',
            'link' => 'setup.php#workers',
        ];
    }
    if ($noSkills) {
        $out[] = [
            'type' => 'info',
            'title' => 'Skills not set',
            'message' => 'Tick what these people can do: ' . implode(', ', array_values($noSkills)) . '.',
            'link' => 'setup.php#workers',
        ];
    }
    if ($noHome) {
        $out[] = [
            'type' => 'info',
            'title' => 'Where they live is not set',
            'message' => 'Set where these people live so the schedule can advise: ' . implode(', ', array_values($noHome)) . '.',
            'link' => 'setup.php#workers',
        ];
    }
    if ($noTravel) {
        $out[] = [
            'type' => 'info',
            'title' => 'Drive time missing',
            'message' => 'Add the drive minutes for: ' . implode('; ', array_keys($noTravel)) . '.',
            'link' => 'setup.php#travel',
        ];
    }
    return $out;
}

/** Sum of one-way drive minutes for a team to a site, or null if any is unknown. */
function ws_team_minutes(array $members, int $site, array $travel): ?int
{
    $sum = 0;
    foreach ($members as $m) {
        $min = ws_minutes($travel, $m['home'], $site);
        if ($min === null) return null;
        $sum += $min;
    }
    return $sum;
}

/** Simple counts for a day. */
function ws_day_counts(array $blocks): array
{
    $people = [];
    $typed = 0;
    foreach ($blocks as $b) {
        foreach ($b['lines'] as $l) {
            foreach ($l['workers'] as $w) {
                if ($w['employee_id']) $people[$w['employee_id']] = true;
                else $typed++;
            }
        }
    }
    return ['sites' => count($blocks), 'staff' => count($people), 'typed' => $typed];
}

/** Total one-way driving (minutes) for the staff whose home and drive time are known. */
function ws_day_drive_minutes(array $blocks, array $employees, array $travel): int
{
    $sum = 0;
    foreach ($blocks as $b) {
        foreach ($b['lines'] as $l) {
            foreach ($l['workers'] as $w) {
                $eid = $w['employee_id'];
                if (!$eid || !isset($employees[$eid])) continue;
                $m = ws_minutes($travel, $employees[$eid]['home_place_id'], $b['place_id']);
                if ($m !== null) $sum += $m;
            }
        }
    }
    return $sum;
}

/* ───────────── Reem: the day's manpower plan for linked project sites ───────────── */

const WS_REEM_PATH = '/api/from-saifsys/projects';

/** One call to Reem's projects, as the person logged in. Throws BinvError with Reem's own sentence. */
function ws_reem(PDO $conn, string $method, string $path = '', ?array $json = null, int $timeout = 8)
{
    return binv_reem(binv_employee_code($conn, (int)current_user_id()), $method, $path, $json, null, false, $timeout, WS_REEM_PATH);
}

/**
 * The plan rows Reem keeps for one site block: per trade, how many and who.
 * Trade = the skill the line needs, else its task. A line with no people whose task starts
 * with a number ("7 helpers (third party)") counts that number.
 */
function ws_plan_rows(array $block, array $skills): array
{
    $rows = [];
    foreach ($block['lines'] as $l) {
        $names = array_column($l['workers'], 'name');
        $count = count($names);
        $task = trim((string)$l['task']);
        $trade = !empty($l['skill_id']) && isset($skills[$l['skill_id']]) ? $skills[$l['skill_id']]['name'] : $task;
        if (!$count && preg_match('/^(\d{1,4})\s+(.+)$/u', $task, $m)) {
            $count = (int)$m[1];
            $trade = trim($m[2]);
        }
        if (!$count) continue;
        if ($trade === '') $trade = 'Workers';
        $trade = mb_substr($trade, 0, 60);
        $key = mb_strtolower($trade);
        if (!isset($rows[$key])) $rows[$key] = ['trade' => $trade, 'count' => 0, 'names' => []];
        $rows[$key]['count'] += $count;
        $rows[$key]['names'] = array_values(array_unique(array_merge($rows[$key]['names'], $names)));
    }
    return array_values($rows);
}

/**
 * Send the day's plan for every site linked to a Reem project (an empty plan clears a site
 * that is no longer on the day). Returns problems to show; saving the schedule never fails
 * because of Reem.
 */
function ws_send_plans(PDO $conn, string $date, array $blocks, array $places, array $skills): array
{
    $linked = array_filter($places, fn($p) => !empty($p['reem_project_id']));
    if (!$linked || !binv_reem_configured()) return [];
    $problems = [];
    foreach ($linked as $p) {
        $rows = [];
        foreach ($blocks as $b) {
            if ((int)$b['place_id'] === $p['id']) $rows = array_merge($rows, ws_plan_rows($b, $skills));
        }
        try {
            ws_reem($conn, 'PUT', '/' . $p['reem_project_id'] . '/plan/' . $date, ['rows' => $rows]);
        } catch (Throwable $e) {
            $problems[] = $p['name'] . ': ' . $e->getMessage();
        }
    }
    return $problems;
}

/**
 * Planned vs recorded in Reem for one day, per linked place id: ['planned' => ?int, 'recorded' => ?int]
 * or ['error' => text]. Asked with a short wait; never breaks the page.
 */
function ws_reem_day(PDO $conn, string $date, array $places): array
{
    $out = [];
    if (!binv_reem_configured()) return $out;
    foreach ($places as $p) {
        if (empty($p['reem_project_id'])) continue;
        try {
            $days = ws_reem($conn, 'GET', '/' . $p['reem_project_id'] . '/plan?from=' . $date . '&to=' . $date, null, 4);
            $d = $days[0] ?? [];
            $out[$p['id']] = ['planned' => $d['planned'] ?? null, 'recorded' => $d['recorded'] ?? null];
        } catch (Throwable $e) {
            $out[$p['id']] = ['error' => $e->getMessage()];
        }
    }
    return $out;
}

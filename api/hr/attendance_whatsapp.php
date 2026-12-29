<?php
/**
 * API: attendance from the WhatsApp attendance group (sent by WA Observer, "Send to apps").
 *
 * Its own key: WA_ATTENDANCE_KEY in includes/config.php, sent as
 * `Authorization: Bearer <key>` or `X-WA-Key: <key>`. Empty or missing = 503, so
 * uploading this file without configuring it changes nothing.
 *
 *   POST JSON {"name": "Ali Khan", "date": "2026-12-26", "time": "9am-6pm"}
 *        time is a range ("9am-6pm", "9:30-18:00") = check-in and check-out; empty or
 *        left out = the normal day, 09:00 to 18:00; one time alone ("08:05") works like the
 *        camera: the first of the day is the check-in, a later one moves the check-out on.
 *
 * The name must match ONE current employee (active, on leave, notice period):
 * the closest spelling when it is clearly one person (see below), or a name listed in WA_ATTENDANCE_ALIASES (config.php: ['rabbahul' => 'E00123'], checked first),
 * the full name, two or more words that all appear in one full name, or a first name
 * on its own when it is the first word of exactly one. No match or
 * more than one = 422 and nothing is saved (the observer shows the answer).
 *
 * Like the entrance camera, the earliest time of the day is the check-in and a
 * later one moves the check-out on. The row is written with source='import' and the
 * note "WhatsApp attendance", status Pending, so HR approves it like any other.
 * A day that already has another kind of record (staff app, HR, leave, absent,
 * approved) is left alone: answered ok with "skipped".
 *
 * A range that goes from pm to am ("9pm-6am", "21:00-06:00", or "(night shift)" in the text) is a night shift: the
 * row is kept on the date the shift started, and the check-out is the next morning, as HR keeps a night shift.
 *
 * "status" is optional. Left out (or "present") = a normal day as above. "absent" records the day as Absent
 * and "off" (or "day off") as Day off, with no times; they are written as they are (not Pending), with the same
 * note, and a later message from us can change them, e.g. {"status": "absent"} and then a time = present.
 *   POST JSON {"name": "Ali Khan", "date": "2026-12-26", "status": "absent"}
 *
 * Sending the same message again changes nothing.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/../../includes/attendance_self.php';

const WA_ATT_NOTE = 'WhatsApp attendance';
const WA_ATT_MAX_AGE_DAYS = 7;
const WA_ATT_DEFAULT_IN = '09:00';
const WA_ATT_DEFAULT_OUT = '18:00';

function wa_att_send(array $body, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Lower case, no punctuation, single spaces. */
function wa_att_norm(string $s): string
{
    $s = mb_strtolower($s, 'UTF-8');
    $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? '';
    return trim(preg_replace('/\s+/u', ' ', $s) ?? '');
}

/** "8:05", "08.05", "8:05 pm", "1705" -> "HH:MM", or null. */
function wa_att_time(string $t): ?string
{
    $t = strtolower(trim($t));
    if (!preg_match('/^(\d{1,2})(?:[:.h]?(\d{2}))?\s*([ap]\.?m\.?)?$/', $t, $m)) {
        return null;
    }
    $h = (int)$m[1];
    $min = isset($m[2]) && $m[2] !== '' ? (int)$m[2] : 0;
    $ap = isset($m[3]) ? $m[3][0] : '';
    if ($ap !== '') {
        if ($h < 1 || $h > 12) {
            return null;
        }
        $h = ($h % 12) + ($ap === 'p' ? 12 : 0);
    }
    if ($h > 23 || $min > 59) {
        return null;
    }
    return sprintf('%02d:%02d', $h, $min);
}

$secret = defined('WA_ATTENDANCE_KEY') ? (string)WA_ATTENDANCE_KEY : '';
if ($secret === '') {
    wa_att_send(['ok' => false, 'error' => 'WA_ATTENDANCE_KEY is not set on this server.'], 503);
}
$given = (string)($_SERVER['HTTP_X_WA_KEY'] ?? '');
if ($given === '') {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (stripos($auth, 'Bearer ') === 0) {
        $given = trim(substr($auth, 7));
    }
}
if ($given === '' || !hash_equals($secret, $given)) {
    wa_att_send(['ok' => false, 'error' => 'Not authorised.'], 401);
}
if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
    wa_att_send(['ok' => false, 'error' => 'POST only.'], 405);
}

$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) {
    wa_att_send(['ok' => false, 'error' => 'Send JSON: name, date, time.'], 400);
}
$name = trim((string)($in['name'] ?? ''));
$date = trim((string)($in['date'] ?? ''));
// No time given = the normal day, 09:00 to 18:00. "9am-6pm" = both times. One time alone behaves like the camera.
$rawTime = trim((string)($in['time'] ?? ''));
// "status": absent / off (day off) record the day without times; anything else is a normal day.
$statusIn = strtolower(trim(preg_replace('/[\s_-]+/', ' ', (string)($in['status'] ?? ''))));
$mark = null;   // the attendance status to write when the day is marked, null = a normal day with times
if ($statusIn === 'absent' || $statusIn === 'absence') {
    $mark = 'absent';
} elseif ($statusIn === 'off' || $statusIn === 'day off') {
    $mark = 'day_off';
} elseif ($statusIn !== '' && $statusIn !== 'present') {
    wa_att_send(['ok' => false, 'error' => 'status must be present, absent or off.'], 400);
}
$times = [];
$night = false;
if ($mark !== null) {
    $times = ['00:00'];   // not used: a marked day has no times
} elseif ($rawTime === '') {
    $times = [WA_ATT_DEFAULT_IN, WA_ATT_DEFAULT_OUT];
} else {
    // "(night shift)" in the time text says the range ends the next morning.
    $nightHint = (bool)preg_match('/night\s*shift/i', $rawTime);
    $rawTime = trim(preg_replace('/[\s(\[]*night\s*shift[\s)\]]*/i', ' ', $rawTime) ?? $rawTime);
    $parts = preg_split('/\s*(?:-|\x{2013}|\x{2014}|\bto\b)\s*/u', $rawTime) ?: [];
    foreach ($parts as $p) {
        $tt = wa_att_time($p);
        if ($tt === null) {
            $times = [];
            break;
        }
        $times[] = $tt;
    }
    if (count($times) === 2) {
        $marked = (bool)preg_match('/[ap]\.?m/i', $parts[0] . $parts[1]);
        if ($nightHint && !$marked && (int)substr($times[0], 0, 2) < 12 && $times[1] < $times[0]) {
            // "9-6 (night shift)" with no am/pm: from 9 in the evening to 6 in the morning
            $times[0] = sprintf('%02d:%s', (int)substr($times[0], 0, 2) + 12, substr($times[0], 3));
        }
        if ($times[1] <= $times[0]) {
            if (!preg_match('/[ap]\.?m/i', $parts[1]) && (int)substr($times[1], 0, 2) < 12
                && sprintf('%02d:%s', (int)substr($times[1], 0, 2) + 12, substr($times[1], 3)) > $times[0]) {
                // "9-6" with no am/pm: the end is the evening
                $times[1] = sprintf('%02d:%s', (int)substr($times[1], 0, 2) + 12, substr($times[1], 3));
            } elseif ((int)substr($times[0], 0, 2) >= 12 && (int)substr($times[1], 0, 2) < 12) {
                $night = true;   // pm to am ("9pm-6am", "21:00-06:00"): ends the next morning
            }
        }
    }
}
$time = $times[0] ?? null;
if (count($times) > 2 || (count($times) === 2 && $times[1] <= $times[0] && !$night)) {
    $time = null;
}
if ($name === '' || ($mark === null && $time === null) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    wa_att_send(['ok' => false, 'error' => 'name and date (YYYY-MM-DD) are required, and time (HH:MM) unless status is absent or off.'], 400);
}
$d = DateTimeImmutable::createFromFormat('!Y-m-d', $date, attendance_self_tz());
if (!$d || $d->format('Y-m-d') !== $date) {
    wa_att_send(['ok' => false, 'error' => 'date is not a real date.'], 400);
}
$today = attendance_self_now()->setTime(0, 0);
if ($d > $today) {
    wa_att_send(['ok' => false, 'error' => 'date is in the future.'], 422);
}
if ($d < $today->modify('-' . WA_ATT_MAX_AGE_DAYS . ' days')) {
    wa_att_send(['ok' => false, 'error' => 'date is more than ' . WA_ATT_MAX_AGE_DAYS . ' days old; HR enters it by hand.'], 422);
}

if ($mark === 'day_off') {
    $col = $conn->query("SHOW COLUMNS FROM attendance LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
    if (!$col || strpos((string)$col['Type'], "'day_off'") === false) {
        wa_att_send(['ok' => false, 'error' => 'Day off is not set up in this database yet (run migrations/hr_attendance_day_off.sql).'], 422);
    }
}

// Match the name against current employees only.
$people = $conn->query(
    "SELECT id, full_name, employee_code, company_id
       FROM employees
      WHERE status IN ('active', 'on_leave', 'notice_period')"
)->fetchAll(PDO::FETCH_ASSOC);

$want = wa_att_norm($name);
$wantWords = $want === '' ? [] : explode(' ', $want);
$exact = [];
$words = [];
$first = [];
$aliasCode = null;
if (defined('WA_ATTENDANCE_ALIASES') && is_array(WA_ATTENDANCE_ALIASES)) {
    foreach (WA_ATTENDANCE_ALIASES as $k => $code) {
        if (wa_att_norm((string)$k) === $want) {
            $aliasCode = (string)$code;
        }
    }
}
foreach ($people as $p) {
    $full = wa_att_norm((string)$p['full_name']);
    if ($aliasCode !== null) {
        if (strcasecmp((string)$p['employee_code'], $aliasCode) === 0) {
            $exact[] = $p;
        }
        continue;
    }
    if ($full === $want) {
        $exact[] = $p;
        continue;
    }
    $have = explode(' ', $full);
    if (count($wantWords) >= 2 && !array_diff($wantWords, $have)) {
        $words[] = $p;
    } elseif (count($wantWords) === 1 && $have[0] === $want) {
        $first[] = $p;   // a first name on its own
    }
}
$hits = $exact ?: ($words ?: $first);
$notSure = !$exact && !$words && $first;   // a first name on its own
$closest = false;

// Nothing exact: the closest spelling, when it is clearly one person ("Jaggath" -> "Jagath").
// Each word given is compared with each word of the full name; a word may be off by
// 1 letter (5-7 letters long) or 2 (8 or more); words of 4 letters or fewer must be exact.
if (!$hits && $wantWords) {
    $scored = [];
    foreach ($people as $p) {
        $have = explode(' ', wa_att_norm((string)$p['full_name']));
        $total = 0;
        foreach ($wantWords as $w) {
            $len = mb_strlen($w);
            $max = $len <= 4 ? 0 : ($len <= 7 ? 1 : 2);
            $best = 99;
            foreach ($have as $h) {
                $best = min($best, levenshtein($w, $h));
            }
            if ($best > $max) {
                $total = null;
                break;
            }
            $total += $best;
        }
        if ($total !== null) {
            $scored[] = [$total, $p];
        }
    }
    usort($scored, static fn($x, $y) => $x[0] <=> $y[0]);
    if ($scored && (count($scored) === 1 || $scored[1][0] > $scored[0][0])) {
        $hits = [$scored[0][1]];
        $closest = true;
    } elseif ($scored) {
        $hits = array_map(static fn($x) => $x[1], $scored);   // a tie: ambiguous, refused below
    }
}
if (count($hits) !== 1) {
    $list = array_map(static fn($p) => $p['employee_code'] . ' ' . $p['full_name'], array_slice($hits, 0, 5));
    wa_att_send([
        'ok' => false,
        'error' => $hits ? 'More than one current employee matches "' . $name . '".' : 'No current employee matches "' . $name . '".',
        'candidates' => $list,
    ], 422);
}
$emp = $hits[0];
$employeeId = (int)$emp['id'];
$notSure = $notSure || $closest;

// The note on the row: short and factual.
$rowNote = WA_ATT_NOTE;
if ($notSure) {
    $rowNote .= '. "' . $name . '" = ' . $emp['full_name'] . ' (' . $emp['employee_code'] . '), ' . ($closest ? 'closest name' : 'first name only');
}
if ($mark !== null) {
    $rowNote .= '. ' . ($mark === 'absent' ? 'Marked absent' : 'Marked day off');
} elseif ($rawTime === '') {
    $rowNote .= '. No time given: 9 to 6';
} elseif ($night) {
    $rowNote .= '. Night shift (out is the next morning)';
}
$rowNote = mb_substr($rowNote, 0, 255);
$row = attendance_self_today_row($conn, $employeeId, $date);
$checkIn = $row && $row['check_in'] ? substr((string)$row['check_in'], 0, 5) : null;
$checkOut = $row && $row['check_out'] ? substr((string)$row['check_out'], 0, 5) : null;

if ($row) {
    $mine = (string)$row['source'] === 'import' && in_array((string)$row['status'], ['pending', 'absent', 'day_off'], true)
        && strpos((string)($row['notes'] ?? ''), WA_ATT_NOTE) === 0;
    $empty = (string)$row['status'] === 'pending' && empty($row['check_in']) && empty($row['check_out']);
    if (!$mine && !$empty) {
        wa_att_send(['ok' => true, 'skipped' => 'This day is already recorded (' . $row['source'] . ', ' . $row['status'] . ').',
            'employee' => $emp['full_name'], 'code' => $emp['employee_code']]);
    }
}

if ($mark !== null) {
    if ($row && (string)$row['status'] === $mark && (string)$row['source'] === 'import') {
        wa_att_send(['ok' => true, 'changed' => false, 'status' => $mark, 'employee' => $emp['full_name'], 'code' => $emp['employee_code']]);
    }
    try {
        $conn->prepare(
            "INSERT INTO attendance (employee_id, work_date, check_in, check_out, hours, status, source, notes, company_id)
             VALUES (?, ?, NULL, NULL, NULL, ?, 'import', ?, ?)
             ON DUPLICATE KEY UPDATE
                check_in = NULL, check_out = NULL, hours = NULL, status = VALUES(status),
                source = 'import', notes = VALUES(notes), updated_at = NOW()"
        )->execute([$employeeId, $date, $mark, $rowNote, (int)($emp['company_id'] ?: 1)]);
    } catch (PDOException $e) {
        wa_att_send(['ok' => false, 'error' => 'Could not save the attendance.'], 500);
    }
    try {
        $saved = attendance_self_today_row($conn, $employeeId, $date);
        attendance_self_audit($conn, 'attendance_whatsapp', (int)($saved['id'] ?? 0), $emp,
            'WhatsApp attendance: ' . $mark . ' on ' . $date,
            ['employee_id' => $employeeId, 'work_date' => $date, 'status' => $mark, 'source' => 'import']);
    } catch (Throwable $e) {
        // the log never stops the attendance answer
    }
    wa_att_send(['ok' => true, 'changed' => true, 'status' => $mark, 'matched' => $closest ? 'closest spelling' : ($notSure ? 'first name' : 'name'), 'employee' => $emp['full_name'], 'code' => $emp['employee_code']]);
}

if (count($times) === 2) {
    // a range says the whole day: it replaces what an earlier message of ours set
    if ($checkIn === $times[0] && $checkOut === $times[1]) {
        wa_att_send(['ok' => true, 'changed' => false, 'employee' => $emp['full_name'], 'code' => $emp['employee_code'],
            'check_in' => $checkIn, 'check_out' => $checkOut]);
    }
    [$checkIn, $checkOut] = $times;
} elseif ($checkIn === null || $time < $checkIn) {
    if ($checkIn !== null && $checkOut === null) {
        $checkOut = $checkIn;   // the earlier first time was really the only time so far: it becomes the out
    }
    $checkIn = $time;
} elseif ($time > $checkIn && ($checkOut === null || $time > $checkOut)) {
    $checkOut = $time;
} else {
    wa_att_send(['ok' => true, 'changed' => false, 'employee' => $emp['full_name'], 'code' => $emp['employee_code'],
        'check_in' => $checkIn, 'check_out' => $checkOut]);
}
$hours = attendance_self_hours($checkIn, $checkOut);
if ($night) {   // out is the next morning: the same way HR counts a night shift
    $hours = round(((strtotime('1970-01-02 ' . $checkOut . ' UTC') - strtotime('1970-01-01 ' . $checkIn . ' UTC')) / 3600), 2);
}

try {
    $conn->prepare(
        "INSERT INTO attendance (employee_id, work_date, check_in, check_out, hours, status, source, notes, company_id)
         VALUES (?, ?, ?, ?, ?, 'pending', 'import', ?, ?)
         ON DUPLICATE KEY UPDATE
            check_in = VALUES(check_in), check_out = VALUES(check_out), hours = VALUES(hours),
            status = 'pending', source = 'import', notes = VALUES(notes), updated_at = NOW()"
    )->execute([$employeeId, $date, $checkIn, $checkOut, $hours, $rowNote, (int)($emp['company_id'] ?: 1)]);
} catch (PDOException $e) {
    wa_att_send(['ok' => false, 'error' => 'Could not save the attendance.'], 500);
}

try {
    $saved = attendance_self_today_row($conn, $employeeId, $date);
    attendance_self_audit($conn, 'attendance_whatsapp', (int)($saved['id'] ?? 0), $emp,
        'WhatsApp attendance ' . $time . ' on ' . $date,
        ['employee_id' => $employeeId, 'work_date' => $date, 'check_in' => $checkIn, 'check_out' => $checkOut, 'source' => 'import']);
} catch (Throwable $e) {
    // the log never stops the attendance answer
}

wa_att_send(['ok' => true, 'changed' => true, 'matched' => $closest ? 'closest spelling' : ($notSure ? 'first name' : 'name'), 'employee' => $emp['full_name'], 'code' => $emp['employee_code'],
    'check_in' => $checkIn, 'check_out' => $checkOut] + ($night ? ['night_shift' => true, 'hours' => $hours] : []));

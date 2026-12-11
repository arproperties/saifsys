<?php
/**
 * Sandwich rule: a weekly off or public holiday (one day or several in a row)
 * that sits between two absent days counts as absent, and one that sits
 * between two leave days counts as leave ("Holiday leave").
 *
 *   Sat absent, Sun weekly off, Mon absent      -> Sun counts as absent
 *   Thu leave,  Fri holiday,    Sat leave       -> Fri counts as leave
 *   leave on one side, absent on the other      -> not counted
 *
 * "Before" and "after" are the nearest days that are not a weekly off or
 * holiday, and they may fall in the next or previous month, so 31 Oct absent +
 * 1 Nov off + 2 Nov absent counts 1 Nov (in November).
 *
 * hr_attendance_sandwich_sync() writes these days into attendance (Absent /
 * On Leave) so the Attendance list and payroll show them like any other day.
 * Its rows carry HR_SANDWICH_NOTE in Notes, so they are recognised again: when
 * an absence next to them changes, they are removed (or turned back into the
 * Weekly Off row they were).
 */

require_once __DIR__ . '/hr_weekly_off.php';
require_once __DIR__ . '/hr_weekly_off_plans.php';

/** How far outside the period to look for the day before / after a run of days off. */
const HR_SANDWICH_LOOKAROUND_DAYS = 14;
/** Notes prefix of a row added by the sandwich rule. */
const HR_SANDWICH_NOTE = '[Sandwich] ';
/** Notes prefix of a Weekly Off row the sandwich rule changed (turned back on undo). */
const HR_SANDWICH_NOTE_WAS_OFF = '[Sandwich:weekly_off] ';

function hr_sandwich_is_auto(?string $notes): bool
{
    return strncmp((string)$notes, '[Sandwich', 9) === 0;
}

/**
 * Days off in $from..$to that count as absent or leave under the sandwich rule.
 *
 * @return array<int, array<string, string>> employee_id => [Y-m-d => 'absent'|'leave']
 */
function hr_attendance_sandwich_days(PDO $conn, array $employeeIds, string $from, string $to): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
    if (!$ids || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $from > $to) {
        return [];
    }
    $pad = HR_SANDWICH_LOOKAROUND_DAYS;
    $wFrom = date('Y-m-d', strtotime($from . " -$pad days"));
    $wTo = date('Y-m-d', strtotime($to . " +$pad days"));
    $in = implode(',', $ids);
    $valid = static fn($v) => ($v && $v !== '0000-00-00') ? (string)$v : null;

    $meta = [];
    foreach ($conn->query("SELECT id, company_id, location_id, date_joined, exit_date, last_working_day FROM employees WHERE id IN ($in)") as $m) {
        $meta[(int)$m['id']] = $m;
    }
    $att = [];
    $st = $conn->prepare("SELECT employee_id, work_date, status, notes FROM attendance WHERE employee_id IN ($in) AND work_date BETWEEN ? AND ?");
    $st->execute([$wFrom, $wTo]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        // A row this rule added is still the day off underneath.
        $att[(int)$r['employee_id']][$r['work_date']] = hr_sandwich_is_auto($r['notes']) ? 'weekly_off' : (string)$r['status'];
    }
    $leaves = [];
    $st = $conn->prepare("SELECT employee_id, date_from, date_to FROM leave_requests
        WHERE employee_id IN ($in) AND status = 'approved' AND date_from <= ? AND date_to >= ?");
    $st->execute([$wTo, $wFrom]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $leaves[(int)$l['employee_id']][] = $l;
    }
    $holidays = $conn->query("SELECT holiday_date, repeats_annually, location_id FROM holidays WHERE holiday_date IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
    $plans = hr_weekly_off_plan_map($conn, $ids, $wFrom, $wTo);

    $out = [];
    foreach ($ids as $eid) {
        if (!isset($meta[$eid])) {
            continue;
        }
        $m = $meta[$eid];
        $joined = $valid($m['date_joined'] ?? null);
        $left = $valid($m['last_working_day'] ?? null) ?? $valid($m['exit_date'] ?? null);
        $companyId = isset($m['company_id']) ? (int)$m['company_id'] : null;
        $locationId = (int)($m['location_id'] ?? 0);

        // Each day as: A absent, L leave, O weekly off / holiday, X anything else.
        $days = [];
        for ($d = new DateTimeImmutable($wFrom); $d->format('Y-m-d') <= $wTo; $d = $d->modify('+1 day')) {
            $ymd = $d->format('Y-m-d');
            $status = $att[$eid][$ymd] ?? null;
            if (($joined && $ymd < $joined) || ($left && $ymd > $left)) {
                $days[$ymd] = 'X';
            } elseif ($status === 'absent') {
                $days[$ymd] = 'A';
            } elseif ($status === 'on_leave') {
                $days[$ymd] = 'L';
            } elseif ($status === 'weekly_off') {
                $days[$ymd] = 'O';
            } elseif ($status !== null) {
                $days[$ymd] = 'X'; // worked, half, excused, day off granted, ...
            } elseif (hr_sandwich_on_leave($leaves[$eid] ?? [], $ymd)) {
                $days[$ymd] = 'L';
            } elseif (hr_sandwich_is_holiday($holidays, $locationId, $d)
                || (int)$d->format('N') === hr_weekly_off_for_employee($conn, $eid, $companyId, $ymd)
                || hr_sandwich_plan_off($plans[$eid] ?? [], $d)) {
                $days[$ymd] = 'O';
            } else {
                $days[$ymd] = 'X'; // no record
            }
        }

        // Each run of O days: look at the day just before and just after.
        $keys = array_keys($days);
        $n = count($keys);
        for ($i = 0; $i < $n; $i++) {
            if ($days[$keys[$i]] !== 'O') {
                continue;
            }
            $j = $i;
            while ($j + 1 < $n && $days[$keys[$j + 1]] === 'O') {
                $j++;
            }
            $before = $i > 0 ? $days[$keys[$i - 1]] : null;
            $after = $j + 1 < $n ? $days[$keys[$j + 1]] : null;
            if ($before !== null && $before === $after && ($before === 'A' || $before === 'L')) {
                for ($k = $i; $k <= $j; $k++) {
                    if ($keys[$k] >= $from && $keys[$k] <= $to) {
                        $out[$eid][$keys[$k]] = $before === 'A' ? 'absent' : 'leave';
                    }
                }
            }
            $i = $j;
        }
    }
    return $out;
}

/** Count of sandwich days per employee: employee_id => ['absent' => n, 'leave' => n]. */
function hr_attendance_sandwich_counts(PDO $conn, array $employeeIds, string $from, string $to): array
{
    $out = [];
    foreach (hr_attendance_sandwich_days($conn, $employeeIds, $from, $to) as $eid => $days) {
        $c = ['absent' => 0, 'leave' => 0];
        foreach ($days as $kind) {
            $c[$kind]++;
        }
        $out[$eid] = $c;
    }
    return $out;
}

/**
 * Write the sandwich days of $from..$to into attendance, and take back rows
 * this rule added that no longer apply. Called after attendance is saved, with
 * the dates around the change. The attendance lock is not applied: these rows
 * follow from a change HR was allowed to make.
 *
 * @return array{added:int, removed:int}
 */
function hr_attendance_sandwich_sync(PDO $conn, array $employeeIds, string $from, string $to, ?int $userId = null): array
{
    require_once __DIR__ . '/../../includes/hr_attendance_attachments.php';
    $n = ['added' => 0, 'removed' => 0];
    $ids = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
    if (!$ids || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $from > $to) {
        return $n;
    }
    $want = hr_attendance_sandwich_days($conn, $ids, $from, $to);
    $in = implode(',', $ids);
    $st = $conn->prepare("SELECT a.id, a.employee_id, a.work_date, a.status, a.notes, e.company_id
        FROM attendance a JOIN employees e ON e.id = a.employee_id
        WHERE a.employee_id IN ($in) AND a.work_date BETWEEN ? AND ?");
    $st->execute([$from, $to]);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[(int)$r['employee_id']][$r['work_date']] = $r;
    }
    $company = $conn->prepare('SELECT company_id FROM employees WHERE id = ?');
    $ins = $conn->prepare("INSERT INTO attendance (employee_id, work_date, status, source, notes, created_by, updated_by, company_id)
                           VALUES (?, ?, ?, 'admin', ?, ?, ?, ?)");
    $upd = $conn->prepare("UPDATE attendance SET status = ?, notes = ?, hours = NULL, updated_by = ?, updated_at = NOW() WHERE id = ?");
    $del = $conn->prepare("DELETE FROM attendance WHERE id = ?");
    $text = static fn(string $kind) => $kind === 'absent'
        ? 'Day off between two absent days (sandwich rule)'
        : 'Day off between two leave days (holiday leave)';

    // Its CREATE TABLE check would end the transaction below: run it first (it is cached).
    hr_attendance_tables_ready($conn);
    $own = !$conn->inTransaction();
    if ($own) {
        $conn->beginTransaction();
    }
    try {
        foreach ($ids as $eid) {
            // Add / update the days that should be counted.
            foreach ($want[$eid] ?? [] as $ymd => $kind) {
                $status = $kind === 'absent' ? 'absent' : 'on_leave';
                $row = $rows[$eid][$ymd] ?? null;
                if (!$row) {
                    $company->execute([$eid]);
                    $ins->execute([$eid, $ymd, $status, HR_SANDWICH_NOTE . $text($kind), $userId, $userId, (int)($company->fetchColumn() ?: 1)]);
                    $n['added']++;
                } elseif (hr_sandwich_is_auto($row['notes'])) {
                    if ($row['status'] !== $status) {
                        $prefix = strncmp((string)$row['notes'], HR_SANDWICH_NOTE_WAS_OFF, strlen(HR_SANDWICH_NOTE_WAS_OFF)) === 0 ? HR_SANDWICH_NOTE_WAS_OFF : HR_SANDWICH_NOTE;
                        $upd->execute([$status, $prefix . $text($kind), $userId, (int)$row['id']]);
                        hr_attendance_log_status_change($conn, (int)$row['id'], $row['status'], $status, $text($kind), $row['notes'], $userId);
                    }
                } elseif ($row['status'] === 'weekly_off') {
                    $upd->execute([$status, HR_SANDWICH_NOTE_WAS_OFF . $text($kind), $userId, (int)$row['id']]);
                    hr_attendance_log_status_change($conn, (int)$row['id'], 'weekly_off', $status, $text($kind), $row['notes'], $userId);
                    $n['added']++;
                }
            }
            // Take back rows of this rule that no longer apply.
            foreach ($rows[$eid] ?? [] as $ymd => $row) {
                if (isset($want[$eid][$ymd]) || !hr_sandwich_is_auto($row['notes'])) {
                    continue;
                }
                if (strncmp((string)$row['notes'], HR_SANDWICH_NOTE_WAS_OFF, strlen(HR_SANDWICH_NOTE_WAS_OFF)) === 0) {
                    $upd->execute(['weekly_off', 'Weekly off (no longer between two absent / leave days)', $userId, (int)$row['id']]);
                    hr_attendance_log_status_change($conn, (int)$row['id'], $row['status'], 'weekly_off', 'No longer between two absent / leave days', $row['notes'], $userId);
                } else {
                    hr_attendance_attachments_purge($conn, (int)$row['id']);
                    $del->execute([(int)$row['id']]);
                }
                $n['removed']++;
            }
        }
        if ($own) {
            $conn->commit();
        }
    } catch (Throwable $e) {
        if ($own) {
            $conn->rollBack();
        }
        throw $e;
    }
    return $n;
}

/** Sync around one changed day (the days off next to it, both sides). */
function hr_attendance_sandwich_sync_around(PDO $conn, int $employeeId, string $date, ?int $userId = null, ?string $dateTo = null): array
{
    $pad = HR_SANDWICH_LOOKAROUND_DAYS;
    return hr_attendance_sandwich_sync(
        $conn,
        [$employeeId],
        date('Y-m-d', strtotime($date . " -$pad days")),
        date('Y-m-d', strtotime(($dateTo ?? $date) . " +$pad days")),
        $userId
    );
}

/** One line for the page after a save, or '' when nothing changed. */
function hr_attendance_sandwich_message(array $n): string
{
    $parts = [];
    if (!empty($n['added'])) $parts[] = $n['added'] . ' day off ' . ($n['added'] === 1 ? 'was' : 'were') . ' counted as absent / leave (between two absent or leave days)';
    if (!empty($n['removed'])) $parts[] = $n['removed'] . ' day off ' . ($n['removed'] === 1 ? 'is' : 'are') . ' no longer counted';
    return $parts ? ucfirst(implode('; ', $parts)) . '.' : '';
}

function hr_sandwich_on_leave(array $leaves, string $ymd): bool
{
    foreach ($leaves as $l) {
        if ($l['date_from'] <= $ymd && $l['date_to'] >= $ymd) {
            return true;
        }
    }
    return false;
}

function hr_sandwich_is_holiday(array $holidays, int $locationId, DateTimeImmutable $d): bool
{
    $ymd = $d->format('Y-m-d');
    foreach ($holidays as $h) {
        if (($h['location_id'] === null || (int)$h['location_id'] === $locationId)
            && ($h['holiday_date'] === $ymd || ((int)$h['repeats_annually'] === 1 && substr($h['holiday_date'], 5) === $d->format('m-d')))) {
            return true;
        }
    }
    return false;
}

function hr_sandwich_plan_off(array $plans, DateTimeImmutable $d): bool
{
    $dow = (int)$d->format('N');
    foreach ($plans as $pl) {
        if ((int)$pl['weekday'] === $dow && hr_weekly_off_plan_hits($pl, $d->format('Y-m-d'))) {
            return true;
        }
    }
    return false;
}

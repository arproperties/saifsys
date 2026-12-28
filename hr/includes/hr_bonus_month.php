<?php
/**
 * Pay month of a profile bonus (HR > Employee > Bonus tab).
 *
 * A bonus belongs to one payroll month. Payroll pays it only in the run whose
 * period ends in that month, instead of carrying it into every later run.
 * employee_bonuses.pay_month holds the first day of that month. Bonuses saved
 * before the column existed have NULL there and keep the old rule (paid by the
 * first run that ends on or after the bonus date).
 *
 * Off until migrations/hr_bonus_pay_month.sql has run.
 */

function hr_bonus_month_ready(PDO $conn): bool
{
    static $ok = null;
    if ($ok === null) {
        try {
            $ok = (bool)$conn->query("SHOW COLUMNS FROM employee_bonuses LIKE 'pay_month'")->fetchColumn();
        } catch (Throwable $e) {
            $ok = false;
        }
    }
    return $ok;
}

/** "2026-12" from the month picker -> "2026-12-01"; null when it is not a month. */
function hr_bonus_month_from_input($value): ?string
{
    $value = trim((string)$value);
    if (!preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $value, $m) || (int)$m[1] < 2000 || (int)$m[1] > 2100) {
        return null;
    }
    return $m[1] . '-' . $m[2] . '-01';
}

/**
 * SQL for "this bonus is due in the run that ends on $toParam".
 * Needs one ? for the run's period_to (twice: the month, then the legacy date).
 * $alias is the employee_bonuses alias.
 */
function hr_bonus_due_sql(PDO $conn, string $alias = 'eb'): string
{
    if (!hr_bonus_month_ready($conn)) {
        return "{$alias}.bonus_date <= ?";
    }
    return "(({$alias}.pay_month IS NOT NULL AND {$alias}.pay_month = DATE_FORMAT(?, '%Y-%m-01'))"
         . " OR ({$alias}.pay_month IS NULL AND {$alias}.bonus_date <= ?))";
}

/** Parameters for hr_bonus_due_sql(), given the run's period_to. */
function hr_bonus_due_params(PDO $conn, string $to): array
{
    return hr_bonus_month_ready($conn) ? [$to, $to] : [$to];
}

/**
 * Same, for a posted run's "waiting" list: this month or any earlier one that
 * was never paid, never a later month.
 */
function hr_bonus_waiting_sql(PDO $conn, string $alias = 'eb'): string
{
    if (!hr_bonus_month_ready($conn)) {
        return '1=1';
    }
    return "({$alias}.pay_month IS NULL OR {$alias}.pay_month <= DATE_FORMAT(?, '%Y-%m-01'))";
}

function hr_bonus_waiting_params(PDO $conn, string $to): array
{
    return hr_bonus_month_ready($conn) ? [$to] : [];
}

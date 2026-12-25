<?php
/**
 * Per-booking calendar settings (Overview > Calendar box): the "paid until" day
 * the bar is green up to, the paid / unpaid colours, and which lines the hover
 * card shows. Nothing here touches an invoice, a payment or the ledger.
 */

function ars_cs_ensure_table(PDO $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $conn->exec("
            CREATE TABLE IF NOT EXISTS ars_booking_calendar_settings (
                booking_id   INT NOT NULL,
                company_id   INT NOT NULL,
                paid_until   DATE NULL DEFAULT NULL,
                paid_color   VARCHAR(7) NULL DEFAULT NULL,
                unpaid_color VARCHAR(7) NULL DEFAULT NULL,
                hover_fields VARCHAR(255) NULL DEFAULT NULL,
                updated_by   INT NULL DEFAULT NULL,
                updated_at   DATETIME NULL DEFAULT NULL,
                PRIMARY KEY (booking_id),
                KEY idx_company (company_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (Throwable $e) {
        error_log('ARS calendar settings table: ' . $e->getMessage());
    }
}

/** Every line the hover card can show, in the order it shows them. */
function ars_cs_hover_fields(): array
{
    return [
        'name_no'    => 'Guest name · booking number',
        'unit_dates' => 'Unit · dates · nights · plan',
        'rent'       => 'Monthly rent',
        'status'     => 'Status (checked in / confirmed)',
        'paid_until' => 'Paid until',
        'balance'    => 'Balance due',
        'next_due'   => 'Next due date and amount',
        'received'   => 'Received so far',
        'deposit'    => 'Security deposit',
        'renewal'    => 'Renewal status',
        'latest'     => 'Latest status note',
        'phone'      => 'Phone number',
    ];
}

/** The lines shown when nothing was chosen for a booking. */
function ars_cs_default_hover(): array
{
    return ['name_no', 'unit_dates', 'rent', 'status', 'paid_until', 'balance', 'next_due', 'renewal', 'latest'];
}

function ars_cs_hex($value): ?string
{
    $value = strtolower(trim((string)$value));
    return preg_match('/^#[0-9a-f]{6}$/', $value) ? $value : null;
}

/**
 * @param list<int> $bookingIds
 * @return array<int,array{paid_until:?string,paid_color:?string,unpaid_color:?string,hover:?list<string>,updated_at:?string}>
 */
function ars_cs_get_map(PDO $conn, int $companyId, array $bookingIds): array
{
    $bookingIds = array_values(array_unique(array_filter(array_map('intval', $bookingIds))));
    if (!$bookingIds) {
        return [];
    }
    ars_cs_ensure_table($conn);
    $valid = array_keys(ars_cs_hover_fields());
    $out = [];
    try {
        $in = implode(',', array_fill(0, count($bookingIds), '?'));
        $st = $conn->prepare("
            SELECT booking_id, paid_until, paid_color, unpaid_color, hover_fields, updated_at
            FROM ars_booking_calendar_settings
            WHERE company_id = ? AND booking_id IN ($in)
        ");
        $st->execute(array_merge([$companyId], $bookingIds));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $hover = null;
            if ($r['hover_fields'] !== null && $r['hover_fields'] !== '') {
                $hover = array_values(array_intersect($valid, explode(',', (string)$r['hover_fields'])));
            }
            $out[(int)$r['booking_id']] = [
                'paid_until'   => $r['paid_until'] !== null ? substr((string)$r['paid_until'], 0, 10) : null,
                'paid_color'   => ars_cs_hex($r['paid_color']),
                'unpaid_color' => ars_cs_hex($r['unpaid_color']),
                'hover'        => $hover,
                'updated_at'   => $r['updated_at'] !== null ? (string)$r['updated_at'] : null,
            ];
        }
    } catch (Throwable $e) {
        error_log('ARS calendar settings read: ' . $e->getMessage());
    }
    return $out;
}

/**
 * Save one booking's settings. A blank / null value goes back to the default.
 *
 * @param array{paid_until:?string,paid_color:?string,unpaid_color:?string,hover:?list<string>} $new
 */
function ars_cs_save(PDO $conn, int $companyId, int $bookingId, int $userId, array $new): void
{
    ars_cs_ensure_table($conn);
    $hover = $new['hover'];
    if (is_array($hover)) {
        $hover = array_values(array_intersect(array_keys(ars_cs_hover_fields()), $hover));
        if ($hover === ars_cs_default_hover()) {
            $hover = null;
        }
    }
    $empty = $new['paid_until'] === null && $new['paid_color'] === null && $new['unpaid_color'] === null && $hover === null;
    if ($empty) {
        $conn->prepare('DELETE FROM ars_booking_calendar_settings WHERE booking_id = ? AND company_id = ?')
            ->execute([$bookingId, $companyId]);
        return;
    }
    $conn->prepare("
        INSERT INTO ars_booking_calendar_settings
            (booking_id, company_id, paid_until, paid_color, unpaid_color, hover_fields, updated_by, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE paid_until = VALUES(paid_until), paid_color = VALUES(paid_color),
            unpaid_color = VALUES(unpaid_color), hover_fields = VALUES(hover_fields),
            updated_by = VALUES(updated_by), updated_at = NOW()
    ")->execute([
        $bookingId, $companyId, $new['paid_until'], $new['paid_color'], $new['unpaid_color'],
        is_array($hover) ? implode(',', $hover) : null, $userId ?: null,
    ]);
}

/**
 * The day the money received pays up to, worked out the same way the calendar always has:
 * the first month not paid in full (a part-paid month counts the days its money covers),
 * or, with no plan, the share of the nights the money received covers.
 *
 * @param array<string,mixed>|null $schedule ars_payment_plan_schedule()'s result
 */
function ars_cs_auto_paid_until(string $checkIn, string $occEnd, ?array $schedule, float $totalAmount, float $balanceWhole): string
{
    $checkIn = substr($checkIn, 0, 10);
    $occEnd = substr($occEnd, 0, 10);
    if ($balanceWhole <= 0.009 || $checkIn === '' || $occEnd === '') {
        return $occEnd;
    }
    if ($schedule && !empty($schedule['instalments'])) {
        $list = array_values($schedule['instalments']);
        foreach ($list as $at => $inst) {
            if ($inst['state'] === 'paid' || (float)$inst['unpaid'] <= 0.009) {
                continue;
            }
            $day = (string)$inst['due_date'];
            if ((float)$inst['paid'] > 0.009 && (float)$inst['amount'] > 0.009) {
                $nextDue = $list[$at + 1]['due_date'] ?? $occEnd;
                $span = max(1, (int)round((strtotime($nextDue) - strtotime($day)) / 86400));
                $daysPaid = (int)floor($span * min(1.0, (float)$inst['paid'] / (float)$inst['amount']) + 0.0001);
                if ($daysPaid >= 1) {
                    $day = date('Y-m-d', strtotime($day . ' +' . ($daysPaid - 1) . ' days'));
                }
            }
            return min($day, $occEnd);
        }
        return $occEnd;
    }
    $nights = (int)((strtotime($occEnd) - strtotime($checkIn)) / 86400);
    $share = $totalAmount > 0.009 ? max(0.0, min(1.0, ($totalAmount - $balanceWhole) / $totalAmount)) : 0.0;
    return date('Y-m-d', strtotime($checkIn . ' +' . (int)floor($nights * $share + 0.0001) . ' days'));
}

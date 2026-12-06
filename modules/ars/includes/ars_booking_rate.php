<?php
/**
 * ARS booking → Stay & guest → Rate → Edit: the rate the stay is let at, monthly or daily.
 *
 * Kept where the booking wizard keeps it (ars_bookings.display_rate_type / display_rate). It changes no invoice:
 * it is the price the Extend tab opens on for the next period (monthly ÷ 30 a night, or the daily rate).
 * Every change is logged with who, when and why (ars_booking_rate_log).
 */

const ABR_MONTH_DAYS = 30;

function abr_ensure_table(PDO $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $conn->exec("CREATE TABLE IF NOT EXISTS ars_booking_rate_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        company_id INT NOT NULL,
        booking_id INT NOT NULL,
        old_type VARCHAR(10) NULL,
        old_rate DECIMAL(12,2) NULL,
        new_type VARCHAR(10) NOT NULL,
        new_rate DECIMAL(12,2) NOT NULL,
        reason VARCHAR(500) NOT NULL,
        changed_by INT NULL,
        changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_abr_booking (booking_id, company_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

/** The newest change (with who made it), or null. */
function abr_last_change(PDO $conn, int $companyId, int $bookingId): ?array
{
    abr_ensure_table($conn);
    $st = $conn->prepare("SELECT l.*, COALESCE(NULLIF(TRIM(u.fullname), ''), u.username, u.email) AS changed_by_name
        FROM ars_booking_rate_log l LEFT JOIN `user` u ON u.id = l.changed_by
        WHERE l.booking_id = ? AND l.company_id = ? ORDER BY l.id DESC LIMIT 1");
    $st->execute([$bookingId, $companyId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** "Monthly · AED 4,000.00", or '—'. */
function abr_label(?string $type, $rate): string
{
    if ($rate === null || $rate === '' || (string)$type === '') {
        return '—';
    }
    $names = ['monthly' => 'Monthly', 'nightly' => 'Daily', 'weekly' => 'Weekly'];
    return ($names[$type] ?? ucfirst((string)$type)) . ' · AED ' . number_format((float)$rate, 2);
}

/**
 * The price per night the next extension opens on: from the booking's Rate (monthly ÷ 30, weekly ÷ 7, daily as
 * it is), else the booking's nightly rate.
 */
function abr_next_night_price(array $booking): float
{
    $type = (string)($booking['display_rate_type'] ?? '');
    $rate = (float)($booking['display_rate'] ?? 0);
    if ($rate > 0) {
        if ($type === 'monthly') {
            return round($rate / ABR_MONTH_DAYS, 2);
        }
        if ($type === 'weekly') {
            return round($rate / 7, 2);
        }
        if ($type === 'nightly') {
            return round($rate, 2);
        }
    }
    return (float)(($booking['rate_override'] ?? null) ?: ($booking['nightly_rate'] ?? 0));
}

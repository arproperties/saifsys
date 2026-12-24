<?php
/**
 * Payments a guest sent through Reem's WhatsApp agent, waiting for an admin's check.
 *
 * The agent never records a payment. It files what the guest says they paid, with the receipt photo, in
 * ars_wa_payments (status waiting); the receipt goes straight onto the booking's attachments so it can be
 * opened like any other. Nothing touches the books until an admin opens ARS → WhatsApp payments and taps
 * Confirm: then the payment is recorded exactly as the booking page's "record payment" does, under that admin.
 * Reject records nothing and keeps the reason.
 */

declare(strict_types=1);

$__arsRoot = dirname(__DIR__, 3);
require_once __DIR__ . '/ars_helpers.php';
require_once __DIR__ . '/ars_pricing.php';
require_once __DIR__ . '/ars_account_roles.php';
require_once __DIR__ . '/ars_booking_balance.php';
require_once __DIR__ . '/ars_booking_attachments.php';
require_once __DIR__ . '/ars_activity.php';
require_once __DIR__ . '/ars_guest_notifications.php';
require_once __DIR__ . '/ars_accounting.php';
require_once __DIR__ . '/ars_financial_lock.php';
require_once $__arsRoot . '/includes/AuditService.php';

const ARS_WA_PAY_METHODS = ['bank_transfer', 'cash', 'card', 'online', 'cheque'];

function ars_wa_payments_ensure(PDO $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $conn->exec("CREATE TABLE IF NOT EXISTS ars_wa_payments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        company_id INT NOT NULL,
        booking_id INT NOT NULL,
        booking_number VARCHAR(50) NULL,
        guest_id INT NULL,
        wa_phone VARCHAR(20) NOT NULL,
        amount DECIMAL(12,2) NOT NULL,
        payment_method VARCHAR(30) NOT NULL,
        reference_number VARCHAR(120) NULL,
        guest_note VARCHAR(500) NULL,
        attachment_id INT NULL,
        request_id VARCHAR(80) NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'waiting',
        payment_id INT NULL,
        decided_by INT NULL,
        decided_at DATETIME NULL,
        reject_reason VARCHAR(500) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_ars_wa_pay_request (request_id),
        KEY idx_ars_wa_pay_status (company_id, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

/** One number written two ways (+971 50…, 00971 50…, 050…) is the same number: the last 9 digits match. */
function ars_wa_same_phone(string $stored, string $digits): bool
{
    $a = preg_replace('/\D+/', '', $stored);
    return strlen($a) >= 8 && strlen($digits) >= 8 && substr($a, -9) === substr($digits, -9);
}

/** The ARS bookings whose guest has this WhatsApp number, newest stay first. Cancelled and expired ones are left out. */
function ars_wa_bookings_for_phone(PDO $conn, int $cid, string $digits, bool $lock = false): array
{
    $s = $conn->prepare("SELECT b.*, g.phone AS guest_phone, g.first_name, g.last_name, u.unit_number, bd.name AS building_name
        FROM ars_bookings b
        JOIN ars_guests g ON g.id = b.guest_id
        LEFT JOIN re_units u ON u.id = b.unit_id
        LEFT JOIN re_buildings bd ON bd.id = u.building_id
        WHERE b.company_id = ? AND g.phone LIKE ? AND b.status NOT IN ('cancelled', 'expired')
        ORDER BY b.check_in DESC, b.id DESC LIMIT 30" . ($lock ? ' FOR UPDATE' : ''));
    $s->execute([$cid, '%' . substr($digits, -9)]);
    return array_values(array_filter($s->fetchAll(PDO::FETCH_ASSOC), fn($b) => ars_wa_same_phone((string)$b['guest_phone'], $digits)));
}

/** What the booking page shows as owed right now. */
function ars_wa_balance(PDO $conn, array $b): array
{
    $f = ars_booking_balances($conn, (int)$b['company_id'], [$b])[(int)$b['id']] ?? null;
    return [
        'total' => round((float)($f['total'] ?? $b['total_amount'] ?? 0), 2),
        'received' => round((float)($f['received'] ?? 0), 2),
        'balance' => round((float)($f['balance'] ?? 0), 2),
    ];
}

/** Owner, Admin, or ARS Core: who may confirm, as for record_payment on the booking page. */
function ars_wa_can_confirm(PDO $conn, int $userId): bool
{
    if ($userId <= 0) {
        return false;
    }
    $roles = $conn->prepare('SELECT r.name FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?');
    $roles->execute([$userId]);
    if (array_intersect(['Owner', 'Admin'], $roles->fetchAll(PDO::FETCH_COLUMN) ?: [])) {
        return true;
    }
    $dept = $conn->prepare("SELECT COUNT(*) FROM user_roles ur JOIN role_departments rd ON rd.role_id = ur.role_id
        WHERE ur.user_id = ? AND rd.module = 'ars' AND rd.department = 'ars_core'");
    $dept->execute([$userId]);
    return (int)$dept->fetchColumn() > 0;
}

/**
 * Confirm: the payment recorded as the booking page records it (row, journal, totals, lock, audit, activity,
 * the guest's notice), under the admin who confirmed, and the receipt linked to it. Returns [ok, message].
 */
function ars_wa_payment_confirm(PDO $conn, int $waId, int $userId, array $form): array
{
    ars_wa_payments_ensure($conn);
    ars_ensure_payment_total_column($conn);
    ars_ensure_receipt_account_columns($conn);
    $amount = round((float)($form['amount'] ?? 0), 2);
    $method = (string)($form['payment_method'] ?? '');
    $date = trim((string)($form['payment_date'] ?? ''));
    $code = trim((string)($form['receipt_account_code'] ?? ''));
    $reference = trim((string)($form['reference_number'] ?? ''));
    if ($amount <= 0) {
        return [false, 'The amount must be more than zero.'];
    }
    if (!in_array($method, ARS_WA_PAY_METHODS, true)) {
        return [false, 'Pick how it was paid.'];
    }
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$d || $d->format('Y-m-d') !== $date) {
        return [false, 'The payment date must be a date.'];
    }

    $conn->beginTransaction();
    try {
        $w = $conn->prepare('SELECT * FROM ars_wa_payments WHERE id = ? FOR UPDATE');
        $w->execute([$waId]);
        $wp = $w->fetch(PDO::FETCH_ASSOC);
        if (!$wp || $wp['status'] !== 'waiting') {
            $conn->rollBack();
            return [false, 'This payment was already dealt with.'];
        }
        $s = $conn->prepare('SELECT * FROM ars_bookings WHERE id = ? AND company_id = ? FOR UPDATE');
        $s->execute([(int)$wp['booking_id'], (int)$wp['company_id']]);
        $b = $s->fetch(PDO::FETCH_ASSOC);
        if (!$b || in_array((string)$b['status'], ['cancelled', 'expired'], true)) {
            $conn->rollBack();
            return [false, 'The booking is cancelled or gone: reject this one instead.'];
        }
        $cid = (int)$b['company_id'];
        $bookingId = (int)$b['id'];
        $gl = ars_financial_gl_company_id($conn, $cid);
        $check = ars_resolve_receipt_account($conn, $gl, $method, $code);
        if (!$check['success']) {
            $conn->rollBack();
            return [false, (string)$check['error']];
        }
        $notes = 'Sent on WhatsApp through Reem, checked by admin' . ($wp['guest_note'] ? ': ' . $wp['guest_note'] : '');
        $conn->prepare("INSERT INTO ars_booking_payments
                (booking_id, company_id, amount, total_amount, payment_method, receipt_account_code, payment_date, reference_number, payment_link_url, payment_link_status, notes, recorded_by)
            VALUES (?, ?, ?, NULL, ?, ?, ?, ?, NULL, NULL, ?, ?)")
            ->execute([$bookingId, $cid, $amount, $method, (string)$check['account_code'], $date, $reference !== '' ? $reference : null, mb_substr($notes, 0, 500), $userId]);
        $paymentId = (int)$conn->lastInsertId();
        $pm = $conn->prepare('SELECT * FROM ars_booking_payments WHERE id = ?');
        $pm->execute([$paymentId]);
        $journal = ars_post_payment_journal($conn, $pm->fetch(PDO::FETCH_ASSOC), $b, $userId);
        if (empty($journal['success'])) {
            throw new RuntimeException('Payment journal failed: ' . ($journal['error'] ?? 'Unknown error'));
        }
        ars_recalc_booking_totals($conn, $bookingId);
        $s->execute([$bookingId, $cid]);
        $b = $s->fetch(PDO::FETCH_ASSOC) ?: $b;
        ars_booking_engage_financial_lock($conn, $b, 'Payment recorded', $userId);
        if (!empty($wp['attachment_id'])) {
            $conn->prepare('UPDATE ars_booking_attachments SET payment_id = ? WHERE id = ? AND booking_id = ?')->execute([$paymentId, (int)$wp['attachment_id'], $bookingId]);
        }
        $conn->prepare("UPDATE ars_wa_payments SET status = 'confirmed', payment_id = ?, decided_by = ?, decided_at = NOW() WHERE id = ?")->execute([$paymentId, $userId, $waId]);
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        return [false, 'The payment was not recorded: ' . $e->getMessage()];
    }

    // After the commit, as the booking page does: a failure here never undoes a recorded payment.
    try {
        AuditService::logEvent([
            'action' => 'receipt_created', 'module' => 'ars', 'company_id' => $cid,
            'object_type' => 'ars_bookings', 'object_id' => (string)$bookingId,
            'object_ref' => (string)($b['booking_number'] ?? ('Booking #' . $bookingId)),
            'summary' => 'Recorded payment of ' . number_format($amount, 2) . ' for booking ' . ($b['booking_number'] ?? ('#' . $bookingId)) . ' (sent on WhatsApp, checked by admin)',
            'user_id' => $userId, 'source' => 'user', 'success' => true,
            'new_data' => ['amount' => $amount, 'payment_method' => $method, 'wa_payment_id' => $waId],
        ]);
        ars_booking_activity_log($conn, [
            'company_id' => $cid, 'booking_id' => $bookingId, 'booking_number' => $b['booking_number'] ?? null,
            'event_category' => 'payment', 'event_type' => 'payment_received', 'title' => 'Payment received (WhatsApp, checked by admin)',
            'new_value' => number_format($amount, 2, '.', ''),
            'related_entity_type' => 'ars_booking_payment', 'related_entity_id' => $paymentId,
            'related_journal_id' => $journal['journal_id'] ?? null, 'created_by' => $userId,
        ]);
        ars_guest_notification_create($conn, [
            'company_id' => $cid, 'guest_id' => (int)$b['guest_id'], 'booking_id' => $bookingId, 'payment_id' => $paymentId,
            'event_type' => 'payment_succeeded', 'title' => 'Payment received',
            'message' => 'We received your payment for booking ' . (string)($b['booking_number'] ?? ('#' . $bookingId)) . '.',
            'cta_route' => '/guest/bookings/' . $bookingId,
        ]);
    } catch (Throwable $ignored) {
    }
    return [true, 'Recorded AED ' . number_format($amount, 2) . ' on ' . ($b['booking_number'] ?? ('#' . $bookingId)) . '.'];
}

function ars_wa_payment_reject(PDO $conn, int $waId, int $userId, string $reason): array
{
    ars_wa_payments_ensure($conn);
    $reason = trim($reason);
    if (mb_strlen($reason) < 3) {
        return [false, 'Write why it is rejected.'];
    }
    $u = $conn->prepare("UPDATE ars_wa_payments SET status = 'rejected', reject_reason = ?, decided_by = ?, decided_at = NOW() WHERE id = ? AND status = 'waiting'");
    $u->execute([mb_substr($reason, 0, 500), $userId, $waId]);
    return $u->rowCount() ? [true, 'Rejected. Nothing was recorded.'] : [false, 'This payment was already dealt with.'];
}

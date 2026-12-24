<?php
/**
 * Jarvis API v1 — a payment received on an ARS booking, recorded from Reem.
 *
 * Loaded only by ../act.php, after the action key has been checked and the acting user
 * found; opened directly it does nothing. $conn, $in (the JSON body), $action, $actorId,
 * $actorName and the jarvis_api_* helpers come from there. Reem calls `record` only after a
 * person approved it on a card.
 *
 *   quote   what recording this payment would do, nothing saved: the booking, what it still
 *           owes, the balance after, the receipt account saifsys would use.
 *   record  the payment, recorded: the booking page's own "record_payment" (modules/ars/
 *           ajax_booking_actions.php) — the payment row, the accounting journal, the booking
 *           totals, the financial lock, the audit and activity lines and the guest's
 *           "payment received" notice — in one transaction.
 *
 * Body (both): booking_id (or booking_number), amount, payment_method (cash | bank_transfer |
 *   card | online | cheque; default cash), payment_date (YYYY-MM-DD, default today),
 *   reference_number, notes, and receipt_account_code (optional: saifsys picks the account only when
 *   exactly one fits the method; with several it answers receipt_account_needed and lists them).
 * record also takes request_id (Reem's number for the approval: the same number never records
 *   twice) and expected_balance (the balance on the card the person approved: a different one
 *   is refused, nothing recorded).
 *
 * Either action may also carry `receipt` {file_name, data_base64}: a photo or PDF of the receipt (10 MB at
 * most). `record` files it on the booking under Payment Receipts, linked to the payment, as the booking page's
 * upload does. If the payment is recorded but the file is refused, the answer says so (receipt.saved = false):
 * the payment stands.
 *
 * Who may pay in, and how much (for example never more than the balance due) is Reem's rule for
 * its agent, not enforced here: this door does what the booking page does, which takes any
 * amount above zero. It answers balance_before and balance_after so the caller can apply its rule.
 * Edit and delete payment are not here.
 *
 * Only for a saifsys user who is Owner, Admin or in ARS Core (the booking page's own rule for
 * record_payment); anyone else is refused with not_allowed (403), the quote included.
 */

declare(strict_types=1);

if (!defined('JARVIS_ACT')) {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 4);
require_once $root . '/modules/ars/includes/ars_helpers.php';
require_once $root . '/modules/ars/includes/ars_pricing.php';
require_once $root . '/modules/ars/includes/ars_account_roles.php';
require_once $root . '/modules/ars/includes/ars_booking_balance.php';
require_once $root . '/modules/ars/includes/ars_booking_attachments.php';
require_once $root . '/modules/ars/includes/ars_activity.php';
require_once $root . '/modules/ars/includes/ars_guest_notifications.php';
require_once $root . '/modules/ars/includes/ars_accounting.php';
require_once $root . '/modules/ars/includes/ars_financial_lock.php';
require_once $root . '/includes/AuditService.php';

const JARVIS_PAY_METHODS = ['cash', 'bank_transfer', 'card', 'online', 'cheque'];

function jarvis_pay_fail(string $code, string $message, int $status = 400, array $extra = []): void
{
    // The answer ends the request (exit), which skips any finally: undo a transaction still open first.
    $conn = $GLOBALS['conn'] ?? null;
    if ($conn instanceof PDO && $conn->inTransaction()) {
        $conn->rollBack();
    }
    jarvis_api_error($code, $message, $status, $extra);
}

/** Owner, Admin, or a role in the ARS Core department: record_payment's rule on the booking page. */
function jarvis_pay_actor_allowed(PDO $conn, int $userId): bool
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

if (!jarvis_pay_actor_allowed($conn, (int)$actorId)) {
    jarvis_pay_fail('not_allowed', ($actorName ?: 'This user') . ' has no ARS Core rights in saifsys (needs Owner, Admin or ARS Core to record a payment). Nothing was changed.', 403);
}
if (!in_array($action, ['quote', 'record'], true)) {
    jarvis_pay_fail('unknown_action', 'Unknown action. Try quote or record.', 404);
}

/** The booking, in the ARS company. */
function jarvis_pay_booking(PDO $conn, array $in, bool $lock = false): array
{
    $cid = (int)($conn->query("SELECT id FROM companies WHERE code = 'ARS' AND is_active = 1 LIMIT 1")->fetchColumn() ?: 0);
    if ($cid === 0) {
        jarvis_pay_fail('no_ars_company', 'No active company with code ARS.', 500);
    }
    $id = (int)($in['booking_id'] ?? 0);
    $number = trim((string)($in['booking_number'] ?? ''));
    if ($id <= 0 && $number === '') {
        jarvis_pay_fail('no_booking', 'booking_id or booking_number is required.');
    }
    $s = $conn->prepare('SELECT b.* FROM ars_bookings b WHERE b.company_id = ? AND ' . ($id > 0 ? 'b.id = ?' : 'b.booking_number = ?') . ($lock ? ' FOR UPDATE' : ''));
    $s->execute([$cid, $id > 0 ? $id : $number]);
    $b = $s->fetch(PDO::FETCH_ASSOC);
    if (!$b) {
        jarvis_pay_fail('no_booking', 'No ARS booking ' . ($id > 0 ? "with id $id" : "numbered $number") . '.', 404);
    }
    if (in_array((string)$b['status'], ['cancelled', 'expired'], true)) {
        jarvis_pay_fail('booking_closed', 'This booking is ' . $b['status'] . ': no payment can be recorded on it.', 409);
    }
    return $b;
}

/** What the booking page shows as owed right now. */
function jarvis_pay_balance(PDO $conn, array $b): array
{
    $f = ars_booking_balances($conn, (int)$b['company_id'], [$b])[(int)$b['id']] ?? null;
    return [
        'total' => round((float)($f['total'] ?? $b['total_amount'] ?? 0), 2),
        'received' => round((float)($f['received'] ?? 0), 2),
        'balance' => round((float)($f['balance'] ?? 0), 2),
    ];
}

/** The payment the body describes, checked: [amount, method, date, reference, notes, account_code, account_name]. */
function jarvis_pay_input(PDO $conn, array $in, array $b): array
{
    $amount = round((float)($in['amount'] ?? 0), 2);
    if ($amount <= 0) {
        jarvis_pay_fail('bad_amount', 'amount must be more than zero.');
    }
    $method = (string)($in['payment_method'] ?? 'cash');
    if (!in_array($method, JARVIS_PAY_METHODS, true)) {
        jarvis_pay_fail('bad_method', 'payment_method must be one of ' . implode(', ', JARVIS_PAY_METHODS) . '.');
    }
    $date = trim((string)($in['payment_date'] ?? '')) ?: date('Y-m-d');
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$d || $d->format('Y-m-d') !== $date) {
        jarvis_pay_fail('bad_date', 'payment_date must be YYYY-MM-DD.');
    }
    ars_ensure_receipt_account_columns($conn);
    $gl = ars_financial_gl_company_id($conn, (int)$b['company_id']);
    $code = trim((string)($in['receipt_account_code'] ?? ''));
    if ($code === '') {
        // Left out: saifsys picks only when exactly one active cash/bank account fits the method. With
        // several (a bank can have an Airbnb clearing line next to the real account) it never guesses:
        // it lists them and the caller asks the person.
        $opts = ars_receipt_account_options($conn, $gl, $method);
        if (count($opts) === 1) {
            $code = (string)$opts[0]['account_code'];
        } else {
            jarvis_pay_fail('receipt_account_needed', $opts
                ? "More than one account fits $method: send receipt_account_code, one of the options. Nothing was changed."
                : "saifsys has no active cash/bank account for $method. Nothing was changed.", 409,
                ['options' => array_map(static fn($o) => ['account_code' => $o['account_code'], 'account_name' => $o['account_name']], $opts)]);
        }
    }
    $check = ars_resolve_receipt_account($conn, $gl, $method, $code);
    if (!$check['success']) {
        jarvis_pay_fail('bad_receipt_account', (string)$check['error'], 409);
    }
    return [
        'amount' => $amount, 'method' => $method, 'date' => $date,
        'reference' => trim((string)($in['reference_number'] ?? '')),
        'notes' => trim((string)($in['notes'] ?? '')),
        'account_code' => (string)$check['account_code'],
        'account_name' => (string)($check['account']['account_name'] ?? ''),
    ];
}

/** The receipt in the body, written to a temp file in the shape a browser upload has: null when none was sent. */
function jarvis_pay_receipt(array $in): ?array
{
    $r = $in['receipt'] ?? null;
    if (!is_array($r) || trim((string)($r['data_base64'] ?? '')) === '') {
        return null;
    }
    $bin = base64_decode((string)$r['data_base64'], true);
    if ($bin === false || $bin === '') {
        jarvis_pay_fail('bad_receipt', 'receipt.data_base64 is not valid base64.');
    }
    if (strlen($bin) > 10 * 1024 * 1024) {
        jarvis_pay_fail('bad_receipt', 'The receipt file is over 10 MB.');
    }
    $name = preg_replace('/[^\w.\- ()]+/u', '_', (string)($r['file_name'] ?? 'receipt')) ?: 'receipt';
    if (!preg_match('/\.[A-Za-z0-9]{2,5}$/', $name)) {
        $name .= '.jpg';
    }
    if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ars_booking_attachment_allowed_extensions(), true)) {
        jarvis_pay_fail('bad_receipt', 'That file type is not allowed for a receipt (use a photo or PDF). Nothing was recorded.');
    }
    $tmp = tempnam(sys_get_temp_dir(), 'jrc');
    file_put_contents($tmp, $bin);
    return ['name' => $name, 'tmp_name' => $tmp, 'size' => strlen($bin), 'error' => UPLOAD_ERR_OK, 'jarvis' => true];
}

function jarvis_pay_summary(array $b, array $p, array $bal): array
{
    return [
        'booking_id' => (int)$b['id'], 'booking_number' => $b['booking_number'], 'status' => $b['status'],
        'amount' => $p['amount'], 'payment_method' => $p['method'], 'payment_date' => $p['date'],
        'receipt_account' => trim($p['account_code'] . ' ' . $p['account_name']),
        'stay_total' => $bal['total'], 'received_before' => $bal['received'],
        'balance_before' => $bal['balance'], 'balance_after' => round($bal['balance'] - $p['amount'], 2),
    ];
}

if ($action === 'quote') {
    $b = jarvis_pay_booking($conn, $in);
    $p = jarvis_pay_input($conn, $in, $b);
    $rc = jarvis_pay_receipt($in);
    if ($rc) {
        @unlink($rc['tmp_name']);
    }
    jarvis_api_send(['ok' => true, 'quote' => jarvis_pay_summary($b, $p, jarvis_pay_balance($conn, $b)) + ['receipt' => $rc ? $rc['name'] : null]]);
}

// ---------- record ----------
ars_ensure_payment_total_column($conn);
$requestId = preg_replace('/[^A-Za-z0-9:_-]/', '', mb_substr((string)($in['request_id'] ?? ''), 0, 80));
$tag = $requestId !== '' ? "[Reem request $requestId]" : '';

$receiptFile = jarvis_pay_receipt($in);

$conn->beginTransaction();
try {
    $b = jarvis_pay_booking($conn, $in, true); // the booking is locked: two approvals at once wait their turn
    $bookingId = (int)$b['id'];
    $cid = (int)$b['company_id'];

    // Already recorded (the answer was lost on the way back and Reem asks again): say so, record nothing.
    if ($tag !== '') {
        $dup = $conn->prepare('SELECT id, amount FROM ars_booking_payments WHERE booking_id = ? AND notes LIKE ? LIMIT 1');
        $dup->execute([$bookingId, '%' . $tag . '%']);
        if ($row = $dup->fetch(PDO::FETCH_ASSOC)) {
            $conn->rollBack();
            if ($receiptFile) {
                @unlink($receiptFile['tmp_name']);
            }
            jarvis_api_send(['ok' => true, 'recorded' => ['already_done' => true, 'payment_id' => (int)$row['id'], 'amount' => (float)$row['amount']]]);
        }
    }

    $p = jarvis_pay_input($conn, $in, $b);
    $bal = jarvis_pay_balance($conn, $b);
    if (isset($in['expected_balance']) && abs(round((float)$in['expected_balance'], 2) - $bal['balance']) > 0.004) {
        jarvis_pay_fail('balance_changed', 'The balance changed since it was approved. Nothing was recorded.', 409,
            ['quote' => jarvis_pay_summary($b, $p, $bal)]);
    }

    $notes = trim($p['notes'] . ($tag !== '' ? ' ' . $tag : '') . ' (through Reem)');
    $conn->prepare("
        INSERT INTO ars_booking_payments
            (booking_id, company_id, amount, total_amount, payment_method, receipt_account_code, payment_date, reference_number, payment_link_url, payment_link_status, notes, recorded_by)
        VALUES (?, ?, ?, NULL, ?, ?, ?, ?, NULL, NULL, ?, ?)
    ")->execute([$bookingId, $cid, $p['amount'], $p['method'], $p['account_code'], $p['date'], $p['reference'] ?: null, $notes, (int)$actorId]);
    $paymentId = (int)$conn->lastInsertId();

    $pm = $conn->prepare('SELECT * FROM ars_booking_payments WHERE id = ? AND company_id = ?');
    $pm->execute([$paymentId, $cid]);
    $pmRow = $pm->fetch(PDO::FETCH_ASSOC);
    $journal = ars_post_payment_journal($conn, $pmRow, $b, (int)$actorId);
    if (empty($journal['success'])) {
        throw new RuntimeException('Payment journal failed: ' . ($journal['error'] ?? 'Unknown error'));
    }

    ars_recalc_booking_totals($conn, $bookingId);
    $fresh = $conn->prepare('SELECT * FROM ars_bookings WHERE id = ? AND company_id = ?');
    $fresh->execute([$bookingId, $cid]);
    $b = $fresh->fetch(PDO::FETCH_ASSOC) ?: $b;
    ars_booking_engage_financial_lock($conn, $b, 'Payment recorded', (int)$actorId);
    $conn->commit();
} catch (Throwable $e) {
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }
    if ($receiptFile) {
        @unlink($receiptFile['tmp_name']);
    }
    jarvis_pay_fail('record_failed', 'The payment was not recorded: ' . $e->getMessage(), 500);
}

// After the commit, as the page does: a failure here never undoes a recorded payment.
try {
    AuditService::logEvent([
        'action' => 'receipt_created', 'module' => 'ars', 'company_id' => $cid,
        'object_type' => 'ars_bookings', 'object_id' => (string)$bookingId,
        'object_ref' => (string)($b['booking_number'] ?? ('Booking #' . $bookingId)),
        'summary' => 'Recorded payment of ' . number_format($p['amount'], 2) . ' for booking ' . ($b['booking_number'] ?? ('#' . $bookingId)) . ' (through Reem)',
        'user_id' => (int)$actorId, 'source' => 'user', 'success' => true,
        'new_data' => ['amount' => $p['amount'], 'payment_method' => $p['method']],
    ]);
    ars_booking_activity_log($conn, [
        'company_id' => $cid, 'booking_id' => $bookingId, 'booking_number' => $b['booking_number'] ?? null,
        'event_category' => 'payment', 'event_type' => 'payment_received', 'title' => 'Payment received (through Reem)',
        'new_value' => number_format($p['amount'], 2, '.', ''),
        'related_entity_type' => 'ars_booking_payment', 'related_entity_id' => $paymentId,
        'related_journal_id' => $journal['journal_id'] ?? null, 'created_by' => (int)$actorId,
    ]);
    ars_guest_notification_create($conn, [
        'company_id' => $cid, 'guest_id' => (int)$b['guest_id'], 'booking_id' => $bookingId, 'payment_id' => $paymentId,
        'event_type' => 'payment_succeeded', 'title' => 'Payment received',
        'message' => 'We received your payment for booking ' . (string)($b['booking_number'] ?? ('#' . $bookingId)) . '.',
        'cta_route' => '/guest/bookings/' . $bookingId,
    ]);
} catch (Throwable $ignored) {
}

// The receipt file, after the payment stands: a refused file never undoes it.
$receiptOut = null;
if ($receiptFile) {
    try {
        $up = ars_booking_attachment_upload($conn, $cid, $bookingId, $receiptFile, (int)$actorId, 'payment_receipt', $paymentId);
        $receiptOut = ['saved' => (bool)$up['success'], 'error' => $up['error'] ?? null, 'attachment_id' => $up['attachment']['id'] ?? null];
    } catch (Throwable $e) {
        $receiptOut = ['saved' => false, 'error' => $e->getMessage(), 'attachment_id' => null];
    }
    @unlink($receiptFile['tmp_name']);
}

$after = jarvis_pay_balance($conn, $b);
jarvis_api_send(['ok' => true, 'recorded' => [
    'already_done' => false, 'payment_id' => $paymentId, 'booking_number' => $b['booking_number'],
    'amount' => $p['amount'], 'balance_before' => $bal['balance'], 'balance_after' => $after['balance'],
    'payment_status' => $b['payment_status'] ?? null, 'journal_id' => $journal['journal_id'] ?? null,
    'receipt' => $receiptOut,
]]);

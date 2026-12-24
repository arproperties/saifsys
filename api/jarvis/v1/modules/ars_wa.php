<?php
/**
 * Jarvis API v1 — what a guest on WhatsApp may reach through Reem's WhatsApp agent.
 *
 * Loaded only by ../act.php for as_agent = whatsapp. Every action is for the guest on the sender's WhatsApp
 * number (wa_phone, as Meta reported it, never a number the message gives): only their own bookings.
 *
 *   my_bookings      their bookings: number, unit, dates, status, total, paid, balance; and payments still waiting.
 *   submit_payment   a payment they say they made, with the receipt, filed as WAITING for an admin's check
 *                    (ARS → WhatsApp payments). Nothing is recorded in the books here.
 *                    Body: booking_number, amount, payment_method (bank_transfer | cash | card | online | cheque),
 *                    reference_number, note, request_id (the same id never files twice), receipt {file_name, data_base64}.
 */

declare(strict_types=1);

if (!defined('JARVIS_ACT')) {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__, 4) . '/modules/ars/includes/ars_wa_payments.php';

$cid = (int)($conn->query("SELECT id FROM companies WHERE code = 'ARS' AND is_active = 1 LIMIT 1")->fetchColumn() ?: 0);
if ($cid === 0) {
    jarvis_api_error('no_ars_company', 'No active company with code ARS.', 500);
}
$digits = preg_replace('/\D+/', '', (string)($in['wa_phone'] ?? ''));
if (strlen($digits) < 8 || strlen($digits) > 15) {
    jarvis_api_error('no_wa_phone', 'The sender\'s WhatsApp number is missing.', 400);
}
ars_wa_payments_ensure($conn);

if ($action === 'my_bookings') {
    $out = [];
    foreach (ars_wa_bookings_for_phone($conn, $cid, $digits) as $b) {
        $bal = ars_wa_balance($conn, $b);
        $out[] = [
            'booking_number' => $b['booking_number'], 'status' => $b['status'],
            'unit' => $b['unit_number'], 'building' => $b['building_name'],
            'check_in' => $b['check_in'], 'check_out' => $b['check_out'], 'nights' => (int)$b['nights'],
            'total' => $bal['total'], 'paid' => $bal['received'], 'balance' => $bal['balance'],
        ];
    }
    $w = $conn->prepare("SELECT booking_number, amount, payment_method, created_at FROM ars_wa_payments WHERE company_id = ? AND wa_phone = ? AND status = 'waiting' ORDER BY id");
    $w->execute([$cid, $digits]);
    jarvis_api_send(['ok' => true, 'bookings' => $out, 'payments_waiting_for_check' => $w->fetchAll(PDO::FETCH_ASSOC)]);
}

if ($action === 'submit_payment') {
    $number = trim((string)($in['booking_number'] ?? ''));
    $mine = array_values(array_filter(ars_wa_bookings_for_phone($conn, $cid, $digits), fn($b) => $b['booking_number'] === $number));
    if (!$mine) {
        jarvis_api_error('not_your_booking', 'There is no booking ' . ($number ?: '(none given)') . ' on this WhatsApp number.', 404);
    }
    $b = $mine[0];
    $amount = round((float)($in['amount'] ?? 0), 2);
    if ($amount <= 0) {
        jarvis_api_error('bad_amount', 'The amount must be more than zero.', 400);
    }
    $bal = ars_wa_balance($conn, $b);
    if ($amount - $bal['balance'] > 0.004) {
        jarvis_api_error('more_than_balance', 'That is more than the balance of AED ' . number_format($bal['balance'], 2) . ' on this booking. Nothing was filed.', 409, ['balance' => $bal['balance']]);
    }
    $method = (string)($in['payment_method'] ?? 'bank_transfer');
    if (!in_array($method, ARS_WA_PAY_METHODS, true)) {
        jarvis_api_error('bad_method', 'payment_method must be one of ' . implode(', ', ARS_WA_PAY_METHODS) . '.', 400);
    }
    $r = $in['receipt'] ?? null;
    $bin = is_array($r) ? base64_decode((string)($r['data_base64'] ?? ''), true) : false;
    if ($bin === false || $bin === '') {
        jarvis_api_error('no_receipt', 'A photo or PDF of the receipt is needed. Nothing was filed.', 400);
    }
    if (strlen($bin) > 10 * 1024 * 1024) {
        jarvis_api_error('bad_receipt', 'The receipt file is over 10 MB.', 400);
    }
    $requestId = preg_replace('/[^A-Za-z0-9:._-]/', '', mb_substr((string)($in['request_id'] ?? ''), 0, 80)) ?: null;
    if ($requestId) {
        $dup = $conn->prepare('SELECT id, status FROM ars_wa_payments WHERE request_id = ?');
        $dup->execute([$requestId]);
        if ($row = $dup->fetch(PDO::FETCH_ASSOC)) {
            jarvis_api_send(['ok' => true, 'filed' => ['already_done' => true, 'id' => (int)$row['id'], 'status' => $row['status']]]);
        }
    }

    // The receipt goes on the booking now, as a receipt with no payment yet: the admin opens it from the waiting list.
    $name = preg_replace('/[^\w.\- ()]+/u', '_', (string)($r['file_name'] ?? 'receipt')) ?: 'receipt';
    if (!preg_match('/\.[A-Za-z0-9]{2,5}$/', $name)) {
        $name .= '.jpg';
    }
    $tmp = tempnam(sys_get_temp_dir(), 'jwa');
    file_put_contents($tmp, $bin);
    $up = ars_booking_attachment_upload($conn, $cid, (int)$b['id'], ['name' => $name, 'tmp_name' => $tmp, 'size' => strlen($bin), 'error' => UPLOAD_ERR_OK, 'jarvis' => true], null, 'payment_receipt', null);
    @unlink($tmp);
    if (empty($up['success'])) {
        jarvis_api_error('bad_receipt', 'The receipt could not be kept: ' . ($up['error'] ?? 'unknown') . ' Nothing was filed.', 400);
    }
    $conn->prepare('INSERT INTO ars_wa_payments (company_id, booking_id, booking_number, guest_id, wa_phone, amount, payment_method, reference_number, guest_note, attachment_id, request_id)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
        $cid, (int)$b['id'], $b['booking_number'], (int)$b['guest_id'], $digits, $amount, $method,
        mb_substr(trim((string)($in['reference_number'] ?? '')), 0, 120) ?: null,
        mb_substr(trim((string)($in['note'] ?? '')), 0, 500) ?: null,
        (int)($up['attachment']['id'] ?? 0) ?: null, $requestId,
    ]);
    $id = (int)$conn->lastInsertId();
    try {
        ars_booking_activity_log($conn, [
            'company_id' => $cid, 'booking_id' => (int)$b['id'], 'booking_number' => $b['booking_number'],
            'event_category' => 'payment', 'event_type' => 'payment_waiting_check',
            'title' => 'Payment of AED ' . number_format($amount, 2) . ' sent on WhatsApp, waiting for check (Reem WhatsApp Agent)',
            'new_value' => number_format($amount, 2, '.', ''), 'created_by' => null,
        ]);
    } catch (Throwable $ignored) {
    }
    jarvis_api_send(['ok' => true, 'filed' => ['already_done' => false, 'id' => $id, 'status' => 'waiting', 'booking_number' => $b['booking_number'], 'amount' => $amount,
        'note' => 'Waiting for an admin to check it. The balance does not change until then.']]);
}

jarvis_api_error('not_found', 'Unknown action. Try my_bookings or submit_payment.', 404);

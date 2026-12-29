<?php
/**
 * API: ARS messages from the WhatsApp group, sent by WA Observer ("Send to apps"). One door, one key.
 *
 * Key: WA_ARS_KEY in includes/config.php, sent as `Authorization: Bearer <key>` or `X-WA-Key: <key>`.
 * Empty or missing = 503, so uploading this file without configuring it changes nothing.
 *
 *   POST JSON            {"message": "NEW BOOKING:\n..."}
 *   POST multipart form  message=<text>, and the files (receipt photos / PDFs) in any file field
 *
 * The first line of the message decides what happens (the message is sent exactly as written):
 *   NEW BOOKING:      -> whatsapp_booking.php   checks it and files it, waiting for an admin's Confirm (then it is booked)
 *   PAYMENT RECEIVED: -> whatsapp_payment.php   files the payment, waiting for an admin's check
 *                                               (ARS -> WhatsApp payments); nothing is in the books yet
 *   anything else     -> {"ok": true, "skipped": "..."}  (not an error: it is just group chat)
 *
 * Every answer carries "type": "booking" | "payment". "booking": null / "payment": null with
 * "duplicate_of" means it was already done and nothing new was made.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../includes/db_connect.php';

define('WA_ARS_ROUTED', true);
$GLOBALS['wa_ars_type'] = null;

function wa_ars_send(array $body, int $code = 200): void
{
    if ($GLOBALS['wa_ars_type'] !== null) {
        $body = ['type' => $GLOBALS['wa_ars_type']] + $body;
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function wa_ars_refuse(array $why): void
{
    $why = array_values(array_unique($why));
    $what = $GLOBALS['wa_ars_type'] === 'payment' ? 'Payment not filed: ' : 'Not booked: ';
    wa_ars_send(['ok' => false, 'error' => $what . implode(' ', $why), 'reasons' => $why], 422);
}

$secret = defined('WA_ARS_KEY') ? (string)WA_ARS_KEY : '';
if ($secret === '') {
    wa_ars_send(['ok' => false, 'error' => 'WA_ARS_KEY is not set on this server.'], 503);
}
$given = (string)($_SERVER['HTTP_X_WA_KEY'] ?? '');
if ($given === '') {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (stripos($auth, 'Bearer ') === 0) {
        $given = trim(substr($auth, 7));
    }
}
if ($given === '' || !hash_equals($secret, $given)) {
    wa_ars_send(['ok' => false, 'error' => 'Not authorised.'], 401);
}
if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
    wa_ars_send(['ok' => false, 'error' => 'POST only.'], 405);
}

// The message, and any files, from a JSON body or a multipart form.
$files = [];
if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/') === 0) {
    $text = trim((string)($_POST['message'] ?? ''));
    foreach ($_FILES as $f) {
        if (is_array($f['name'] ?? null)) {
            foreach ($f['name'] as $i => $n) {
                $files[] = ['name' => (string)$n, 'tmp_name' => (string)$f['tmp_name'][$i], 'size' => (int)$f['size'][$i], 'error' => (int)$f['error'][$i]];
            }
        } elseif (isset($f['name'])) {
            $files[] = ['name' => (string)$f['name'], 'tmp_name' => (string)$f['tmp_name'], 'size' => (int)$f['size'], 'error' => (int)$f['error']];
        }
    }
} else {
    $in = json_decode((string)file_get_contents('php://input'), true);
    $text = is_array($in) ? trim((string)($in['message'] ?? '')) : '';
}
if ($text === '') {
    wa_ars_send(['ok' => false, 'error' => 'Send the message text as {"message": "NEW BOOKING: ..."} or {"message": "PAYMENT RECEIVED: ..."}.'], 400);
}
$files = array_slice($files, 0, 10);
// The same Idempotency-Key never files twice (WA Observer sends one per record).
$requestId = preg_replace('/[^A-Za-z0-9:._-]/', '', mb_substr((string)($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''), 0, 80)) ?: null;

if (preg_match('/^\s*new\s+booking\s*:/i', $text)) {
    $GLOBALS['wa_ars_type'] = 'booking';
    require __DIR__ . '/whatsapp_booking.php';
} elseif (preg_match('/^\s*payment\s+received\s*:/i', $text)) {
    $GLOBALS['wa_ars_type'] = 'payment';
    require __DIR__ . '/whatsapp_payment.php';
} else {
    wa_ars_send(['ok' => true, 'skipped' => 'Not a NEW BOOKING or PAYMENT RECEIVED message.']);
}

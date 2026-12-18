<?php
/**
 * ARS Assist on WhatsApp: the door Reem (which owns Meta's webhook) forwards each inbound message to.
 * POST JSON {"phone":"9715...","text":"...","reply_id":"c0","wa_id":"wamid...","return_only":true} with header X-Rent-Secret.
 * No sign-in page: the shared secret is the key. Answers {"handled":bool,"out":[replies],...}; with return_only (what Reem sends)
 * saifsys only works the replies out and Reem puts them on WhatsApp with the token it holds.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/includes/ars_assist_rent_wa.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

$secret = arw_setting('ARS_RENT_WA_SECRET');
$sent = (string)($_SERVER['HTTP_X_RENT_SECRET'] ?? '');
if ($secret === '' || $sent === '' || !hash_equals($secret, $sent)) {
    http_response_code(403);
    echo json_encode(['error' => 'forbidden']);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'post only']);
    exit;
}

$in = json_decode((string)file_get_contents('php://input'), true);
$phone = preg_replace('/\D/', '', (string)($in['phone'] ?? ''));
$text = (string)($in['text'] ?? '');
if (strlen($phone) < 8 || $text === '') {
    echo json_encode(['handled' => false, 'sent' => 0, 'out' => []]);
    exit;
}

arw_ensure_tables($conn);
$waId = mb_substr((string)($in['wa_id'] ?? ''), 0, 120);
if ($waId !== '') { // Meta can post the same message twice: answer it once
    $dup = $conn->prepare("INSERT IGNORE INTO ars_rent_wa_log (phone, direction, wa_id, body, status) VALUES (?, 'in', ?, ?, 'in')");
    $dup->execute([$phone, $waId, mb_substr($text, 0, 4000)]);
    if ($dup->rowCount() === 0) {
        echo json_encode(['handled' => false, 'sent' => 0, 'duplicate' => true, 'out' => []]);
        exit;
    }
} else {
    $conn->prepare("INSERT INTO ars_rent_wa_log (phone, direction, body, status) VALUES (?, 'in', ?, 'in')")->execute([$phone, mb_substr($text, 0, 4000)]);
}

try {
    $r = ars_rent_wa_handle($conn, $phone, $text, (string)($in['reply_id'] ?? ''));
    $returnOnly = !empty($in['return_only']);
    $n = 0;
    if ($r['handled'] && $returnOnly) {
        $conn->prepare("INSERT INTO ars_rent_wa_log (phone, direction, body, status) VALUES (?, 'out', ?, 'returned')")
            ->execute([$phone, mb_substr(json_encode($r['out'], JSON_UNESCAPED_UNICODE), 0, 4000)]);
    } elseif ($r['handled']) {
        $n = ars_rent_wa_send($conn, $phone, $r['out']);
    }
    echo json_encode(['handled' => $r['handled'], 'sent' => $n, 'out' => $r['handled'] ? $r['out'] : []]);
} catch (Throwable $e) {
    error_log('[ars rent wa] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'server']);
}

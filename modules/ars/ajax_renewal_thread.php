<?php
/**
 * ARS → Renewals by Gmail: the Gmail conversation of one booking, as HTML for the "Show thread" panel. Read-only.
 */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/includes/ars_helpers.php';
require_once __DIR__ . '/includes/ars_gmail.php';

$cid = arsPageAuth($conn);
header('Content-Type: text/html; charset=UTF-8');
try {
    $st = $conn->prepare('SELECT thread_id FROM ars_renewal_case WHERE booking_id = ? AND company_id = ?');
    $st->execute([(int)($_GET['booking_id'] ?? 0), $cid]);
    $thread = (string)$st->fetchColumn();
    if ($thread === '') {
        throw new RuntimeException('No Gmail conversation is saved for this tenant. Use "Sync from Gmail".');
    }
    if (!agm_can_read()) {
        throw new RuntimeException('Gmail read access is missing: connect Gmail again.');
    }
    foreach (agm_thread_messages($thread) as $m) {
        $mine = stripos($m['from'], AGM_FROM) !== false;
        echo '<div class="mb-2 p-2 rounded border ' . ($mine ? 'bg-white' : 'bg-info bg-opacity-10') . '">'
            . '<div class="small text-muted">' . ($mine ? 'ARS' : htmlspecialchars($m['from'], ENT_QUOTES, 'UTF-8')) . ' · ' . date('D j M Y, H:i', $m['at']) . '</div>'
            . '<div>' . nl2br(htmlspecialchars($m['text'] !== '' ? $m['text'] : '(no text)', ENT_QUOTES, 'UTF-8')) . '</div></div>';
    }
} catch (Throwable $e) {
    echo '<div class="text-danger small">' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</div>';
}

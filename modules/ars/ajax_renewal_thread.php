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
require_once __DIR__ . '/includes/ars_renewal_flow.php';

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
    $bookingId = (int)($_GET['booking_id'] ?? 0);
    $msgs = agm_thread_messages($thread);
    foreach ($msgs as $m) {
        $mine = stripos($m['from'], AGM_FROM) !== false;
        echo '<div class="mb-2 p-2 rounded border ' . ($mine ? 'bg-white' : 'bg-info bg-opacity-10') . '">'
            . '<div class="small text-muted">' . ($mine ? 'ARS' : htmlspecialchars($m['from'], ENT_QUOTES, 'UTF-8')) . ' · ' . date('D j M Y, H:i', $m['at']) . '</div>'
            . '<div>' . nl2br(htmlspecialchars($m['text'] !== '' ? $m['text'] : '(no text)', ENT_QUOTES, 'UTF-8')) . '</div></div>';
    }
    // Reem reads the latest guest reply and suggests an answer. It only suggests: nothing is sent from Reem or from here.
    try {
        $rd = arf_read_reply($conn, $cid, (int)current_user_id(), $bookingId, $msgs);
        if ($rd) {
            echo '<div class="p-2 rounded border border-primary-subtle bg-primary bg-opacity-10 mt-2"><div class="small fw-semibold mb-1">Reem\'s reading ' . arf_intent_badge($rd['intent']) . '</div>'
                . '<div class="small mb-1">' . htmlspecialchars($rd['summary'], ENT_QUOTES, 'UTF-8')
                . ($rd['new_end'] ? ' <span class="text-muted">(until ' . htmlspecialchars($rd['new_end'], ENT_QUOTES, 'UTF-8') . ')</span>' : '') . '</div>';
            if ($rd['suggestion'] !== '') {
                echo '<textarea class="form-control form-control-sm" rows="6" readonly>' . htmlspecialchars($rd['suggestion'], ENT_QUOTES, 'UTF-8') . '</textarea>'
                    . '<div class="d-flex justify-content-between align-items-center mt-1"><span class="small text-muted">A suggestion only. Nothing has been sent. Reply in Gmail, or use the buttons below.</span>'
                    . '<button type="button" class="btn btn-sm btn-outline-primary" onclick="var t=this.closest(\'div.border\').querySelector(\'textarea\');navigator.clipboard.writeText(t.value);this.textContent=\'Copied\'">Copy</button></div>';
            }
            echo '</div>';
        }
    } catch (Throwable $e) {
        echo '<div class="small text-muted mt-2">Reem could not read this reply: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</div>';
    }
} catch (Throwable $e) {
    echo '<div class="text-danger small">' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</div>';
}

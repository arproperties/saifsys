<?php
/**
 * ARS → Gmail: "Connect Gmail". ?connect=1 sends the person to Google's Allow page; Google comes back here with ?code=.
 */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/includes/ars_helpers.php';
require_once __DIR__ . '/includes/ars_gmail.php';

arsPageAuth($conn);
$back = 'renewal_cases.php';

try {
    if (isset($_GET['connect'])) {
        $_SESSION['agm_state'] = bin2hex(random_bytes(16));
        header('Location: ' . agm_auth_url($_SESSION['agm_state']));
        exit;
    }
    if (!empty($_GET['error'])) {
        throw new RuntimeException('Google: ' . $_GET['error']);
    }
    if (empty($_GET['code']) || empty($_GET['state']) || !hash_equals((string)($_SESSION['agm_state'] ?? ''), (string)$_GET['state'])) {
        throw new RuntimeException('This page is only for the return from Google. Start from "Connect Gmail".');
    }
    unset($_SESSION['agm_state']);
    agm_exchange_code((string)$_GET['code']);
    header('Location: ' . $back . '?msg=connected');
} catch (Throwable $e) {
    header('Location: ' . $back . '?err=' . urlencode($e->getMessage()));
}
exit;

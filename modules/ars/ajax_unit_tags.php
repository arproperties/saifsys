<?php
/**
 * Saves the Airbnb / DET permit tags of the units, from the calendar's "Choose units" window.
 * Only the ARS core (office) team; company-scoped; CSRF checked.
 */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/includes/ars_helpers.php';
require_once __DIR__ . '/includes/ars_permissions.php';
require_once __DIR__ . '/includes/ars_unit_tags.php';

header('Content-Type: application/json');
$arsCompanyId = arsPageAuth($conn);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'POST only']);
    exit;
}
ars_ajax_csrf_verify();
if (!ars_user_has_core($conn)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Only the ARS office team can change this.']);
    exit;
}

try {
    $rows = json_decode((string)($_POST['units'] ?? ''), true);
    if (!is_array($rows)) {
        throw new RuntimeException('Nothing to save.');
    }
    $allowed = array_map(static function ($u) {
        return (int)$u['id'];
    }, ars_fetch_short_term_units($conn, $arsCompanyId));
    $clean = [];
    foreach ($rows as $r) {
        if (is_array($r) && isset($r['id'])) {
            $clean[(int)$r['id']] = ['airbnb' => !empty($r['airbnb']), 'det' => !empty($r['det']), 'permit_no' => (string)($r['permit_no'] ?? '')];
        }
    }
    $n = ars_unit_tags_save($conn, $arsCompanyId, $allowed, $clean, function_exists('current_user_id') ? current_user_id() : null);
    echo json_encode(['success' => true, 'saved' => $n]);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

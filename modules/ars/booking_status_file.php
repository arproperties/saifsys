<?php
/** Serves a file attached to a booking's status line to signed-in ARS staff (the folder itself is closed to the web). */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/includes/ars_helpers.php';
require_once __DIR__ . '/includes/ars_booking_status_files.php';

$arsCompanyId = arsPageAuth($conn);
$f = ars_bsf_resolve($conn, $arsCompanyId, (int)($_GET['id'] ?? 0));
if (!$f) {
    http_response_code(404);
    echo 'File not found';
    exit;
}
$inline = ars_guest_attachment_inline_ok($f['name']) && ($_GET['disposition'] ?? '') !== 'attachment';
header('Content-Type: ' . ars_guest_attachment_serve_mime($f['name']));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . str_replace('"', '', $f['name']) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header('Content-Length: ' . (string)filesize($f['path']));
readfile($f['path']);
exit;

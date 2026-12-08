<?php
/**
 * Serve a unit document to signed-in ARS staff.
 *
 * The files sit in a folder the web server refuses to serve; they are only read
 * through this page, after the session, company and unit checks. Content-Type
 * comes from an extension whitelist, never from the stored mime.
 */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/includes/ars_helpers.php';
require_once __DIR__ . '/includes/ars_permissions.php';
require_once __DIR__ . '/includes/ars_unit_attachments.php';

$arsCompanyId = arsPageAuth($conn);
$unitId = (int)($_GET['unit_id'] ?? 0);
$attachmentId = (int)($_GET['attachment_id'] ?? 0);
$forceDownload = ($_GET['disposition'] ?? '') === 'attachment';

if ($unitId <= 0 || $attachmentId <= 0) {
    http_response_code(400);
    echo 'Missing unit_id or attachment_id';
    exit;
}

try {
    ars_assert_unit_usable_for_ars($conn, $unitId, $arsCompanyId);
} catch (Throwable $e) {
    http_response_code(404);
    echo 'Unit not found';
    exit;
}

$res = ars_unit_attachment_resolve($conn, $arsCompanyId, $unitId, $attachmentId);
if (!$res['success']) {
    http_response_code(404);
    echo htmlspecialchars((string)($res['error'] ?? 'Not found'), ENT_QUOTES, 'UTF-8');
    exit;
}

$filename = (string)$res['filename'];
$inline = !$forceDownload && ars_guest_attachment_inline_ok($filename);

header('Content-Type: ' . $res['mime']);
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment')
    . '; filename="' . str_replace('"', '', $filename) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header('Content-Length: ' . (string)filesize((string)$res['path']));
readfile((string)$res['path']);
exit;

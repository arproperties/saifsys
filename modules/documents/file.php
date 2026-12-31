<?php
/**
 * Documents — open or download one file, whichever store it is in.
 * Login + role tick + company check; the file must sit inside uploads/; the
 * Content-Type comes from our own extension list (anything else is a download).
 */
require_once __DIR__ . '/includes/docs_helper.php';
docs_require_access($conn);

$src = (string)($_GET['src'] ?? '');
$id = (int)($_GET['id'] ?? 0);
$mode = ($_GET['mode'] ?? 'view') === 'download' ? 'download' : 'view';

$f = docs_find_file($conn, $src, $id);
if (!$f) {
    http_response_code(404);
    exit('Document not found.');
}
if (!$f['path']) {
    http_response_code(404);
    exit('This document has no file on the server (' . h($f['name']) . ').');
}

$mime = docs_inline_mime($f['path']);
if ($mime === null) {
    $mode = 'download';
    $mime = 'application/octet-stream';
}

while (ob_get_level() > 0) ob_end_clean();

$name = $f['name'];
$ascii = preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
header('Content-Type: ' . $mime);
header('Content-Disposition: ' . ($mode === 'download' ? 'attachment' : 'inline') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
header('Content-Length: ' . filesize($f['path']));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=0, must-revalidate');
readfile($f['path']);
exit;

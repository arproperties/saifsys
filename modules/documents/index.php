<?php
/**
 * Documents: the launcher tile.
 *
 * Documents is its own small app on its own subdomain (~/Sites/documents-app,
 * docs.saifholdinggroup.com), so no saifsys styles reach it. This page checks the
 * person is signed in here and has the role tick, then sends them there with a signed
 * pass that works once, for one minute. The app has no passwords of its own; it reads
 * this database and the files in uploads/ directly.
 */
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/db_connect.php';
require_once dirname(__DIR__, 2) . '/includes/module_access.php';
require_once dirname(__DIR__, 2) . '/includes/rbac_department.php';

require_login();
require_department_access(MODULE_DOCUMENTS, DEPT_DOCUMENTS, $conn);

// DOCS_APP_URL and DOCS_APP_SSO_KEY (the same key as SSO_KEY in the app). Not in git.
if (is_file(__DIR__ . '/app_link.php')) require __DIR__ . '/app_link.php';
if (!defined('DOCS_APP_URL') || !defined('DOCS_APP_SSO_KEY') || strlen(DOCS_APP_SSO_KEY) < 32) {
    http_response_code(503);
    exit('The Documents app is not linked yet: modules/documents/app_link.php is missing.');
}

// Optional page to open there, e.g. ?to=index.php?state=expired
$to = (string)($_GET['to'] ?? '');
if (!preg_match('/^[a-z]+\.php(\?[A-Za-z0-9_=&%.-]*)?$/', $to)) $to = '';

$payload = ['u' => (int)current_user_id(), 'n' => bin2hex(random_bytes(16)), 'e' => time() + 60];
if ($to !== '') $payload['to'] = $to;
$b64 = fn(string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$body = $b64(json_encode($payload));
$pass = $body . '.' . $b64(hash_hmac('sha256', $body, DOCS_APP_SSO_KEY, true));

header('Cache-Control: no-store');
header('Location: ' . rtrim(DOCS_APP_URL, '/') . '/sso.php?t=' . $pass);
exit;

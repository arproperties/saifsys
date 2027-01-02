<?php
/**
 * Daily Work Schedule: the launcher tile.
 *
 * The schedule is its own small app on its own subdomain (~/Sites/work-schedule,
 * schedule.saifholdinggroup.com), so no saifsys styles reach it. This page checks the
 * person is signed in here and has the role tick, then sends them there with a signed
 * pass that works once, for one minute. The app has no passwords of its own.
 */
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/db_connect.php';
require_once dirname(__DIR__, 2) . '/includes/module_access.php';
require_once dirname(__DIR__, 2) . '/includes/rbac_department.php';

require_login();
require_department_access(MODULE_WORK_SCHEDULE, DEPT_WORK_SCHEDULE, $conn);

// WS_APP_URL and WS_APP_SSO_KEY (the same key as SSO_KEY in the app). Not in git.
if (is_file(__DIR__ . '/app_link.php')) require __DIR__ . '/app_link.php';
if (!defined('WS_APP_URL') || !defined('WS_APP_SSO_KEY') || strlen(WS_APP_SSO_KEY) < 32) {
    http_response_code(503);
    exit('The Work Schedule app is not linked yet: modules/work_schedule/app_link.php is missing.');
}

// Optional page to open there, e.g. ?to=day.php?date=2027-01-02
$to = (string)($_GET['to'] ?? '');
if (!preg_match('/^[a-z]+\.php(\?[A-Za-z0-9_=&%.-]*)?$/', $to)) $to = '';

$payload = ['u' => (int)current_user_id(), 'n' => bin2hex(random_bytes(16)), 'e' => time() + 60];
if ($to !== '') $payload['to'] = $to;
$b64 = fn(string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$body = $b64(json_encode($payload));
$pass = $body . '.' . $b64(hash_hmac('sha256', $body, WS_APP_SSO_KEY, true));

header('Cache-Control: no-store');
header('Location: ' . rtrim(WS_APP_URL, '/') . '/sso.php?t=' . $pass);
exit;

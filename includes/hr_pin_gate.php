<?php
/**
 * HR PIN gate — one shared office PIN that opens the HR module.
 *
 * Rules (decided with the user, 2026-12-29):
 *  - One shared PIN for office staff. The Owner sets or changes it on
 *    hr_pin_settings.php. Until a PIN is set the gate is OFF, so deploying this
 *    changes nothing until the Owner switches it on.
 *  - The PIN is asked every time HR is opened from outside HR (launcher,
 *    another module, a bookmark, a typed address). Moving between HR pages
 *    does not ask again.
 *  - Everybody is asked, the Owner included.
 *  - Field staff opening their OWN profile or payslip (hr/employee_view.php,
 *    hr/payslip.php, which already force them to their own record) are not
 *    asked: they do not have the PIN and must still see their payslip.
 *  - 5 wrong tries lock that user out for 15 minutes.
 *
 * Called once per request from includes/auth.php. Only hr/*.php pages that
 * load auth.php are affected; the old hr/fleet_* redirects are not.
 */

const HR_PIN_SETTING_KEY   = 'hr_pin_hash';
const HR_PIN_MAX_FAILS     = 5;
const HR_PIN_LOCK_SECONDS  = 900;
const HR_PIN_SESSION_KEY   = 'hr_pin_unlocked';

function hr_pin_app_dir(): string
{
    return (string)realpath(__DIR__ . '/..');
}

/** True when the PHP file being run is a page directly inside /hr. */
function hr_pin_is_hr_script(): bool
{
    $file = (string)($_SERVER['SCRIPT_FILENAME'] ?? '');
    $real = $file !== '' ? realpath($file) : false;
    if ($real === false) {
        return false;
    }
    return dirname($real) === hr_pin_app_dir() . DIRECTORY_SEPARATOR . 'hr';
}

/** Web path of the application root, e.g. '' on live or '/saifsys' locally. */
function hr_pin_web_root(): string
{
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $file   = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    $app    = hr_pin_app_dir();
    if ($file !== false && $app !== '' && strpos($file, $app) === 0) {
        $rel = str_replace('\\', '/', substr($file, strlen($app)));
        if ($rel !== '' && substr($script, -strlen($rel)) === $rel) {
            return rtrim(substr($script, 0, -strlen($rel)), '/');
        }
    }
    return '';
}

/** True when the page that sent this request is an HR page on this site. */
function hr_pin_referer_is_hr(): bool
{
    $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
    if ($ref === '') {
        return false;
    }
    $parts = parse_url($ref);
    if (!is_array($parts)) {
        return false;
    }
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $refHost = strtolower((string)($parts['host'] ?? ''));
    if (isset($parts['port'])) {
        $refHost .= ':' . $parts['port'];
    }
    if ($host === '' || $refHost !== $host) {
        return false;
    }
    $prefix = hr_pin_web_root() . '/hr/';
    $path = (string)($parts['path'] ?? '');
    if (stripos($path, $prefix) !== 0) {
        return false;
    }
    $rest = substr($path, strlen($prefix));
    return $rest !== '' && strpos($rest, '/') === false;
}

function hr_pin_get_hash(PDO $conn): string
{
    try {
        $st = $conn->prepare('SELECT `value` FROM settings WHERE `key` = ? LIMIT 1');
        $st->execute([HR_PIN_SETTING_KEY]);
        return (string)($st->fetchColumn() ?: '');
    } catch (Throwable $e) {
        return '';
    }
}

function hr_pin_enabled(PDO $conn): bool
{
    return hr_pin_get_hash($conn) !== '';
}

/** Owner only. Empty $pin switches the gate off. Returns an error message or null. */
function hr_pin_set(PDO $conn, string $pin): ?string
{
    if ($pin === '') {
        $conn->prepare('DELETE FROM settings WHERE `key` = ?')->execute([HR_PIN_SETTING_KEY]);
        return null;
    }
    if (!preg_match('/^\d{4,8}$/', $pin)) {
        return 'The PIN must be 4 to 8 digits.';
    }
    $hash = password_hash($pin, PASSWORD_DEFAULT);
    $conn->prepare('INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)')
         ->execute([HR_PIN_SETTING_KEY, $hash]);
    // Clear every lockout so a new PIN starts clean.
    $conn->prepare("DELETE FROM settings WHERE `key` LIKE 'hr_pin_fail.u%'")->execute();
    return null;
}

/** [fail count, locked-until unix time] for a user. */
function hr_pin_fail_state(PDO $conn, int $userId): array
{
    try {
        $st = $conn->prepare('SELECT `value` FROM settings WHERE `key` = ? LIMIT 1');
        $st->execute(['hr_pin_fail.u' . $userId]);
        $v = (string)($st->fetchColumn() ?: '');
    } catch (Throwable $e) {
        $v = '';
    }
    if ($v === '') {
        return [0, 0];
    }
    [$count, $until] = array_pad(explode('|', $v, 2), 2, '0');
    return [(int)$count, (int)$until];
}

function hr_pin_save_fail_state(PDO $conn, int $userId, int $count, int $until): void
{
    $key = 'hr_pin_fail.u' . $userId;
    if ($count <= 0 && $until <= 0) {
        $conn->prepare('DELETE FROM settings WHERE `key` = ?')->execute([$key]);
        return;
    }
    $conn->prepare('INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)')
         ->execute([$key, $count . '|' . $until]);
}

function hr_pin_audit(string $action, string $summary, bool $success): void
{
    try {
        require_once __DIR__ . '/AuditService.php';
        AuditService::log([
            'action'      => $action,
            'object_type' => 'hr_pin',
            'summary'     => $summary,
            'success'     => $success,
        ]);
    } catch (Throwable $e) {
        // never block on audit
    }
}

/** Field staff on their own profile / payslip pass without the PIN. */
function hr_pin_is_worker_self_service(PDO $conn): bool
{
    $base = strtolower(basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')));
    if (!in_array($base, ['employee_view.php', 'payslip.php'], true)) {
        return false;
    }
    try {
        require_once __DIR__ . '/../lib/Guard.php';
        return Guard::isWorker(current_user_roles($conn));
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Check a PIN typed on the gate. Returns null when it opened HR, or the
 * message to show.
 */
function hr_pin_try(PDO $conn, string $pin): ?string
{
    $uid = (int)(current_user_id() ?? 0);
    [$count, $until] = hr_pin_fail_state($conn, $uid);
    $now = time();
    if ($until > $now) {
        $mins = (int)ceil(($until - $now) / 60);
        return "Too many wrong tries. Try again in {$mins} minute" . ($mins === 1 ? '' : 's') . '.';
    }
    if ($until > 0 && $until <= $now) {
        $count = 0; // lock has run out
    }

    $hash = hr_pin_get_hash($conn);
    if ($hash !== '' && $pin !== '' && password_verify($pin, $hash)) {
        hr_pin_save_fail_state($conn, $uid, 0, 0);
        session_regenerate_id(true);
        $_SESSION[HR_PIN_SESSION_KEY] = time();
        hr_pin_audit('hr_pin_unlock', 'HR opened with the office PIN', true);
        return null;
    }

    $count++;
    if ($count >= HR_PIN_MAX_FAILS) {
        hr_pin_save_fail_state($conn, $uid, 0, $now + HR_PIN_LOCK_SECONDS);
        hr_pin_audit('hr_pin_locked', 'Wrong HR PIN ' . HR_PIN_MAX_FAILS . ' times; locked for 15 minutes', false);
        return 'Too many wrong tries. Try again in 15 minutes.';
    }
    hr_pin_save_fail_state($conn, $uid, $count, 0);
    hr_pin_audit('hr_pin_wrong', 'Wrong HR PIN', false);
    $left = HR_PIN_MAX_FAILS - $count;
    return "Wrong PIN. {$left} tr" . ($left === 1 ? 'y' : 'ies') . ' left.';
}

function hr_pin_gate_enforce(PDO $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    if (PHP_SAPI === 'cli' || !hr_pin_is_hr_script()) {
        return;
    }
    if (!function_exists('is_logged_in') || !is_logged_in()) {
        return; // the page's own require_login() sends them to sign in
    }
    if (!hr_pin_enabled($conn)) {
        return;
    }
    if (hr_pin_is_worker_self_service($conn)) {
        return;
    }

    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $error = null;

    // The PIN form posts back to the page that was asked for.
    if ($method === 'POST' && isset($_POST['_hr_pin_gate'])) {
        $ok = function_exists('csrf_verify') ? csrf_verify(false) : true;
        if (!$ok) {
            $error = 'The form expired. Please try again.';
        } else {
            $error = hr_pin_try($conn, trim((string)($_POST['hr_pin'] ?? '')));
            if ($error === null) {
                header('Location: ' . ($_SERVER['REQUEST_URI'] ?? (hr_pin_web_root() . '/hr/dashboard.php')), true, 303);
                exit;
            }
        }
        hr_pin_render($error);
    }

    $unlocked = !empty($_SESSION[HR_PIN_SESSION_KEY]);

    // Opening HR from outside HR always asks again.
    if ($unlocked && !hr_pin_referer_is_hr()) {
        $isNavigation = ($method === 'GET')
            && strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) !== 'xmlhttprequest'
            && !in_array(strtolower((string)($_SERVER['HTTP_SEC_FETCH_DEST'] ?? 'document')), ['empty', 'image', 'script', 'style', 'video', 'audio', 'font'], true);
        if ($isNavigation) {
            unset($_SESSION[HR_PIN_SESSION_KEY]);
            $unlocked = false;
        }
    }

    if ($unlocked) {
        return;
    }

    // A background request or a form post while locked: refuse plainly
    // rather than draw a PIN page into a script.
    $isAjax = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
        || stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
    if ($isAjax) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'HR is locked. Reload the page and enter the HR PIN.']);
        exit;
    }
    if ($method !== 'GET') {
        $error = 'HR was locked, so this was not saved. Enter the HR PIN, then do it again.';
    }

    hr_pin_render($error);
}

function hr_pin_render(?string $error): void
{
    http_response_code(200);
    header('Cache-Control: no-store');
    $h = static fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $action = $_SERVER['REQUEST_URI'] ?? '';
    $back = hr_pin_web_root() . '/select-module.php';
    $csrf = function_exists('csrf_token') ? csrf_token() : '';
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>HR PIN</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<style>
  body { background: #f3f5f9; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 16px; }
  .pin-card { max-width: 360px; width: 100%; }
  .pin-input { font-size: 1.6rem; letter-spacing: .5em; text-align: center; }
</style>
</head>
<body>
<div class="card shadow-sm pin-card">
  <div class="card-body p-4 text-center">
    <div class="mb-3 text-primary"><i class="bi bi-shield-lock" style="font-size:2.5rem"></i></div>
    <h5 class="mb-1">HR is locked</h5>
    <p class="text-muted small mb-3">Enter the office HR PIN to continue.</p>
    <?php if ($error): ?>
      <div class="alert alert-danger py-2 small"><?= $h($error) ?></div>
    <?php endif; ?>
    <form method="post" action="<?= $h($action) ?>" autocomplete="off">
      <input type="hidden" name="_hr_pin_gate" value="1">
      <input type="hidden" name="_csrf" value="<?= $h($csrf) ?>">
      <input type="password" name="hr_pin" class="form-control pin-input mb-3" inputmode="numeric" pattern="\d*" maxlength="8" autofocus required>
      <button type="submit" class="btn btn-primary w-100">Open HR</button>
    </form>
    <a href="<?= $h($back) ?>" class="d-block mt-3 small">Back to modules</a>
  </div>
</div>
</body>
</html>
<?php
    exit;
}

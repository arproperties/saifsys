<?php
/**
 * Login authenticator (Google Authenticator / any TOTP app).
 *
 * Why: browsers in the office share one Google account and remember every
 * password, so a saved password let anyone sign in as anyone. After the
 * password, every web user must type the 6-digit code from the app on their
 * own phone. Decided with the user 2026-12-29:
 *  - every staff web user, Owner included; asked at EVERY sign-in, no
 *    "trusted browser" (browsers are shared);
 *  - "remember me" also needs the code (the session it makes is unverified);
 *  - on/off switch (settings key login_mfa_enforced), deployed OFF. While off,
 *    only users who already scanned the QR are asked, so the Owner can test;
 *  - 5 wrong codes lock that user for 15 minutes;
 *  - lost phone: an Owner resets the user on login_mfa_settings.php.
 * Tenant portal and the mobile apps have their own sign-in and are untouched.
 *
 * Called once per request from includes/auth.php, before Guard. It renders
 * the code / QR screen in place on whatever page was asked for.
 */

const LOGIN_MFA_SWITCH_KEY   = 'login_mfa_enforced';
const LOGIN_MFA_SESSION_KEY  = 'login_mfa_ok';
const LOGIN_MFA_MAX_FAILS    = 5;
const LOGIN_MFA_LOCK_SECONDS = 900;
const LOGIN_MFA_ISSUER       = 'Saif System';

/* ---------- TOTP (RFC 6238, SHA-1, 6 digits, 30 s) ---------- */

function login_mfa_b32_encode(string $bin): string
{
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($bin) as $c) {
        $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        $out .= $alpha[bindec(str_pad($chunk, 5, '0'))];
    }
    return $out;
}

function login_mfa_b32_decode(string $b32): string
{
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $b32 = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $b32));
    $bits = '';
    foreach (str_split($b32) as $c) {
        $bits .= str_pad(decbin(strpos($alpha, $c)), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $out .= chr(bindec($byte));
        }
    }
    return $out;
}

function login_mfa_new_secret(): string
{
    return login_mfa_b32_encode(random_bytes(20));
}

function login_mfa_code_at(string $secretB32, int $step): string
{
    $key = login_mfa_b32_decode($secretB32);
    $msg = pack('N2', 0, $step);
    $h = hash_hmac('sha1', $msg, $key, true);
    $o = ord($h[19]) & 0x0f;
    $num = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
    return str_pad((string)($num % 1000000), 6, '0', STR_PAD_LEFT);
}

/** The matching time step (±1 step for phone clock drift), or null. */
function login_mfa_match_step(string $secretB32, string $code, ?int $now = null): ?int
{
    $code = preg_replace('/\D/', '', $code);
    if (strlen($code) !== 6) {
        return null;
    }
    $step = intdiv($now ?? time(), 30);
    foreach ([0, -1, 1] as $d) {
        if (hash_equals(login_mfa_code_at($secretB32, $step + $d), $code)) {
            return $step + $d;
        }
    }
    return null;
}

/* ---------- storage ---------- */

function login_mfa_enforced(PDO $conn): bool
{
    try {
        $st = $conn->prepare('SELECT `value` FROM settings WHERE `key` = ? LIMIT 1');
        $st->execute([LOGIN_MFA_SWITCH_KEY]);
        return (string)$st->fetchColumn() === '1';
    } catch (Throwable $e) {
        return false;
    }
}

function login_mfa_set_enforced(PDO $conn, bool $on): void
{
    $conn->prepare('INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)')
         ->execute([LOGIN_MFA_SWITCH_KEY, $on ? '1' : '0']);
}

/**
 * Required for one person even while the main switch is off (the Owner's
 * "Require" button). Settings key login_mfa_required.u<id> = '1'.
 */
function login_mfa_required_for(PDO $conn, int $userId): bool
{
    try {
        $st = $conn->prepare('SELECT `value` FROM settings WHERE `key` = ? LIMIT 1');
        $st->execute(['login_mfa_required.u' . $userId]);
        return (string)$st->fetchColumn() === '1';
    } catch (Throwable $e) {
        return false;
    }
}

function login_mfa_set_required_for(PDO $conn, int $userId, bool $on): void
{
    if ($on) {
        $conn->prepare('INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)')
             ->execute(['login_mfa_required.u' . $userId, '1']);
    } else {
        $conn->prepare('DELETE FROM settings WHERE `key` = ?')->execute(['login_mfa_required.u' . $userId]);
    }
}

/** The user's row, null when they have not scanned yet, false when the table is missing. */
function login_mfa_row(PDO $conn, int $userId)
{
    try {
        $st = $conn->prepare('SELECT * FROM user_mfa WHERE user_id = ? LIMIT 1');
        $st->execute([$userId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        return false;
    }
}

function login_mfa_save_enrolment(PDO $conn, int $userId, string $secret, int $step): void
{
    $conn->prepare('REPLACE INTO user_mfa (user_id, secret, enabled_at, last_used_step, fail_count, locked_until) VALUES (?, ?, NOW(), ?, 0, NULL)')
         ->execute([$userId, $secret, $step]);
}

function login_mfa_reset(PDO $conn, int $userId): void
{
    $conn->prepare('DELETE FROM user_mfa WHERE user_id = ?')->execute([$userId]);
}

function login_mfa_audit(string $action, string $summary, bool $success, ?int $objectId = null): void
{
    try {
        require_once __DIR__ . '/AuditService.php';
        AuditService::logEvent([
            'action'      => $action,
            'module'      => 'auth',
            'object_type' => 'auth',
            'object_id'   => $objectId !== null ? (string)$objectId : null,
            'object_ref'  => 'Authenticator',
            'summary'     => $summary,
            'source'      => 'user',
            'success'     => $success,
        ]);
    } catch (Throwable $e) {
        // never block on audit
    }
}

/**
 * Check a code against the user's saved secret. Returns null on success or
 * the message to show.
 */
function login_mfa_verify(PDO $conn, int $userId, string $code): ?string
{
    $row = login_mfa_row($conn, $userId);
    if (!is_array($row)) {
        return 'Authenticator is not set up for this account.';
    }
    $now = time();
    $lockedUntil = $row['locked_until'] ? strtotime((string)$row['locked_until']) : 0;
    if ($lockedUntil > $now) {
        $mins = (int)ceil(($lockedUntil - $now) / 60);
        return "Too many wrong codes. Try again in {$mins} minute" . ($mins === 1 ? '' : 's') . '.';
    }
    $fails = $lockedUntil > 0 ? 0 : (int)$row['fail_count'];

    $step = login_mfa_match_step((string)$row['secret'], $code, $now);
    if ($step !== null && $step > (int)$row['last_used_step']) {
        $conn->prepare('UPDATE user_mfa SET last_used_step = ?, fail_count = 0, locked_until = NULL WHERE user_id = ?')
             ->execute([$step, $userId]);
        return null;
    }
    if ($step !== null) {
        return 'This code was already used. Wait for the next code.';
    }

    $fails++;
    if ($fails >= LOGIN_MFA_MAX_FAILS) {
        $conn->prepare('UPDATE user_mfa SET fail_count = 0, locked_until = ? WHERE user_id = ?')
             ->execute([date('Y-m-d H:i:s', $now + LOGIN_MFA_LOCK_SECONDS), $userId]);
        login_mfa_audit('login_mfa_locked', 'Wrong authenticator code ' . LOGIN_MFA_MAX_FAILS . ' times; locked 15 minutes', false, $userId);
        return 'Too many wrong codes. Try again in 15 minutes.';
    }
    $conn->prepare('UPDATE user_mfa SET fail_count = ?, locked_until = NULL WHERE user_id = ?')->execute([$fails, $userId]);
    login_mfa_audit('login_mfa_wrong', 'Wrong authenticator code', false, $userId);
    $left = LOGIN_MFA_MAX_FAILS - $fails;
    return "Wrong code. {$left} tr" . ($left === 1 ? 'y' : 'ies') . ' left.';
}

/* ---------- gate ---------- */

function login_mfa_exempt_path(): bool
{
    $file = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    if ($file === false) {
        return false;
    }
    $app = (string)realpath(__DIR__ . '/..');
    $rel = str_replace('\\', '/', substr($file, strlen($app)));
    if (in_array($rel, ['/logout.php', '/login.php'], true)) {
        // login.php sends a signed-in user to index, where the gate shows.
        return $rel === '/logout.php';
    }
    foreach (['/tenant_portal/', '/stay/'] as $prefix) {
        if (strpos($rel, $prefix) === 0) {
            return true;
        }
    }
    return false;
}

function login_mfa_is_tenant_user(PDO $conn, int $userId): bool
{
    try {
        $st = $conn->prepare("SELECT 1 FROM tenant_portal_accounts WHERE user_id = ? AND status = 'approved' LIMIT 1");
        $st->execute([$userId]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function login_mfa_gate_enforce(PDO $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    if (PHP_SAPI === 'cli') {
        return;
    }
    $uid = function_exists('current_user_id') ? (int)(current_user_id() ?? 0) : 0;
    if ($uid <= 0) {
        return;
    }
    if ((int)($_SESSION[LOGIN_MFA_SESSION_KEY] ?? 0) === $uid) {
        return; // this session already passed the code
    }
    if (login_mfa_exempt_path()) {
        return;
    }

    $row = login_mfa_row($conn, $uid);
    if ($row === false) {
        return; // table not created yet: never lock everyone out
    }
    $enforced = login_mfa_enforced($conn) || login_mfa_required_for($conn, $uid);
    if ($row === null && !$enforced) {
        // Switch off and this user has not set it up — except when they are
        // confirming a setup they started on login_mfa_settings.php.
        $confirmingSetup = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST'
            && isset($_POST['_login_mfa'])
            && !empty($_SESSION['login_mfa_enrol_secret']);
        if (!$confirmingSetup) {
            return;
        }
    }
    if (login_mfa_is_tenant_user($conn, $uid)) {
        return;
    }

    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $isAjax = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
        || stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
    $error = null;

    if ($method === 'POST' && isset($_POST['_login_mfa'])) {
        $csrfOk = function_exists('csrf_verify') ? csrf_verify(false) : true;
        $code = trim((string)($_POST['mfa_code'] ?? ''));
        if (!$csrfOk) {
            $error = 'The form expired. Please try again.';
        } elseif ($row === null) {
            // First-time setup: the secret shown with the QR waits in the session.
            $pending = (string)($_SESSION['login_mfa_enrol_secret'] ?? '');
            $step = $pending !== '' ? login_mfa_match_step($pending, $code) : null;
            if ($step === null) {
                $error = 'That code does not match. Check the app shows "' . LOGIN_MFA_ISSUER . '" and try the current code.';
            } else {
                login_mfa_save_enrolment($conn, $uid, $pending, $step);
                unset($_SESSION['login_mfa_enrol_secret']);
                login_mfa_audit('login_mfa_enrolled', 'Authenticator app set up', true, $uid);
                login_mfa_pass($uid);
            }
        } else {
            $error = login_mfa_verify($conn, $uid, $code);
            if ($error === null) {
                login_mfa_audit('login_mfa_ok', 'Signed in with authenticator code', true, $uid);
                login_mfa_pass($uid);
            }
        }
        login_mfa_render($conn, $uid, $row === null, $error);
    }

    if ($isAjax) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'Sign-in not finished. Reload the page and enter your authenticator code.']);
        exit;
    }
    login_mfa_render($conn, $uid, $row === null, $error);
}

function login_mfa_pass(int $uid): void
{
    session_regenerate_id(true);
    $_SESSION[LOGIN_MFA_SESSION_KEY] = $uid;
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
    // After the code, go to the page that was asked for (never the login page).
    if ($uri === '' || preg_match('#/login(\.php)?(\?|$)#', $uri)) {
        $uri = 'index';
    }
    header('Location: ' . $uri, true, 303);
    exit;
}

function login_mfa_render(PDO $conn, int $uid, bool $enrol, ?string $error): void
{
    http_response_code(200);
    header('Cache-Control: no-store');
    $h = static fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $csrf = function_exists('csrf_token') ? csrf_token() : '';

    $username = '';
    try {
        $st = $conn->prepare('SELECT username FROM `user` WHERE id = ? LIMIT 1');
        $st->execute([$uid]);
        $username = (string)$st->fetchColumn();
    } catch (Throwable $e) {
    }

    $secret = '';
    $otpauth = '';
    if ($enrol) {
        if (empty($_SESSION['login_mfa_enrol_secret'])) {
            $_SESSION['login_mfa_enrol_secret'] = login_mfa_new_secret();
        }
        $secret = (string)$_SESSION['login_mfa_enrol_secret'];
        $label = rawurlencode(LOGIN_MFA_ISSUER . ':' . ($username !== '' ? $username : ('user' . $uid)));
        $otpauth = 'otpauth://totp/' . $label . '?secret=' . $secret . '&issuer=' . rawurlencode(LOGIN_MFA_ISSUER) . '&digits=6&period=30';
    }

    $action = (string)($_SERVER['REQUEST_URI'] ?? '');
    $root = '';
    $scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $file = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    $app = (string)realpath(__DIR__ . '/..');
    if ($file !== false && strpos($file, $app) === 0) {
        $rel = str_replace('\\', '/', substr($file, strlen($app)));
        if (substr($scriptName, -strlen($rel)) === $rel) {
            $root = rtrim(substr($scriptName, 0, -strlen($rel)), '/');
        }
    }
    $logout = $root . '/logout.php';
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $enrol ? 'Set up authenticator' : 'Authenticator code' ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<style>
  body { background: #f3f5f9; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 16px; }
  .mfa-card { max-width: 400px; width: 100%; }
  .code-input { font-size: 1.6rem; letter-spacing: .4em; text-align: center; }
  #qr { display: inline-block; padding: 8px; background: #fff; border-radius: 8px; }
  .secret { font-family: monospace; word-break: break-all; font-size: .85rem; }
</style>
</head>
<body>
<div class="card shadow-sm mfa-card">
  <div class="card-body p-4 text-center">
    <div class="mb-2 text-primary"><i class="bi bi-phone-vibrate" style="font-size:2.3rem"></i></div>
    <?php if ($enrol): ?>
      <h5 class="mb-1">Set up your authenticator</h5>
      <p class="text-muted small mb-3">Signed in as <strong><?= $h($username) ?></strong>. Do this once, on <strong>your own phone</strong>.</p>
      <ol class="text-start small mb-3">
        <li>Install <strong>Google Authenticator</strong> (Play Store / App Store).</li>
        <li>Tap <strong>+</strong> → <strong>Scan a QR code</strong> and scan this:</li>
      </ol>
      <div id="qr" class="mb-2"></div>
      <div class="small text-muted mb-3">Can't scan? Choose "Enter a setup key" and type:<br><span class="secret"><?= $h(trim(chunk_split($secret, 4, ' '))) ?></span></div>
      <p class="small mb-2">3. Type the 6-digit code the app shows for <strong><?= $h(LOGIN_MFA_ISSUER) ?></strong>:</p>
    <?php else: ?>
      <h5 class="mb-1">Enter your code</h5>
      <p class="text-muted small mb-3">Signed in as <strong><?= $h($username) ?></strong>. Open Google Authenticator on your phone and type the 6-digit code for <strong><?= $h(LOGIN_MFA_ISSUER) ?></strong>.</p>
    <?php endif; ?>

    <?php if ($error): ?>
      <div class="alert alert-danger py-2 small"><?= $h($error) ?></div>
    <?php endif; ?>

    <form method="post" action="<?= $h($action) ?>" autocomplete="off">
      <input type="hidden" name="_login_mfa" value="1">
      <input type="hidden" name="_csrf" value="<?= $h($csrf) ?>">
      <input type="text" name="mfa_code" class="form-control code-input mb-3" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" autofocus required>
      <button type="submit" class="btn btn-primary w-100"><?= $enrol ? 'Confirm and continue' : 'Continue' ?></button>
    </form>
    <p class="small text-muted mt-3 mb-1">Not you, or lost your phone? Ask the Owner to reset your authenticator.</p>
    <a href="<?= $h($logout) ?>" class="small">Sign out</a>
  </div>
</div>
<?php if ($enrol): ?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script>
  try { new QRCode(document.getElementById('qr'), { text: <?= json_encode($otpauth) ?>, width: 200, height: 200 }); }
  catch (e) { document.getElementById('qr').textContent = 'QR could not load — use the setup key below.'; }
</script>
<?php endif; ?>
</body>
</html>
<?php
    exit;
}

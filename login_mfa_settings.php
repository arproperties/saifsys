<?php
// login_mfa_settings.php — Owner: switch the login authenticator on/off and
// reset a user's authenticator (lost / new phone).

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connect.php';
require_once __DIR__ . '/includes/login_mfa.php';

require_role(['Owner'], $conn);

$h = static fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$me = (int)current_user_id();
$msg = null;
$err = null;

$tableOk = login_mfa_row($conn, $me) !== false;

if ($tableOk && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'on') {
        if (!is_array(login_mfa_row($conn, $me))) {
            $err = 'Set up your own authenticator first (button below), so you cannot lock yourself out.';
        } else {
            login_mfa_set_enforced($conn, true);
            login_mfa_audit('login_mfa_switch_on', 'Login authenticator switched ON for everyone', true);
            $msg = 'Authenticator is ON. Everyone must enter a code at their next sign-in; people who have not set it up will see the QR.';
        }
    } elseif ($action === 'off') {
        login_mfa_set_enforced($conn, false);
        login_mfa_audit('login_mfa_switch_off', 'Login authenticator switched OFF', true);
        $msg = 'Authenticator is OFF. Only people who already set it up are still asked for a code.';
    } elseif ($action === 'reset') {
        $target = (int)($_POST['user_id'] ?? 0);
        if ($target > 0) {
            login_mfa_reset($conn, $target);
            login_mfa_audit('login_mfa_reset', 'Authenticator reset for user #' . $target, true, $target);
            $msg = 'Authenticator reset. That person scans a new QR at their next sign-in.';
            if ($target === $me) {
                unset($_SESSION[LOGIN_MFA_SESSION_KEY]);
            }
        }
    } elseif ($action === 'require' || $action === 'unrequire') {
        $target = (int)($_POST['user_id'] ?? 0);
        if ($target > 0) {
            $on = $action === 'require';
            login_mfa_set_required_for($conn, $target, $on);
            login_mfa_audit($on ? 'login_mfa_required' : 'login_mfa_not_required',
                'Authenticator ' . ($on ? 'required' : 'no longer required') . ' for user #' . $target, true, $target);
            $msg = $on
                ? 'Required for this person. At their next sign-in they scan the QR, then enter a code every time.'
                : 'No longer required for this person. If they already set it up they are still asked; press Reset to stop that.';
        }
    } elseif ($action === 'setup_me') {
        // Forget that this session passed, so the gate shows the QR now.
        login_mfa_reset($conn, $me);
        unset($_SESSION[LOGIN_MFA_SESSION_KEY], $_SESSION['login_mfa_enrol_secret']);
        // Enrolment only shows while the switch is on or the user has a row;
        // with the switch off, show the QR straight away here.
        login_mfa_render($conn, $me, true, null);
    }
}

$enforced = $tableOk && login_mfa_enforced($conn);
$users = [];
if ($tableOk) {
    $users = $conn->query("
        SELECT u.id, u.username, u.fullname, m.enabled_at, m.locked_until,
               (s.`value` = '1') AS required_one
        FROM `user` u
        LEFT JOIN user_mfa m ON m.user_id = u.id
        LEFT JOIN settings s ON s.`key` = CONCAT('login_mfa_required.u', u.id)
        WHERE u.is_active = 1
          AND NOT EXISTS (SELECT 1 FROM tenant_portal_accounts t WHERE t.user_id = u.id AND t.status = 'approved')
        ORDER BY (m.user_id IS NULL), u.fullname, u.username
    ")->fetchAll(PDO::FETCH_ASSOC);
}
$myRow = $tableOk ? login_mfa_row($conn, $me) : null;
$setUp = count(array_filter($users, fn($u) => $u['enabled_at'] !== null));
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Login authenticator</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<style>body{background:#f3f5f9}</style>
</head>
<body>
<div class="container py-4" style="max-width:820px">
  <a href="settings.php" class="small d-inline-block mb-3"><i class="bi bi-arrow-left"></i> Settings</a>
  <div class="card shadow-sm mb-3">
    <div class="card-body p-4">
      <h5 class="mb-1"><i class="bi bi-phone-vibrate text-primary"></i> Login authenticator</h5>
      <p class="text-muted small">After the password, everyone types the 6-digit code from Google Authenticator on their own phone — at every sign-in. A password saved in a shared browser is no longer enough.</p>

      <?php if (!$tableOk): ?>
        <div class="alert alert-warning small mb-0">The <code>user_mfa</code> table is missing. Run <code>migrations/login_mfa.sql</code> in phpMyAdmin first.</div>
      <?php else: ?>
        <p class="mb-3">Status:
          <?= $enforced ? '<span class="badge text-bg-success">ON for everyone</span>' : '<span class="badge text-bg-secondary">OFF</span>' ?>
          <span class="text-muted small ms-2"><?= (int)$setUp ?> of <?= count($users) ?> users set up</span>
        </p>
        <?php if ($msg): ?><div class="alert alert-success py-2 small"><?= $h($msg) ?></div><?php endif; ?>
        <?php if ($err): ?><div class="alert alert-danger py-2 small"><?= $h($err) ?></div><?php endif; ?>

        <div class="d-flex flex-wrap gap-2">
          <?php if (!is_array($myRow)): ?>
            <form method="post"><?php csrf_field(); ?><input type="hidden" name="action" value="setup_me">
              <button class="btn btn-outline-primary">1. Set up my phone</button></form>
          <?php else: ?>
            <span class="btn btn-outline-success disabled"><i class="bi bi-check2"></i> My phone is set up</span>
          <?php endif; ?>
          <?php if ($enforced): ?>
            <form method="post" onsubmit="return confirm('Switch OFF? Only people who already set it up will be asked for a code.');"><?php csrf_field(); ?><input type="hidden" name="action" value="off">
              <button class="btn btn-outline-danger">Switch OFF</button></form>
          <?php else: ?>
            <form method="post" onsubmit="return confirm('Switch ON for everyone? At their next sign-in each person must scan the QR with their own phone.');"><?php csrf_field(); ?><input type="hidden" name="action" value="on">
              <button class="btn btn-primary" <?= is_array($myRow) ? '' : 'disabled' ?>>2. Switch ON for everyone</button></form>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <?php if ($tableOk): ?>
  <div class="card shadow-sm">
    <div class="card-body p-0">
      <table class="table table-sm align-middle mb-0">
        <thead class="table-light"><tr><th class="ps-3">User</th><th>Authenticator</th><th class="text-end pe-3"></th></tr></thead>
        <tbody>
        <?php foreach ($users as $u): ?>
          <tr>
            <td class="ps-3"><?= $h($u['fullname'] ?: $u['username']) ?> <span class="text-muted small"><?= $h($u['username']) ?></span></td>
            <td>
              <?php if ($u['enabled_at']): ?>
                <span class="badge text-bg-success">Set up</span> <span class="small text-muted"><?= $h(date('d M Y', strtotime($u['enabled_at']))) ?></span>
                <?php if ($u['locked_until'] && strtotime($u['locked_until']) > time()): ?><span class="badge text-bg-danger">Locked</span><?php endif; ?>
              <?php else: ?>
                <span class="badge text-bg-light border">Not yet</span>
              <?php endif; ?>
              <?php if (!empty($u['required_one']) && !$enforced): ?>
                <span class="badge text-bg-primary">Required</span>
              <?php endif; ?>
            </td>
            <td class="text-end pe-3">
              <?php if (!$enforced): ?>
              <form method="post" class="d-inline">
                <?php csrf_field(); ?>
                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                <?php if (!empty($u['required_one'])): ?>
                  <input type="hidden" name="action" value="unrequire">
                  <button class="btn btn-sm btn-outline-secondary">Not required</button>
                <?php else: ?>
                  <input type="hidden" name="action" value="require">
                  <button class="btn btn-sm btn-outline-primary">Require</button>
                <?php endif; ?>
              </form>
              <?php endif; ?>
              <?php if ($u['enabled_at']): ?>
              <form method="post" class="d-inline" onsubmit="return confirm('Reset authenticator for <?= $h(addslashes($u['fullname'] ?: $u['username'])) ?>? They scan a new QR at next sign-in.');">
                <?php csrf_field(); ?><input type="hidden" name="action" value="reset"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                <button class="btn btn-sm btn-outline-secondary">Reset</button>
              </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
  <?php endif; ?>
</div>
</body>
</html>

<?php
// hr_pin_settings.php — Owner sets, changes or turns off the shared HR PIN.
// Lives outside /hr on purpose: an Owner who forgot the PIN can still reach it.

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connect.php';
require_once __DIR__ . '/includes/hr_pin_gate.php';

require_role(['Owner'], $conn);

$h = static fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$msg = null;
$err = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'off') {
        hr_pin_set($conn, '');
        hr_pin_audit('hr_pin_disabled', 'HR PIN turned off', true);
        $msg = 'HR PIN is off. HR opens without a PIN.';
    } else {
        $pin = trim((string)($_POST['pin'] ?? ''));
        $pin2 = trim((string)($_POST['pin2'] ?? ''));
        if ($pin !== $pin2) {
            $err = 'The two PINs do not match.';
        } else {
            $err = hr_pin_set($conn, $pin);
            if ($err === null) {
                hr_pin_audit('hr_pin_changed', 'HR PIN set / changed', true);
                $msg = 'HR PIN saved. Everyone, you included, must enter it to open HR.';
            }
        }
    }
}

$enabled = hr_pin_enabled($conn);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>HR PIN</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<style>body{background:#f3f5f9}</style>
</head>
<body>
<div class="container py-4" style="max-width:520px">
  <a href="settings.php" class="small d-inline-block mb-3"><i class="bi bi-arrow-left"></i> Settings</a>
  <div class="card shadow-sm">
    <div class="card-body p-4">
      <h5 class="mb-1"><i class="bi bi-shield-lock text-primary"></i> HR PIN</h5>
      <p class="text-muted small">One PIN for office staff. It is asked every time someone opens HR. Field staff can still see their own profile and payslip without it.</p>

      <p class="mb-3">Status:
        <?php if ($enabled): ?>
          <span class="badge text-bg-success">ON</span>
        <?php else: ?>
          <span class="badge text-bg-secondary">OFF</span>
        <?php endif; ?>
      </p>

      <?php if ($msg): ?><div class="alert alert-success py-2 small"><?= $h($msg) ?></div><?php endif; ?>
      <?php if ($err): ?><div class="alert alert-danger py-2 small"><?= $h($err) ?></div><?php endif; ?>

      <form method="post" autocomplete="off" class="mb-3">
        <?php csrf_field(); ?>
        <input type="hidden" name="action" value="set">
        <div class="mb-2">
          <label class="form-label small"><?= $enabled ? 'New PIN' : 'PIN' ?> (4–8 digits)</label>
          <input type="password" name="pin" class="form-control" inputmode="numeric" pattern="\d{4,8}" maxlength="8" required autocomplete="new-password">
        </div>
        <div class="mb-3">
          <label class="form-label small">Type it again</label>
          <input type="password" name="pin2" class="form-control" inputmode="numeric" pattern="\d{4,8}" maxlength="8" required autocomplete="new-password">
        </div>
        <button class="btn btn-primary w-100"><?= $enabled ? 'Change PIN' : 'Turn on HR PIN' ?></button>
      </form>

      <?php if ($enabled): ?>
      <form method="post" onsubmit="return confirm('Turn off the HR PIN? HR will open without a PIN.');">
        <?php csrf_field(); ?>
        <input type="hidden" name="action" value="off">
        <button class="btn btn-outline-danger w-100 btn-sm">Turn off HR PIN</button>
      </form>
      <?php endif; ?>
    </div>
  </div>
</div>
</body>
</html>

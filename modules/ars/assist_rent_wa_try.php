<?php
/**
 * Try the WhatsApp rent chat without WhatsApp: a phone-style page for signed-in staff. It talks to the same script as the
 * real number, as a made-up number, and never sends anything out.
 */
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/includes/ars_helpers.php';
require_once __DIR__ . '/includes/ars_assist_rent_wa.php';

$arsCompanyId = arsPageAuth($conn);
arw_ensure_tables($conn);
$try = '971500000000'; // not a real person

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    header('Content-Type: application/json');
    $token = (string)($_POST['_csrf'] ?? '');
    if (!isset($_SESSION['_csrf']) || !hash_equals((string)$_SESSION['_csrf'], $token)) {
        http_response_code(419);
        echo json_encode(['error' => 'csrf']);
        exit;
    }
    if (($_POST['action'] ?? '') === 'reset') {
        $conn->prepare("DELETE FROM ars_rent_wa_sessions WHERE phone = ?")->execute([$try]);
        $conn->prepare("DELETE FROM ars_rent_wa_log WHERE phone = ?")->execute([$try]);
        echo json_encode(['ok' => true]);
        exit;
    }
    $text = trim((string)($_POST['text'] ?? ''));
    if ($text !== '') {
        $conn->prepare("INSERT INTO ars_rent_wa_log (phone, direction, body, status) VALUES (?, 'in', ?, 'in')")->execute([$try, mb_substr($text, 0, 1000)]);
        $r = ars_rent_wa_handle($conn, $try, $text, (string)($_POST['reply_id'] ?? ''));
        if ($r['handled']) {
            $conn->prepare("INSERT INTO ars_rent_wa_log (phone, direction, body, status) VALUES (?, 'out', ?, 'test')")->execute([$try, mb_substr(json_encode($r['out'], JSON_UNESCAPED_UNICODE), 0, 4000)]);
        }
    }
    echo json_encode(['ok' => true]);
    exit;
}
if (empty($_SESSION['_csrf'])) {
    $_SESSION['_csrf'] = bin2hex(random_bytes(16));
}
// The chat as WhatsApp shows it: each stored reply is a list of messages; the buttons of the last one are rebuilt from the session.
$log = $conn->prepare("SELECT direction, body FROM ars_rent_wa_log WHERE phone = ? ORDER BY id");
$log->execute([$try]);
$lines = [];
foreach ($log->fetchAll(PDO::FETCH_ASSOC) as $r) {
    if ($r['direction'] === 'in') {
        $lines[] = ['in', (string)$r['body']];
        continue;
    }
    foreach ((array)json_decode((string)$r['body'], true) as $m) {
        $lines[] = ['out', (string)($m['text'] ?? $m['body'] ?? '')];
    }
}
$sess = $conn->prepare("SELECT state FROM ars_rent_wa_sessions WHERE phone = ?");
$sess->execute([$try]);
$st = json_decode((string)$sess->fetchColumn(), true);
$choices = (is_array($st) && !empty($st['choices']) && count($st['choices']) <= 3) ? $st['choices'] : [];
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Try the WhatsApp rent chat</title>
<style>
body{margin:0;background:#e5ddd5;font:15px/1.4 system-ui,sans-serif}
.wrap{max-width:460px;margin:0 auto;min-height:100vh;display:flex;flex-direction:column}
.top{background:#075e54;color:#fff;padding:12px 16px;display:flex;justify-content:space-between;align-items:center}
.top small{opacity:.8;display:block}
.top button{background:transparent;color:#fff;border:1px solid #fff8;border-radius:6px;padding:4px 10px;cursor:pointer}
.msgs{flex:1;padding:12px;display:flex;flex-direction:column;gap:6px;overflow:auto}
.m{max-width:82%;padding:8px 10px;border-radius:8px;white-space:pre-wrap;box-shadow:0 1px 1px #0002}
.in{align-self:flex-end;background:#dcf8c6}.out{align-self:flex-start;background:#fff}
.btns{display:flex;flex-wrap:wrap;gap:6px;margin:2px 0 6px}
.btns button{background:#fff;color:#0a7cff;border:1px solid #d0d7de;border-radius:8px;padding:8px 14px;cursor:pointer;font-size:15px}
form{display:flex;gap:8px;padding:10px;background:#f0f0f0}
form input{flex:1;padding:10px;border:1px solid #ccc;border-radius:20px;font-size:15px}
form button{background:#075e54;color:#fff;border:0;border-radius:20px;padding:0 18px;cursor:pointer}
.note{font-size:12px;color:#555;text-align:center;padding:6px}
</style></head><body><div class="wrap">
<div class="top"><div>ARS · +971 56 508 2783<small>Test chat. Nothing is sent to WhatsApp.</small></div><button id="reset" type="button">Start over</button></div>
<div class="msgs" id="msgs">
<?php if (!$lines): ?><div class="note">Type "I want to rent" to begin.</div><?php endif; ?>
<?php foreach ($lines as [$dir, $words]): ?>
    <div class="m <?= $dir ?>"><?= htmlspecialchars($words) ?></div>
<?php endforeach; ?>
<?php if ($choices): ?><div class="btns"><?php foreach ($choices as $i => $c): ?><button type="button" data-id="c<?= (int)$i ?>" data-text="<?= htmlspecialchars((string)$c['short']) ?>"><?= htmlspecialchars((string)$c['short']) ?></button><?php endforeach; ?></div><?php endif; ?>
</div>
<form id="f"><input id="t" autocomplete="off" placeholder="Type a message" autofocus><button>Send</button></form>
</div>
<script>
var CSRF = <?= json_encode($_SESSION['_csrf']) ?>;
function post(data) {
  var fd = new FormData(); fd.append('_csrf', CSRF);
  Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
  return fetch('assist_rent_wa_try.php', { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function () { location.reload(); });
}
document.getElementById('f').addEventListener('submit', function (e) { e.preventDefault(); var t = document.getElementById('t').value.trim(); if (t) post({ text: t }); });
document.getElementById('reset').addEventListener('click', function () { post({ action: 'reset' }); });
document.querySelectorAll('.btns button').forEach(function (b) { b.addEventListener('click', function () { post({ text: b.getAttribute('data-text'), reply_id: b.getAttribute('data-id') }); }); });
var m = document.getElementById('msgs'); m.scrollTop = m.scrollHeight; window.scrollTo(0, document.body.scrollHeight);
</script></body></html>

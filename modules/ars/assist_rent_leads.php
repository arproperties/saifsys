<?php
/** ARS Assist rent chat: the people who agreed a price (read only), newest first. */
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/includes/ars_helpers.php';
require_once __DIR__ . '/includes/ars_shell.php';
require_once __DIR__ . '/includes/ars_assist_rent.php';
require_once __DIR__ . '/includes/ars_assist_rent_wa.php';
require_once __DIR__ . '/includes/ars_wa_booking_auto.php';

$arsCompanyId = arsPageAuth($conn);
ars_rent_ensure_table($conn);
$flash = ''; $flashOk = true;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['do'] ?? '') === 'save_units') {
    csrf_verify();
    $picks = [];
    foreach ((array)($_POST['pick'] ?? []) as $p) {
        $picks[] = ['unit_id' => $p['unit_id'] ?? 0, 'asking' => $p['asking'] ?? ''];
    }
    $err = ars_rent_save_picks($conn, $arsCompanyId, $picks, (int)($_SESSION['user_id'] ?? 0) ?: null);
    $flashOk = $err === '';
    $flash = $flashOk ? 'Saved. The chat offers these apartments now.' : $err;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['do'] ?? '', ['add_staff', 'remove_staff'], true)) {
    csrf_verify();
    if ($_POST['do'] === 'add_staff') {
        $err = ars_wa_staff_add($conn, $arsCompanyId, (string)($_POST['phone'] ?? ''), (string)($_POST['name'] ?? ''), (int)($_SESSION['user_id'] ?? 0) ?: null);
        $flashOk = $err === '';
        $flash = $flashOk ? 'Saved. That number can book by WhatsApp now.' : $err;
    } else {
        ars_wa_staff_remove($conn, $arsCompanyId, (int)($_POST['id'] ?? 0));
        $flashOk = true;
        $flash = 'Removed. That number can no longer book by WhatsApp.';
    }
    $_GET['tab'] = 'staff';
}
$tab = in_array($_GET['tab'] ?? '', ['chats', 'staff'], true) ? $_GET['tab'] : 'leads';
$cands = ars_rent_candidates($conn, $arsCompanyId);
$picks = array_values(ars_rent_saved_picks($conn));
$picks = array_pad($picks, 4, ['unit_id' => 0, 'asking' => 0, 'floor' => 0]);
$candIds = array_column($cands, 'unit_id');
$leads = $conn->query("SELECT * FROM ars_rent_leads ORDER BY id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
$staffList = ars_wa_staff_list($conn, $arsCompanyId);

/** What a logged message says: sent replies are saved as a list of {text} / {body, buttons}. */
$logText = static function (string $b): string {
    if ($b !== '' && $b[0] === '[') {
        $j = json_decode($b, true);
        if (is_array($j)) {
            $parts = [];
            foreach ($j as $m) {
                if (isset($m['text'])) $parts[] = (string)$m['text'];
                elseif (isset($m['body'])) $parts[] = (string)$m['body'] . (!empty($m['buttons']) ? ' [' . implode(' | ', array_column($m['buttons'], 'title')) . ']' : '');
            }
            return implode("\n", $parts);
        }
    }
    return $b;
};
$threads = []; $thread = []; $chatPhone = preg_replace('/\D/', '', (string)($_GET['phone'] ?? ''));
if ($tab === 'chats') {
    arw_ensure_tables($conn);
    $names = [];
    foreach ($leads as $l) { $names[substr(preg_replace('/\D/', '', (string)$l['phone']), -9)] = $l['name']; }
    foreach ($staffList as $sRow) { $names[substr($sRow['phone'], -9)] = $sRow['name'] . ' (staff)'; }
    $threads = $conn->query("SELECT l.phone, l.direction, l.body, l.created_at, t.n FROM ars_rent_wa_log l
        JOIN (SELECT MAX(id) mid, COUNT(*) n FROM ars_rent_wa_log GROUP BY phone) t ON t.mid = l.id
        ORDER BY l.id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    if ($chatPhone === '' && $threads) $chatPhone = $threads[0]['phone'];
    if ($chatPhone !== '') {
        $q = $conn->prepare("SELECT direction, body, status, created_at FROM ars_rent_wa_log WHERE phone = ? ORDER BY id DESC LIMIT 200");
        $q->execute([$chatPhone]);
        $thread = array_reverse($q->fetchAll(PDO::FETCH_ASSOC));
    }
}

ars_shell_begin([
    'title' => 'Rent chat leads',
    'subtitle' => 'People who agreed a monthly price with the assistant',
    'breadcrumbs' => [['label' => 'ARS', 'href' => 'index.php'], ['label' => 'Rent chat leads']],
    'legacy_bootstrap' => true,
]);
?>
<div class="d-flex flex-wrap gap-2 mb-3">
    <a class="btn btn-sm btn-ars" href="assist_rent_wa_try.php" target="_blank" rel="noopener"><i class="bi bi-whatsapp me-1"></i>Try the WhatsApp chat</a>
    <a class="btn btn-sm btn-outline-secondary" href="assist_rent.php" target="_blank" rel="noopener"><i class="bi bi-globe me-1"></i>Open the web chat</a>
</div>
<?php if ($flash): ?><div class="alert alert-<?= $flashOk ? 'success' : 'danger' ?> py-2"><?= h($flash) ?></div><?php endif; ?>
<ul class="nav nav-tabs mb-3">
    <li class="nav-item"><a class="nav-link <?= $tab === 'leads' ? 'active' : '' ?>" href="assist_rent_leads.php">Leads</a></li>
    <li class="nav-item"><a class="nav-link <?= $tab === 'chats' ? 'active' : '' ?>" href="assist_rent_leads.php?tab=chats">Chats</a></li>
    <li class="nav-item"><a class="nav-link <?= $tab === 'staff' ? 'active' : '' ?>" href="assist_rent_leads.php?tab=staff">Booking numbers</a></li>
</ul>
<?php if ($tab === 'leads'): ?>
<div class="card mb-3"><div class="card-body">
    <h6 class="mb-1">Apartments the assistant offers</h6>
    <p class="text-muted small mb-3">Choose up to 4 units (for example 2 studios and 2 one-bedrooms) that are vacant now or free within 30 days and type the monthly rent to open with. By the month the assistant comes down AED 100 on the first counter and a further AED 50 on the second, which is final. By the night she uses the unit's nightly rate (set in the unit's details) and comes down AED 50, then a further AED 20. Leave them all empty and the chat says nothing is open.</p>
    <form method="post">
        <?php csrf_field(); ?>
        <input type="hidden" name="do" value="save_units">
        <?php foreach ($picks as $i => $p): ?>
        <div class="row g-2 mb-2 align-items-end">
            <div class="col-md-6">
                <label class="form-label small mb-0">Apartment <?= $i + 1 ?></label>
                <select name="pick[<?= $i ?>][unit_id]" class="form-select form-select-sm">
                    <option value="0" data-rate="0">None</option>
                    <?php if ($p['unit_id'] && !in_array($p['unit_id'], $candIds, true)): ?>
                        <option value="<?= (int)$p['unit_id'] ?>" selected>Currently chosen (no longer vacant)</option>
                    <?php endif; ?>
                    <?php foreach ($cands as $c): ?>
                        <option value="<?= $c['unit_id'] ?>" data-rate="<?= $c['monthly_rate'] ?>" <?= $c['unit_id'] === $p['unit_id'] ? 'selected' : '' ?>>
                            <?= h($c['unit_number'] . ' · ' . $c['building'] . ' · ' . $c['label'] . ' · ' . ($c['state'] === 'vacant' ? 'vacant now' : 'vacant from ' . date('d M', strtotime($c['free_from']))) . ($c['next_booking'] ? ' · next booking ' . date('d M', strtotime($c['next_booking'])) : '')) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-3"><label class="form-label small mb-0">Opening rent / month (AED)</label>
                <input name="pick[<?= $i ?>][asking]" class="form-control form-control-sm" inputmode="numeric" value="<?= $p['asking'] ?: '' ?>"></div>
            <div class="col-6 col-md-3 small text-muted pb-1" data-steps>
                <?php if ($p['asking']): ?>Opens <?= number_format($p['asking']) ?> · then <?= number_format($p['asking'] - 100) ?> · final <?= number_format($p['asking'] - 150) ?><?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
        <button class="btn btn-sm btn-ars mt-1">Save</button>
        <?php if (!$cands): ?><span class="text-muted small ms-2">No ARS unit is vacant or about to be vacant.</span><?php endif; ?>
    </form>
</div></div>
<script>
document.querySelectorAll('select[name$="[unit_id]"]').forEach(function (sel) {
  sel.addEventListener('change', function () {
    var ask = sel.closest('.row').querySelector('input[name$="[asking]"]');
    var rate = parseInt(sel.selectedOptions[0].getAttribute('data-rate') || '0', 10);
    if (!ask.value && rate) ask.value = rate;
  });
});
</script>
<div class="card"><div class="card-body p-0"><div class="table-responsive">
<table class="table table-sm mb-0">
    <thead><tr><th>When</th><th>Name</th><th>Phone</th><th>Emirates ID</th><th>Unit</th><th>Months</th><th class="text-end">Asked</th><th class="text-end">Agreed</th><th>Move-in</th><th>Note</th></tr></thead>
    <tbody>
    <?php foreach ($leads as $l): ?>
        <tr>
            <td><?= h(date('d M Y H:i', strtotime($l['created_at']))) ?></td>
            <td><?= h($l['name']) ?></td>
            <td><a href="https://wa.me/<?= h(preg_replace('/\D/', '', $l['phone'])) ?>" target="_blank" rel="noopener"><?= h($l['phone']) ?></a></td>
            <td><?= h((string)$l['emirates_id']) ?></td>
            <td><?= h($l['unit_number'] . ' · ' . $l['unit_label']) ?></td>
            <td><?= (int)$l['months'] ?></td>
            <td class="text-end"><?= number_format((int)$l['asking_price']) ?></td>
            <td class="text-end"><strong><?= number_format((int)$l['agreed_price']) ?></strong></td>
            <td><?= $l['move_in'] ? h(date('d M Y', strtotime($l['move_in']))) : '' ?></td>
            <td><?= h((string)$l['note']) ?></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$leads): ?><tr><td colspan="10" class="text-muted p-3">No one yet.</td></tr><?php endif; ?>
    </tbody>
</table>
</div></div></div>
<?php endif; ?>
<?php if ($tab === 'chats'): ?>
<div class="row g-3">
    <div class="col-lg-4"><div class="card"><div class="list-group list-group-flush" style="max-height:70vh;overflow:auto">
        <?php foreach ($threads as $t):
            $nm = $names[substr($t['phone'], -9)] ?? '';
            $last = str_replace("\n", ' ', $logText((string)$t['body'])); ?>
            <a class="list-group-item list-group-item-action <?= $t['phone'] === $chatPhone ? 'active' : '' ?>" href="assist_rent_leads.php?tab=chats&phone=<?= h($t['phone']) ?>">
                <div class="d-flex justify-content-between"><strong><?= h($nm !== '' ? $nm : '+' . $t['phone']) ?></strong><small><?= h(date('d M H:i', strtotime($t['created_at']))) ?></small></div>
                <?php if ($nm !== ''): ?><div class="small opacity-75">+<?= h($t['phone']) ?></div><?php endif; ?>
                <div class="small text-truncate"><?= $t['direction'] === 'out' ? 'You: ' : '' ?><?= h(mb_substr($last, 0, 90)) ?></div>
            </a>
        <?php endforeach; ?>
        <?php if (!$threads): ?><div class="list-group-item text-muted">No chats yet.</div><?php endif; ?>
    </div></div></div>
    <div class="col-lg-8"><div class="card"><div class="card-body" style="max-height:70vh;overflow:auto;background:#f6f4ee">
        <?php foreach ($thread as $m): $out = $m['direction'] === 'out'; ?>
            <div class="d-flex <?= $out ? 'justify-content-end' : '' ?> mb-2">
                <div class="px-3 py-2 rounded-3 small" style="max-width:75%;white-space:pre-wrap;background:<?= $out ? '#d9fdd3' : '#fff' ?>;border:1px solid #e5e2d8">
                    <?= h($logText((string)$m['body'])) ?>
                    <div class="text-muted" style="font-size:.7rem"><?= h(date('d M Y H:i', strtotime($m['created_at']))) ?><?= $out && $m['status'] !== 'sent' && $m['status'] !== 'returned' ? ' · ' . h($m['status']) : '' ?></div>
                </div>
            </div>
        <?php endforeach; ?>
        <?php if (!$thread): ?><div class="text-muted">Pick a chat on the left.</div><?php endif; ?>
    </div></div></div>
</div>
<?php endif; ?>
<?php if ($tab === 'staff'): ?>
<div class="card"><div class="card-body">
    <h6 class="mb-1">Numbers that can book by WhatsApp</h6>
    <p class="text-muted small mb-3">When one of these numbers sends a message that starts with <strong>NEW BOOKING:</strong> to the ARS WhatsApp number, the booking is made in ARS and the number gets a reply saying what was booked, or what is wrong. A message from any other number is ignored.</p>
    <form method="post" class="row g-2 mb-3 align-items-end">
        <?php csrf_field(); ?>
        <input type="hidden" name="do" value="add_staff">
        <div class="col-md-4"><label class="form-label small mb-0">Name</label><input name="name" class="form-control form-control-sm" maxlength="100" required></div>
        <div class="col-md-4"><label class="form-label small mb-0">WhatsApp number (with country code)</label><input name="phone" class="form-control form-control-sm" placeholder="971501234567" inputmode="numeric" required></div>
        <div class="col-md-2"><button class="btn btn-sm btn-ars">Add</button></div>
    </form>
    <table class="table table-sm mb-0">
        <thead><tr><th>Name</th><th>Number</th><th>Added</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($staffList as $sRow): ?>
            <tr><td><?= h($sRow['name']) ?></td><td>+<?= h($sRow['phone']) ?></td><td><?= h(date('d M Y', strtotime($sRow['created_at']))) ?></td>
                <td class="text-end"><form method="post" class="d-inline" onsubmit="return confirm('Remove this number?')">
                    <?php csrf_field(); ?><input type="hidden" name="do" value="remove_staff"><input type="hidden" name="id" value="<?= (int)$sRow['id'] ?>">
                    <button class="btn btn-sm btn-outline-danger">Remove</button></form></td></tr>
        <?php endforeach; ?>
        <?php if (!$staffList): ?><tr><td colspan="4" class="text-muted">No numbers yet. Nobody can book by WhatsApp.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div></div>
<?php endif; ?>
<?php ars_shell_end(); ?>

<?php
/** ARS Assist rent chat: the people who agreed a price (read only), newest first. */
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/includes/ars_helpers.php';
require_once __DIR__ . '/includes/ars_shell.php';
require_once __DIR__ . '/includes/ars_assist_rent.php';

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
$cands = ars_rent_candidates($conn, $arsCompanyId);
$picks = array_values(ars_rent_saved_picks($conn));
$picks = array_pad($picks, 4, ['unit_id' => 0, 'asking' => 0, 'floor' => 0]);
$candIds = array_column($cands, 'unit_id');
$leads = $conn->query("SELECT * FROM ars_rent_leads ORDER BY id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);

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
<?php ars_shell_end(); ?>

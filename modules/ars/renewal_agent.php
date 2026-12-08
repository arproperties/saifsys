<?php
/**
 * ARS → Settings → Renewal agent (Owner / Admin): the settings and history of Reem's ARS renewal agent.
 * Screens only: everything is kept and decided in Reem (see includes/ars_renewal_agent.php).
 * Kept short on purpose: settings not shown here (days before check-out, summary time, sending to guests)
 * are sent back to Reem unchanged.
 */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/includes/ars_helpers.php';
require_once __DIR__ . '/includes/ars_shell.php';
require_once __DIR__ . '/includes/ars_renewal_agent.php';

arsPageAuth($conn);
$self = 'renewal_agent.php';
if (!(function_exists('has_role') && (has_role('Owner', $conn) || has_role('Admin', $conn)))) {
    http_response_code(403);
    exit('Only Owner or Admin can open the renewal agent settings.');
}
$code = ara_employee_code($conn, (int)current_user_id());
$tab = ($_GET['tab'] ?? '') === 'history' ? 'history' : 'settings';

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    try {
        $now = ara_reem($code, 'GET', '/settings')['settings'];
        $emails = array_values(array_filter(array_map('trim', (array)($_POST['m_email'] ?? [])), static fn($e) => $e !== ''));
        $every = (int)($_POST['every'] ?? 0);
        $times = (int)($_POST['times'] ?? 0);
        if ($times < 0 || $times > 5) {
            throw new AraError('Reminders: from 0 to 5 times.');
        }
        // The boxes show only "every N days, K times". Reem's schedule may be uneven (3, then 2, then 1): when the
        // boxes still show what they showed, the schedule is sent back as it is; only a change replaces it.
        $remNow = array_values((array)($now['reminders'] ?? []));
        $untouched = $every === (int)($remNow[0] ?? 2) && $times === count($remNow);
        $reminders = $untouched ? $remNow : ($times > 0 ? array_fill(0, $times, $every) : []);
        // Overstay charges are whole AED in Reem: anything else is refused here, never quietly rounded.
        $overstay = [];
        foreach (['overstay_rate' => 'Overstay charge', 'overstay_compensation' => 'Overstay compensation'] as $k => $label) {
            $v = trim((string)($_POST[$k] ?? ''));
            if (!preg_match('/^\d{1,6}$/', $v)) {
                throw new AraError($label . ' must be a whole number of AED, e.g. 300. Nothing was saved.');
            }
            $overstay[$k] = (int)$v;
        }
        // The screen shows emails only, but Reem may hold a name with each one: an email still on the list keeps the
        // name Reem has for it (upper/lower case ignored); a new email has none; a removed one goes.
        $namesByEmail = [];
        foreach ((array)($now['management'] ?? []) as $p) {
            $namesByEmail[strtolower(trim((string)($p['email'] ?? '')))] = (string)($p['name'] ?? '');
        }
        $accessEmail = trim((string)($_POST['a_email'] ?? ''));
        $accessNow = (array)($now['access_person'] ?? []);
        $accessName = strtolower(trim((string)($accessNow['email'] ?? ''))) === strtolower($accessEmail) ? (string)($accessNow['name'] ?? '') : '';
        $r = ara_reem($code, 'PUT', '/settings', ['settings' => [
            'management' => array_map(static fn($e) => ['name' => $namesByEmail[strtolower($e)] ?? '', 'email' => $e], $emails),
            'access_person' => ['name' => $accessEmail !== '' ? $accessName : '', 'email' => $accessEmail],
            'scan_time' => (string)($_POST['scan_time'] ?? ''),
            'reminders' => $reminders,
            'then_management' => !empty($_POST['then_management']),
            'weekly_day' => (string)($_POST['weekly_day'] ?? ''),
            'overstay_rate' => $overstay['overstay_rate'],
            'overstay_compensation' => $overstay['overstay_compensation'],
            'skip_units' => preg_split('/\s*,\s*/', trim((string)($_POST['skip_units'] ?? '')), -1, PREG_SPLIT_NO_EMPTY),
            'quiet_days' => array_values((array)($_POST['quiet_days'] ?? [])),
            'quiet_dates' => array_values(array_filter(array_map('trim', (array)($_POST['quiet_dates'] ?? [])), static fn($d) => $d !== '')),
            // not on this screen: kept as they are
            'start_days' => $now['start_days'],
            'weekly_time' => $now['weekly_time'],
        ] + ['send_to_guests' => !empty($_POST['send_to_guests'])]]);
        header('Location: ' . $self . '?msg=' . urlencode($r['changes'] ? 'Saved.' : 'Nothing changed.'));
        exit;
    } catch (AraError $e) {
        $error = $e->getMessage();
    }
}
$success = !$error && in_array($_GET['msg'] ?? '', ['Saved.', 'Nothing changed.'], true) ? $_GET['msg'] : '';

$fUnit = trim((string)($_GET['unit'] ?? ''));
$fFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? $_GET['from'] : '';
$fTo = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? $_GET['to'] : '';

$cfg = null;
$hist = null;
$loadError = '';
try {
    $cfg = ara_reem($code, 'GET', '/settings');
    if ($tab === 'history') {
        $hist = ara_reem($code, 'GET', '/history?' . http_build_query(array_filter(['unit' => $fUnit, 'from' => $fFrom, 'to' => $fTo])));
    }
} catch (AraError $e) {
    $loadError = $e->getMessage();
}

ars_shell_begin([
    'title' => 'Renewal Agent',
    'breadcrumbs' => [['label' => 'ARS', 'href' => 'index.php'], ['label' => 'Settings', 'href' => 'settings.php'], ['label' => 'Renewal Agent']],
    'legacy_bootstrap' => true,
]);
?>
<?php if ($success): ?>
    <div class="alert alert-success alert-dismissible fade show py-2"><?= h($success) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="alert alert-danger alert-dismissible fade show py-2"><?= h($error) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
<?php endif; ?>
<?php if ($loadError): ?>
    <div class="alert alert-danger py-2"><?= h($loadError) ?></div>
<?php ars_shell_end(); return; endif; ?>

<ul class="nav nav-tabs mb-3">
    <li class="nav-item"><a class="nav-link<?= $tab === 'settings' ? ' active' : '' ?>" href="<?= $self ?>">Settings</a></li>
    <li class="nav-item"><a class="nav-link<?= $tab === 'history' ? ' active' : '' ?>" href="<?= $self ?>?tab=history">History</a></li>
</ul>

<?php if ($tab === 'settings'):
    $s = $cfg['settings'];
    $canEdit = !empty($cfg['canEdit']);
    $dis = $canEdit ? '' : ' disabled';
    $emails = array_column($s['management'], 'email');
    if (!$emails) {
        $emails = [''];
    }
    $every = (int)($s['reminders'][0] ?? 2);
    $times = count($s['reminders']);
?>
<form method="post" class="card" style="max-width:560px">
    <?= csrf_field() ?>
    <div class="card-body">
        <?php if (!$canEdit): ?><div class="alert alert-secondary py-2 small">Only the Reem master can change these.</div><?php endif; ?>

        <div class="form-check form-switch mb-1">
            <input class="form-check-input" type="checkbox" role="switch" name="send_to_guests" id="send_to_guests" value="1"<?= !empty($s['send_to_guests']) ? ' checked' : '' ?><?= $dis ?>>
            <label class="form-check-label fw-semibold" for="send_to_guests">Renewal emails to guests from Reem</label>
        </div>
        <div class="small text-muted mb-3">
            <?= !empty($s['send_to_guests']) ? '<span class="text-success fw-semibold">On</span>: the ask and the reminders go to the guest.' : '<span class="fw-semibold">Off</span>: Reem writes them and keeps them on the stay, marked not sent. Staff can send them themselves.' ?>
            <?php if (empty($cfg['sending'])): ?><br>On this copy no email goes out whatever this says.<?php endif; ?>
        </div>

        <label class="form-label fw-semibold mb-1">Management emails</label>
        <div id="mgmt">
            <?php foreach ($emails as $e): ?>
            <input class="form-control form-control-sm mb-1" name="m_email[]" type="email" maxlength="160" placeholder="name@company.com" value="<?= h($e) ?>"<?= $dis ?>>
            <?php endforeach; ?>
        </div>
        <?php if ($canEdit): ?><button type="button" class="btn btn-link btn-sm p-0" onclick="araAdd('mgmt')">+ Add</button><?php endif; ?>

        <label class="form-label fw-semibold mb-1 mt-3 d-block">Access-code person</label>
        <input class="form-control form-control-sm" name="a_email" type="email" maxlength="160" placeholder="name@company.com" value="<?= h($s['access_person']['email']) ?>"<?= $dis ?>>

        <label class="form-label fw-semibold mb-1 mt-3 d-block">Daily scan time</label>
        <input class="form-control form-control-sm" style="max-width:140px" type="time" name="scan_time" value="<?= h($s['scan_time']) ?>"<?= $dis ?>>

        <label class="form-label fw-semibold mb-1 mt-3 d-block">Remind</label>
        <div class="d-flex flex-wrap align-items-center gap-2 small">
            every <input class="form-control form-control-sm" style="width:70px" type="number" min="1" max="14" name="every" value="<?= $every ?>"<?= $dis ?>> days,
            <input class="form-control form-control-sm" style="width:70px" type="number" min="0" max="5" name="times" value="<?= $times ?>"<?= $dis ?>> times,
            <span class="form-check m-0">
                <input class="form-check-input" type="checkbox" name="then_management" id="then_mgmt" value="1"<?= $s['then_management'] ? ' checked' : '' ?><?= $dis ?>>
                <label class="form-check-label" for="then_mgmt">then tell management</label>
            </span>
        </div>
        <?php if (count(array_unique(array_map('intval', $s['reminders']))) > 1): ?>
        <div class="small text-muted mt-1">Now: <?= h(implode(', then ', array_map(static fn($d, $i) => (int)$d . ($i === 0 ? ' days after asking' : ''), $s['reminders'], array_keys($s['reminders'])))) ?>. Leave the boxes as they are to keep it; change them to replace it with an even schedule.</div>
        <?php endif; ?>

        <label class="form-label fw-semibold mb-1 mt-3 d-block">Weekly summary</label>
        <select class="form-select form-select-sm" style="max-width:180px" name="weekly_day"<?= $dis ?>>
            <?php foreach (array_merge($cfg['weekdays'], ['Off']) as $d): ?>
            <option value="<?= h($d) ?>"<?= $s['weekly_day'] === $d ? ' selected' : '' ?>><?= h($d) ?></option>
            <?php endforeach; ?>
        </select>

        <label class="form-label fw-semibold mb-1 mt-3 d-block">Overstay charges</label>
        <div class="d-flex flex-wrap align-items-center gap-2 small">
            AED <input class="form-control form-control-sm" style="width:90px" type="number" min="0" max="100000" step="1" name="overstay_rate" value="<?= (int)$s['overstay_rate'] ?>"<?= $dis ?>> a day
            + AED <input class="form-control form-control-sm" style="width:90px" type="number" min="0" max="100000" step="1" name="overstay_compensation" value="<?= (int)$s['overstay_compensation'] ?>"<?= $dis ?>> a day compensation
        </div>
        <div class="small text-muted">A guest's own contract decides what applies to them.</div>

        <label class="form-label fw-semibold mb-1 mt-3 d-block">Units to skip</label>
        <input class="form-control form-control-sm" name="skip_units" maxlength="2000" placeholder="e.g. 212, 410" value="<?= h(implode(', ', $s['skip_units'])) ?>"<?= $dis ?>>
        <div class="small text-muted">Never asked or reminded. Separate with commas.</div>

        <label class="form-label fw-semibold mb-1 mt-3 d-block">Quiet days</label>
        <div class="small">
            <?php foreach ($cfg['weekdays'] as $d): ?>
            <span class="form-check form-check-inline">
                <input class="form-check-input" type="checkbox" name="quiet_days[]" id="qd_<?= h($d) ?>" value="<?= h($d) ?>"<?= in_array($d, $s['quiet_days'], true) ? ' checked' : '' ?><?= $dis ?>>
                <label class="form-check-label" for="qd_<?= h($d) ?>"><?= h(substr($d, 0, 3)) ?></label>
            </span>
            <?php endforeach; ?>
        </div>
        <div class="small text-muted mt-1">Holidays</div>
        <div id="qdates" class="d-flex flex-wrap gap-1">
            <?php foreach (array_merge($s['quiet_dates'], ['']) as $d): ?>
            <input class="form-control form-control-sm" style="width:150px" type="date" name="quiet_dates[]" value="<?= h($d) ?>"<?= $dis ?>>
            <?php endforeach; ?>
        </div>
        <?php if ($canEdit): ?><button type="button" class="btn btn-link btn-sm p-0" onclick="araAdd('qdates')">+ Add holiday</button><?php endif; ?>
        <div class="small text-muted">No reminders to guests on these days; they go on the next day.</div>
    </div>
    <?php if ($canEdit): ?>
    <div class="card-footer"><button type="submit" class="btn btn-primary btn-sm">Save</button></div>
    <?php endif; ?>
</form>
<script>
function araAdd(id) {
    var box = document.getElementById(id), i = box.lastElementChild.cloneNode(true);
    i.value = '';
    box.appendChild(i);
    i.focus();
}
</script>

<?php else: ?>
<form method="get" class="row g-2 mb-3">
    <input type="hidden" name="tab" value="history">
    <div class="col-sm-4">
        <select class="form-select form-select-sm" name="unit">
            <option value="">All units</option>
            <?php foreach ($hist['units'] as $u): ?>
            <option value="<?= h($u) ?>"<?= $fUnit === (string)$u ? ' selected' : '' ?>><?= h($u) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-sm-3"><input class="form-control form-control-sm" type="date" name="from" value="<?= h($fFrom) ?>" title="From"></div>
    <div class="col-sm-3"><input class="form-control form-control-sm" type="date" name="to" value="<?= h($fTo) ?>" title="To"></div>
    <div class="col-sm-2 d-flex gap-1"><button class="btn btn-sm btn-outline-primary">Show</button><?php if ($fUnit || $fFrom || $fTo): ?><a class="btn btn-sm btn-link" href="<?= $self ?>?tab=history">Clear</a><?php endif; ?></div>
</form>
<?php if (!$hist['events']): ?>
    <div class="text-muted small">Nothing yet.</div>
<?php else: ?>
<div class="table-responsive">
<table class="table table-sm align-top small mb-0">
    <thead><tr><th style="width:130px">Date / time</th><th>Unit</th><th>Guest</th><th>What happened</th><th>By</th></tr></thead>
    <tbody>
    <?php foreach ($hist['events'] as $e): ?>
        <tr>
            <td class="text-nowrap"><?= h(ara_when($e['created_at'])) ?></td>
            <td><?= h($e['unit'] ?? '—') ?></td>
            <td><?= h($e['guest'] ?? '—') ?></td>
            <td>
                <?php if (!empty($e['body'])): ?>
                    <details><summary><?= h($e['title']) ?></summary><div style="white-space:pre-wrap" class="text-muted mt-1"><?= h($e['body']) ?></div></details>
                <?php else: ?><?= h($e['title']) ?><?php endif; ?>
            </td>
            <td class="text-nowrap"><?= h($e['by_name'] ?: ($e['kind'] === 'in' ? 'Guest' : 'Reem')) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php if (count($hist['events']) >= 500): ?><div class="small text-muted mt-2">Showing the newest 500. Narrow it with the filters.</div><?php endif; ?>
<?php endif; ?>
<?php endif; ?>
<script>
if (window.location.search.indexOf('msg=') !== -1) {
    var url = new URL(window.location);
    url.searchParams.delete('msg');
    window.history.replaceState({}, '', url);
}
</script>
<?php ars_shell_end(); ?>

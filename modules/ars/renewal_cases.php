<?php
/**
 * ARS → Renewals by Gmail: the stages table, the switches, the next 5 to be emailed, and the send history.
 */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/includes/ars_helpers.php';
require_once __DIR__ . '/includes/ars_shell.php';
require_once __DIR__ . '/includes/ars_renewal_flow.php';

$cid = arsPageAuth($conn);
$userId = current_user_id();
$self = 'renewal_cases.php';
arf_ensure($conn);

$notes = [];
$error = (string)($_GET['err'] ?? '');
if (($_GET['msg'] ?? '') === 'connected') {
    $notes[] = 'Gmail connected.';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $do = (string)($_POST['do'] ?? '');
    $caseId = (int)($_POST['case_id'] ?? 0);
    try {
        $ca = explode('|', (string)($_POST['case_action'] ?? ''));
        if (count($ca) === 2 && in_array($ca[0], ['renew', 'declined'], true)) {
            $_POST['do'] = $do = $ca[0];
            $_POST['case_id'] = $caseId = (int)$ca[1];
        }
        $pa = explode('|', (string)($_POST['pause_action'] ?? ''));
        if (count($pa) === 2 && in_array($pa[0], ['pause', 'resume', 'resume_terms'], true)) {
            $pbid = (int)$pa[1];
            if ($pa[0] === 'resume_terms') {
                $agreed = arf_contract_input(['rent' => $_POST['t_rent'][$pbid] ?? '', 'deposit' => $_POST['t_deposit'][$pbid] ?? '',
                    'start' => $_POST['t_start'][$pbid] ?? '', 'end' => $_POST['t_end'][$pbid] ?? '']);
                arf_set_terms($conn, $cid, $pbid, $agreed);
            } elseif ($pa[0] === 'resume') {
                arf_set_terms($conn, $cid, $pbid, null);
            }
            arf_set_pause($conn, $cid, $pbid, $pa[0] === 'pause');
            $notes[] = $pa[0] === 'pause' ? 'Paused: no automatic email goes to this tenant until you resume.'
                : ($pa[0] === 'resume_terms' ? 'Resumed with the agreed price and dates: if the tenant now says yes, the contract is queued with these figures.' : 'Resumed at the standard terms: automatic emails can go to this tenant again.');
            $do = '';
            $caseId = 0;
        }
        $ma = explode('|', (string)($_POST['mail_action'] ?? ''));
        if (count($ma) === 3 && in_array($ma[0], ['test', 'draft'], true) && in_array($ma[2], ['first', 'reminder'], true)) {
            $mb = arf_booking($conn, $cid, (int)$ma[1]);
            if (!$mb) {
                throw new RuntimeException('Booking not found.');
            }
            $notes[] = $ma[0] === 'test' ? arf_test_mail($conn, $cid, $mb, $ma[2], true, $userId)
                : arf_dispatch($conn, $cid, $mb, $ma[2], false, $userId);
        } elseif ($do === 'settings') {
            foreach (['days_before' => [1, 60], 'reminder_days' => [1, 30]] as $k => [$lo, $hi]) {
                arf_set_setting($conn, $cid, $k, (string)max($lo, min($hi, (int)($_POST[$k] ?? ARF_DEFAULTS[$k]))));
            }
            $notes[] = 'Settings saved.';
        } elseif ($do === 'wording') {
            foreach (['first', 'reminder', 'contract'] as $k) {
                $sub = trim((string)($_POST['subj_' . $k] ?? ''));
                $body = trim(str_replace("\r", '', (string)($_POST['body_' . $k] ?? '')));
                if ($sub === '' || $body === '') {
                    throw new RuntimeException('The subject and the text cannot be empty.');
                }
                $std = arf_default_templates()[$k];
                // Same as the standard wording = keep using the standard one.
                arf_set_setting($conn, $cid, 'tpl_' . $k . '_subject', $sub === $std[0] ? '' : $sub);
                arf_set_setting($conn, $cid, 'tpl_' . $k . '_body', $body === str_replace("\r", '', $std[1]) ? '' : $body);
            }
            $notes[] = 'Wording saved. It is used for every email from now on.';
        } elseif ($do === 'wording_reset') {
            foreach (['first', 'reminder', 'contract'] as $k) {
                arf_set_setting($conn, $cid, 'tpl_' . $k . '_subject', '');
                arf_set_setting($conn, $cid, 'tpl_' . $k . '_body', '');
            }
            $notes[] = 'Back to the standard wording.';
        } elseif ($do === 'toggle') {
            $on = arf_setting($conn, $cid, 'auto_on') !== '1';
            arf_set_setting($conn, $cid, 'auto_on', $on ? '1' : '0');
            if ($on) {
                arf_set_setting($conn, $cid, 'auto_by', (string)$userId); // whose Reem login reads the replies when the cron runs
            }
            $notes[] = $on ? 'Automatic is ON: the ticked tenants get their emails by themselves.' : 'Automatic is OFF: nothing is sent by itself.';
        } elseif ($do === 'auto') {
            arf_save_selected($conn, $cid, (array)($_POST['bookings'] ?? []));
            $notes[] = 'Saved. The ticked tenants will get their next email automatically.';
        } elseif ($do === 'test') {
            // A sample renewal contract to the ARS inbox only, never to a guest.
            $mode = ($_POST['mode'] ?? '') === 'draft' ? 'draft' : 'send';
            $bookingId = (int)($_POST['booking_id'] ?? 0);
            $b = $bookingId ? arf_booking($conn, $cid, $bookingId) : null;
            if (!$b) {
                throw new RuntimeException('Pick a booking for the sample contract.');
            }
            $pdf = '';
            $subject = 'TEST - ARS renewal contract';
            try {
                $pdf = arf_contract_pdf($conn, $cid, $b);
                $att = [['path' => $pdf, 'name' => 'ARS_renewal_contract_TEST.pdf']];
                $html = '<p>Dear Guest,</p><p>This is a <b>test</b> email from the ARS renewal agent. Attached is a sample renewal contract.</p><p>ARS Holiday Homes</p>';
                $gid = $mode === 'draft' ? agm_draft(AGM_TEST_TO, $subject, $html, $att) : agm_send(AGM_TEST_TO, $subject, $html, $att);
                agm_log($conn, $cid, $bookingId, $mode === 'draft' ? 'test_draft' : 'test_send', AGM_TEST_TO, $subject, 'ARS_renewal_contract_TEST.pdf', $gid, null, $userId);
                $notes[] = $mode === 'draft' ? 'Test draft saved in Gmail Drafts.' : 'Test email sent to ' . AGM_TEST_TO . '.';
            } catch (Throwable $e) {
                agm_log($conn, $cid, $bookingId, $mode === 'draft' ? 'test_draft' : 'test_send', AGM_TEST_TO, $subject, null, null, $e->getMessage(), $userId);
                throw $e;
            } finally {
                if ($pdf && is_file($pdf)) {
                    @unlink($pdf);
                }
            }
        } elseif ($do === 'sync') {
            $notes = arf_sync_gmail($conn, $cid);
        } elseif ($do === 'run') {
            $notes = arf_run($conn, $cid, true, $userId);
        } elseif ($caseId) {
            $st = $conn->prepare('SELECT * FROM ars_renewal_case WHERE id = ? AND company_id = ?');
            $st->execute([$caseId, $cid]);
            $c = $st->fetch(PDO::FETCH_ASSOC);
            if (!$c) {
                throw new RuntimeException('Case not found.');
            }
            if ($do === 'send_now') {
                if (!in_array($c['stage'], ['first_draft', 'reminder_draft', 'contract_draft'], true) || !$c['draft_id']) {
                    throw new RuntimeException('There is no draft to send.');
                }
                agm_send_draft((string)$c['draft_id']);
                agm_log($conn, $cid, (int)$c['booking_id'], 'send', $c['to_email'], 'Draft sent from saifsys', null, (string)$c['draft_id'], null, $userId);
                arf_mark_sent($conn, $caseId, $cid);
                $notes[] = 'Sent.';
            } elseif ($do === 'mark_sent') {
                arf_mark_sent($conn, $caseId, $cid);
                $notes[] = 'Marked as sent.';
            } elseif ($do === 'renew') {
                $b = arf_booking($conn, $cid, (int)$c['booking_id']);
                $over = arf_contract_input(['rent' => $_POST['c_rent'][$caseId] ?? '', 'deposit' => $_POST['c_deposit'][$caseId] ?? '',
                    'start' => $_POST['c_start'][$caseId] ?? '', 'end' => $_POST['c_end'][$caseId] ?? '']);
                $notes[] = arf_dispatch($conn, $cid, $b, 'contract', false, $userId, $over);
                $notes[] = arf_open_reem_case($conn, $userId, (int)$c['booking_id']);
            } elseif (in_array($do, ['signed', 'paid', 'declined'], true)) {
                arf_set_stage($conn, $caseId, $cid, $do);
                $notes[] = 'Updated.';
                if ($do === 'declined') {
                    $notes[] = arf_open_reem_case($conn, $userId, (int)$c['booking_id']);
                }
            }
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$set = [];
foreach (array_keys(ARF_DEFAULTS) as $k) {
    $set[$k] = arf_setting($conn, $cid, $k);
}
$cases = $conn->prepare("SELECT c.*, b.check_in, b.check_out, b.total_amount, b.deposit_amount, g.first_name, g.last_name, u.unit_number
    FROM ars_renewal_case c JOIN ars_bookings b ON b.id = c.booking_id
    LEFT JOIN ars_guests g ON g.id = b.guest_id LEFT JOIN re_units u ON u.id = b.unit_id
    WHERE c.company_id = ? ORDER BY b.check_out ASC");
$cases->execute([$cid]);
$cases = $cases->fetchAll(PDO::FETCH_ASSOC);
$upcoming = arf_upcoming($conn, $cid, 5);
$picked = array_flip(arf_selected($conn, $cid));
$stays = $conn->prepare("SELECT b.id AS booking_id, b.unit_id, u.unit_number, b.check_in, b.check_out, b.total_amount, b.deposit_amount, g.first_name, g.last_name, g.email,
        c.id AS case_id, c.thread_id, c.stage, c.first_at, c.replied_at, c.contract_at, c.reply_intent, c.queued_for, c.queued_contract
    FROM ars_bookings b LEFT JOIN ars_guests g ON g.id = b.guest_id LEFT JOIN re_units u ON u.id = b.unit_id
    LEFT JOIN ars_renewal_case c ON c.booking_id = b.id
    WHERE b.company_id = ? AND b.status IN ('confirmed','checked_in') AND b.check_out >= CURDATE()
    ORDER BY b.check_out ASC, u.unit_number + 0");
$stays->execute([$cid]);
$stays = $stays->fetchAll(PDO::FETCH_ASSOC);
$connected = false;
$setupError = '';
try {
    agm_client();
    $connected = agm_connected();
} catch (Throwable $e) {
    $setupError = $e->getMessage();
}
$bookingsList = $connected ? arc_bookings($conn, $cid) : [];
$logRows = $conn->prepare('SELECT * FROM ars_renewal_log WHERE company_id = ? ORDER BY id DESC LIMIT 50');
$logRows->execute([$cid]);
$logRows = $logRows->fetchAll(PDO::FETCH_ASSOC);

$pausedSet = array_flip(arf_paused_ids($conn, $cid));
$termsMap = arf_all_terms($conn, $cid);
$canPause = static fn(array $st): bool => !in_array($st['stage'], ['contract_sent', 'contract_draft', 'signed', 'paid', 'declined'], true);
/** The agreed figures for the contract, prefilled with the current ones. Names are arrays keyed by the case id. */
$renewFields = function (array $row, int $caseId): string {
    $d = arf_contract_defaults($row);
    $f = static fn(string $name, string $label, string $val, string $type = 'text', string $w = '110px') =>
        '<label class="small d-flex flex-column mb-0">' . $label . '<input type="' . $type . '" name="' . $name . '[' . $caseId . ']" value="' . h($val)
        . '" class="form-control form-control-sm" style="width:' . $w . '"></label>';
    return '<div class="d-flex flex-wrap gap-2 align-items-end">' . $f('c_rent', 'Rent (total)', $d['rent']) . $f('c_deposit', 'Deposit', $d['deposit'])
        . $f('c_start', 'Contract from', $d['start'], 'date', '140px') . $f('c_end', 'Contract to', $d['end'], 'date', '140px') . '</div>';
};
$btn = function (string $do, int $id, string $label, string $cls = 'btn-outline-primary') use ($self): string {
    return '<form method="post" class="d-inline">' . csrf_field_html() . '<input type="hidden" name="do" value="' . $do . '"><input type="hidden" name="case_id" value="' . $id
        . '"><button class="btn btn-sm ' . $cls . ' py-0">' . h($label) . '</button></form> ';
};
function csrf_field_html(): string
{
    ob_start();
    csrf_field();
    return (string)ob_get_clean();
}

$tabs = ['tenants' => 'Tenants', 'cases' => 'Cases', 'history' => 'History'];
$tab = (string)($_GET['tab'] ?? '');
if (!isset($tabs[$tab])) {
    $tab = !empty($_POST['case_id']) ? 'cases' : 'tenants';
}
$nPicked = count($picked);
$nextRun = ($nPicked && $set['auto_on'] === '1') ? date('D j M', strtotime(date('H') < 9 ? 'today' : 'tomorrow')) . ' 09:00' : ($set['auto_on'] === '1' ? 'Nobody ticked' : 'Automatic is off');

ars_shell_begin([
    'title' => 'Renewals by Gmail',
    'breadcrumbs' => [['label' => 'ARS', 'href' => 'index.php'], ['label' => 'Renewals by Gmail']],
    'legacy_bootstrap' => true,
]);
?>
<style>
.arf .tile{border:1px solid #e6e8ec;border-radius:12px;padding:14px 18px;background:#fff;height:100%}
.arf .tile .lbl{font-size:.72rem;letter-spacing:.04em;text-transform:uppercase;color:#7b8190;margin-bottom:4px}
.arf .tile .val{font-size:1.05rem;font-weight:600}
.arf .card{border:1px solid #e6e8ec;border-radius:12px;box-shadow:none}
.arf .table{font-size:.86rem;border:1px solid #d9dce2;margin-bottom:0}
.arf .table th{font-size:.7rem;letter-spacing:.04em;text-transform:uppercase;color:#5d6472;font-weight:600;background:#f3f4f7;padding:.4rem .6rem;border:1px solid #d9dce2;white-space:nowrap}
.arf .table td{padding:.3rem .6rem;border:1px solid #e3e5ea;vertical-align:middle}
.arf .table tbody tr:hover>td{background:#fafbfc}
.arf .stat{display:flex;flex-wrap:wrap;gap:.25rem .5rem;align-items:center}
.arf .badge{font-weight:500}
.arf .mailbox{margin:.4rem}
.arf .nav-tabs{margin-bottom:1.25rem}
.arf .mailbox{background:#f8f9fb;border:1px solid #e6e8ec;border-radius:8px;padding:14px 18px;font-size:.9rem}
</style>
<div class="arf">
<?php foreach ($notes as $n): ?><div class="alert alert-success py-2 mb-3"><?= h($n) ?></div><?php endforeach; ?>
<?php if ($error): ?><div class="alert alert-danger py-2 mb-3"><?= h($error) ?></div><?php endif; ?>
<?php if ($setupError): ?><div class="alert alert-danger py-2 mb-3"><?= h($setupError) ?></div><?php endif; ?>

<ul class="nav nav-tabs">
    <?php foreach ($tabs as $k => $label): ?>
        <li class="nav-item"><a class="nav-link<?= $tab === $k ? ' active' : '' ?>" href="<?= $self ?>?tab=<?= $k ?>"><?= h($label) ?></a></li>
    <?php endforeach; ?>
</ul>

<?php if ($tab === 'tenants'): ?>
<div class="row g-3 mb-4">
    <div class="col-6 col-lg-3"><div class="tile"><div class="lbl">Automatic</div><div class="val"><span class="badge bg-<?= $set['auto_on'] === '1' ? 'success' : 'secondary' ?>"><?= $set['auto_on'] === '1' ? 'ON' : 'OFF' ?></span></div><div class="small text-muted mt-1"><?= $nPicked ?> tenant<?= $nPicked === 1 ? '' : 's' ?> ticked</div></div></div>
    <div class="col-6 col-lg-3"><div class="tile"><div class="lbl">Next run</div><div class="val"><?= h($nextRun) ?></div><div class="small text-muted mt-1">Daily, by the server cron</div></div></div>
    <div class="col-6 col-lg-3"><div class="tile"><div class="lbl">Last run</div><div class="val"><?= $set['last_run_at'] ? h(substr($set['last_run_at'], 0, 16)) : 'Never' ?></div><div class="small text-muted mt-1 text-truncate" title="<?= h($set['last_run_note']) ?>"><?= h($set['last_run_note'] ?: ' ') ?></div></div></div>
    <div class="col-6 col-lg-3"><div class="tile"><div class="lbl">Gmail</div><div class="val"><?= $connected ? '<span class="text-success">Connected</span>' : '<span class="text-danger">Not connected</span>' ?></div><div class="small mt-1"><a href="gmail_callback.php?connect=1"><?= !$connected ? 'Connect Gmail' : (agm_can_read() ? 'Connect again' : 'Allow reading') ?></a></div></div></div>
</div>

<div class="card mb-3"><div class="card-body p-3 d-flex flex-wrap align-items-center gap-4">
<form method="post" onsubmit="return confirm('<?= $set['auto_on'] === '1' ? 'Turn automatic OFF? Nothing will be sent by itself.' : 'Turn automatic ON? At each 09:00 run the ticked tenants will really be emailed by Gmail: the 1st email, the reminder, and the renewal contract (listed in the report the day before) after a tenant replies that they want to renew.' ?>');"><?= csrf_field() ?><input type="hidden" name="do" value="toggle">
    <button class="btn btn-<?= $set['auto_on'] === '1' ? 'success' : 'outline-secondary' ?> fw-semibold px-4">Automatic: <?= $set['auto_on'] === '1' ? 'ON' : 'OFF' ?></button></form>
<form method="post" class="d-flex flex-wrap align-items-center gap-4"><?= csrf_field() ?><input type="hidden" name="do" value="settings">
    <label class="small d-flex align-items-center gap-2 mb-0">1st email <input type="number" name="days_before" value="<?= (int)$set['days_before'] ?>" class="form-control form-control-sm" style="width:70px" min="1" max="60"> days before check-out</label>
    <label class="small d-flex align-items-center gap-2 mb-0">Reminder after <input type="number" name="reminder_days" value="<?= (int)$set['reminder_days'] ?>" class="form-control form-control-sm" style="width:70px" min="1" max="30"> days</label>
    <button class="btn btn-sm btn-primary">Save settings</button>
</form>
<form method="post" class="ms-auto"><?= csrf_field() ?><input type="hidden" name="do" value="sync"><button class="btn btn-outline-primary fw-semibold px-4">Sync from Gmail</button></form></div></div>

<form method="post" class="card"><?= csrf_field() ?><input type="hidden" name="do" value="auto">
<div class="card-body p-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div><h6 class="mb-0">Tenants</h6>
            <div class="small text-muted">Tick a tenant and the agent sends their next email by itself, on the date shown. Untick to stop.</div></div>
        <div class="d-flex flex-wrap gap-2">
            <input type="search" id="stayFilter" class="form-control form-control-sm" style="width:180px" placeholder="Filter unit or tenant">
            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="document.querySelectorAll('.stay-row:not(.d-none) .auto-box').forEach(c=>c.checked=true)">Tick shown</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="document.querySelectorAll('.auto-box').forEach(c=>c.checked=false)">Untick all</button>
            <button class="btn btn-sm btn-primary">Save</button>
        </div>
    </div>
    <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr>
        <th style="width:44px;text-align:center">Auto</th><th>Unit</th><th>Tenant</th><th>Email address</th><th>Check-out</th><th>Email status</th><th class="text-end">Mail text</th></tr></thead><tbody>
    <?php foreach ($stays as $st):
        $isAuto = isset($picked[(int)$st['booking_id']]);
        $isPaused = isset($pausedSet[(int)$st['booking_id']]);
        $next = $isPaused ? ['kind' => null, 'date' => null, 'text' => 'Negotiating: paused'] : arf_next_email($conn, $cid, $st, $st['stage'] ? $st : null, true); // the date it would go, ticked or not
        $rid = 'mail' . (int)$st['booking_id'];
        $preview = null;
        // The mail text is shown for every tenant, ticked or not: what would go next.
        $pk = $next['kind'] ?: (!$st['stage'] ? 'first' : (($st['stage'] === 'first_sent' && !$st['replied_at']) ? 'reminder' : null));
        if ($pk) {
            $by = min(date('Y-m-d', strtotime(($next['date'] ?: date('Y-m-d')) . ' +' . (int)$set['reminder_days'] . ' days')), $st['check_out']);
            $preview = arf_email($conn, $cid, $pk, $st, $by);
        }
    ?>
        <tr class="stay-row"><td class="text-center"><input type="checkbox" class="form-check-input auto-box" name="bookings[]" value="<?= (int)$st['booking_id'] ?>"<?= $isAuto ? ' checked' : '' ?><?= $st['email'] ? '' : ' disabled title="No email on file"' ?>></td>
            <td><?= h($st['unit_number']) ?></td>
            <td><?= h(trim($st['first_name'] . ' ' . $st['last_name'])) ?></td>
            <td><?= $st['email'] ? h($st['email']) : '<span class="text-danger">no email</span>' ?></td>
            <td><?= h($st['check_out']) ?></td>
            <td><?php
                $nowH0 = (int)date('H');
                $dm = static fn($d) => date('j M', strtotime((string)$d));
                $lines = [];
                $stg = (string)$st['stage'];
                if (!$stg) {
                    $lines[] = '<span class="text-muted">1st email not sent yet</span>';
                } elseif (in_array($stg, ['first_sent', 'first_draft'], true)) {
                    $lines[] = '<span class="badge bg-primary">1st email ' . ($stg === 'first_sent' ? 'sent ' : 'drafted ') . $dm($st['first_at']) . '</span>';
                } elseif (in_array($stg, ['reminded', 'reminder_draft'], true)) {
                    $lines[] = '<span class="badge bg-primary">Reminder ' . ($stg === 'reminded' ? 'sent' : 'drafted') . '</span>';
                } elseif (in_array($stg, ['renew', 'contract_draft'], true)) {
                    $lines[] = '<span class="badge bg-success">Tenant said yes</span> contract draft ready, check and send it in Cases';
                } elseif ($stg === 'contract_sent') {
                    $lines[] = '<span class="badge bg-success">Contract sent' . ($st['contract_at'] ? ' ' . $dm($st['contract_at']) : '') . '</span>';
                } elseif ($stg === 'signed') {
                    $lines[] = '<span class="badge bg-success">Contract signed</span>';
                } elseif ($stg === 'paid') {
                    $lines[] = '<span class="badge bg-success">Paid</span>';
                } elseif ($stg === 'declined') {
                    $lines[] = '<span class="badge bg-secondary">Not renewing</span>';
                }
                if ($st['replied_at'] && in_array($stg, ['first_sent', 'reminded'], true)) {
                    $lines[] = '<span class="badge bg-info text-dark">Tenant replied ' . $dm($st['replied_at']) . '</span> ' . arf_intent_badge($st['reply_intent'] ?? null) . ' <span class="small text-muted">waiting for you</span>';
                    if (!empty($st['queued_for']) && !empty($st['queued_contract'])) {
                        $qo = (array)json_decode((string)$st['queued_contract'], true);
                        $lines[] = '<span class="badge bg-warning text-dark">Contract queued</span> <span class="small">goes out ' . date('D j M', strtotime((string)$st['queued_for'])) . ' 09:00 (rent ' . h($qo['rent'] ?? '') . ', ' . h($qo['start'] ?? '') . ' to ' . h($qo['end'] ?? '') . '). Untick, Negotiating or Not renewing stops it.</span>';
                    }
                }
                if ($isPaused) {
                    $lines[] = '<span class="badge bg-warning text-dark">Negotiating: automatic emails paused</span>';
                }
                if (!empty($termsMap[(int)$st['booking_id']])) {
                    $tm = $termsMap[(int)$st['booking_id']];
                    $lines[] = '<span class="badge bg-success">Agreed price saved</span> <span class="small">AED ' . h($tm['rent']) . ', ' . h($tm['start']) . ' to ' . h($tm['end']) . ': a "yes" is queued with these figures.</span>';
                }
                if ($next['kind']) {
                    $sendDay = max($next['date'], $nowH0 < 9 ? date('Y-m-d') : date('Y-m-d', strtotime('+1 day')));
                    $note = !$isAuto ? 'tick Auto to send it' : ($set['auto_on'] === '1' ? 'will send automatically' : 'Automatic is OFF');
                    $lines[] = '<span class="small">Next: <strong>' . ($next['kind'] === 'first' ? '1st email' : 'reminder') . ' on '
                        . h(date('D j M', strtotime($sendDay))) . ', 09:00</strong> <span class="' . (($isAuto && $set['auto_on'] === '1') ? 'text-success' : 'text-muted') . '">(' . $note . ')</span></span>';
                }
                echo '<div class="stat">' . implode('', $lines) . '</div>';
            ?></td>
            <?php $hasThread = $st['replied_at'] && $st['thread_id'] && in_array($st['stage'], ['first_sent', 'reminded'], true); ?>
            <td class="text-end text-nowrap"><?php if ($isPaused): ?><button type="button" class="btn btn-sm btn-warning py-0" data-bs-toggle="collapse" data-bs-target="#res<?= (int)$st['booking_id'] ?>" title="Let the automatic emails go to this tenant again">Resume</button> <?php endif; ?><?php if ($hasThread): ?><button type="button" class="btn btn-sm btn-info py-0" data-bs-toggle="collapse" data-bs-target="#thr<?= (int)$st['booking_id'] ?>">Show thread</button>
            <?php elseif ($preview): ?><button type="button" class="btn btn-sm btn-outline-secondary py-0" data-bs-toggle="collapse" data-bs-target="#<?= $rid ?>">Show</button><?php endif; ?></td></tr>
        <?php if ($isPaused): $rb = (int)$st['booking_id']; $rd0 = $termsMap[$rb] ?? arf_contract_defaults($st);
            $rf = static fn(string $n, string $l, string $v, string $t = 'text', string $w = '110px') => '<label class="small d-flex flex-column mb-0">' . $l . '<input type="' . $t . '" name="' . $n . '[' . $rb . ']" value="' . h($v) . '" class="form-control form-control-sm" style="width:' . $w . '"></label>'; ?>
        <tr class="stay-row-detail"><td colspan="7" class="p-0"><div class="collapse" id="res<?= $rb ?>"><div class="mailbox">
            <div class="small fw-semibold mb-1">Negotiation finished? Enter the price and dates you agreed. If the tenant then says yes, the contract goes out with these.</div>
            <div class="d-flex flex-wrap gap-2 align-items-end"><?= $rf('t_rent', 'Rent (total)', (string)$rd0['rent']) . $rf('t_deposit', 'Deposit', (string)$rd0['deposit']) . $rf('t_start', 'Contract from', (string)$rd0['start'], 'date', '140px') . $rf('t_end', 'Contract to', (string)$rd0['end'], 'date', '140px') ?></div>
            <div class="d-flex gap-2 mt-2">
                <button name="pause_action" value="resume_terms|<?= $rb ?>" class="btn btn-sm btn-warning" onclick="return confirm('Resume the automatic emails and keep this agreed price for the contract?');">Resume with these terms</button>
                <button name="pause_action" value="resume|<?= $rb ?>" class="btn btn-sm btn-outline-secondary" onclick="return confirm('Resume at the standard terms (the booking\'s own price)?');">Resume at the standard terms</button>
            </div></div></div></td></tr>
        <?php endif; ?>
        <?php if ($hasThread): ?>
        <tr class="stay-row-detail"><td colspan="7" class="p-0"><div class="collapse arf-thread" id="thr<?= (int)$st['booking_id'] ?>" data-url="ajax_renewal_thread.php?booking_id=<?= (int)$st['booking_id'] ?>"><div class="mailbox">
            <div class="thread-body small text-muted">Loading the conversation from Gmail...</div>
            <div class="mt-2 pt-2 border-top"><div class="small fw-semibold mb-1">If the tenant agreed, check what was agreed:</div><?= $renewFields($st, (int)$st['case_id']) ?></div>
            <div class="d-flex gap-2 mt-2">
                <button name="case_action" value="renew|<?= (int)$st['case_id'] ?>" class="btn btn-sm btn-success" onclick="return confirm('Make the renewal contract with these figures and save it as a Gmail draft?');">Tenant said yes: make contract</button>
                <button name="case_action" value="declined|<?= (int)$st['case_id'] ?>" class="btn btn-sm btn-outline-secondary" onclick="return confirm('Mark as not renewing?');">Not renewing</button>
                <?php if (!$isPaused): ?><button name="pause_action" value="pause|<?= (int)$st['booking_id'] ?>" class="btn btn-sm btn-outline-warning ms-auto" title="Pause the automatic emails to this tenant while you negotiate">Negotiating: pause automatic emails</button><?php endif; ?>
            </div></div></div></td></tr>
        <?php elseif ($preview): ?>
        <tr class="stay-row-detail"><td colspan="7" class="p-0"><div class="collapse" id="<?= $rid ?>"><div class="mailbox">
            <?php
                $nowH = (int)date('H');
                $runDay = $nowH < 9 ? date('Y-m-d') : date('Y-m-d', strtotime('+1 day'));
                $sendDay = ($next['date'] ?? null) ? max($next['date'], $runDay) : null;
                if (!$isAuto || !$next['kind']) {
                    $when = '<span class="text-muted">Not scheduled: tick this tenant to send it automatically.</span>';
                } else {
                    $when = '<strong>Goes out automatically on ' . h(date('D j M Y', strtotime($sendDay))) . ' at 09:00</strong>'
                        . ($set['auto_on'] === '1' ? '' : ' <span class="text-danger">(Automatic is OFF, so it will not go until you turn it ON)</span>');
                }
            ?>
            <div class="small mb-2"><?= $when ?></div>
            <div class="small text-muted mb-1">To: <?= h($st['email']) ?></div>
            <div class="fw-semibold mb-2"><?= h($preview[0]) ?></div>
            <?= $preview[1] ?>
            <div class="d-flex gap-2 mt-2 pt-2 border-top align-items-center">
                <button type="button" class="btn btn-sm btn-outline-dark" onclick="var w=document.getElementById('wording');bootstrap.Collapse.getOrCreateInstance(w,{toggle:false}).show();w.scrollIntoView({behavior:'smooth'})">Edit wording</button>
                <button name="mail_action" value="test|<?= (int)$st['booking_id'] ?>|<?= $pk ?>" class="btn btn-sm btn-outline-primary"<?= $connected ? '' : ' disabled' ?>>Send test mail to <?= h(AGM_TEST_TO) ?></button>
                <button name="mail_action" value="draft|<?= (int)$st['booking_id'] ?>|<?= $pk ?>" class="btn btn-sm btn-outline-secondary"<?= ($connected && $st['email']) ? '' : ' disabled' ?>>Save as draft in Gmail</button>
                <?php if (!$isPaused && $canPause($st)): ?><button name="pause_action" value="pause|<?= (int)$st['booking_id'] ?>" class="btn btn-sm btn-outline-warning ms-auto" title="Pause the automatic emails to this tenant while you negotiate">Negotiating: pause automatic emails</button><?php endif; ?>
            </div>
        </div></div></td></tr>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php if (!$stays): ?><tr><td colspan="7" class="text-muted py-4 text-center">No active stays.</td></tr><?php endif; ?>
    </tbody></table></div>
</div></form>
<script>document.querySelectorAll('.arf-thread').forEach(function (el) {
    el.addEventListener('show.bs.collapse', function () {
        if (el.dataset.loaded) { return; }
        el.dataset.loaded = '1';
        fetch(el.dataset.url, {credentials: 'same-origin'}).then(function (r) { return r.text(); })
            .then(function (t) { el.querySelector('.thread-body').innerHTML = t; })
            .catch(function () { el.querySelector('.thread-body').textContent = 'Could not load the conversation.'; });
    });
});
document.getElementById('stayFilter').addEventListener('input', function () {
    var q = this.value.toLowerCase();
    document.querySelectorAll('.stay-row').forEach(function (r) {
        var hide = q && r.textContent.toLowerCase().indexOf(q) < 0;
        r.classList.toggle('d-none', !!hide);
        var d = r.nextElementSibling; if (d && d.classList.contains('stay-row-detail')) { d.classList.toggle('d-none', !!hide); }
    });
});</script>
<div class="d-flex gap-2 mt-3">
    <form method="post" onsubmit="return confirm('Run now for the ticked tenants? They will really be emailed (1st email, reminder, and any contract already queued for today). New renewal replies are read and their contracts queued for the next run.');"><?= csrf_field() ?><input type="hidden" name="do" value="run"><button class="btn btn-outline-primary btn-sm">Run now for the ticked tenants</button></form>
</div>
<div class="mt-3"><button type="button" class="btn btn-sm btn-link px-0" data-bs-toggle="collapse" data-bs-target="#wording">Edit the email wording</button>
<div class="collapse" id="wording"><form method="post" class="card card-body p-3 mt-2"><?= csrf_field() ?><input type="hidden" name="do" value="wording">
    <div class="small text-muted mb-3">The text of the three emails, for every tenant. A blank line starts a new paragraph. Placeholders fill in by themselves:
        <?php foreach (ARF_PLACEHOLDERS as $ph => $what): ?><code><?= h($ph) ?></code> <?= h($what) ?>; <?php endforeach; ?>
        For a one-off change to one tenant, use "Save as draft in Gmail" and edit the draft there.</div>
    <?php foreach (['first' => '1st email', 'reminder' => 'Reminder', 'contract' => 'Contract email (the PDF is attached)'] as $k => $label): [$ts, $tb] = arf_template($conn, $cid, $k); ?>
        <div class="mb-3"><label class="fw-semibold small"><?= h($label) ?></label>
            <input type="text" name="subj_<?= $k ?>" value="<?= h($ts) ?>" class="form-control form-control-sm mb-1" placeholder="Subject">
            <textarea name="body_<?= $k ?>" rows="9" class="form-control form-control-sm"><?= h($tb) ?></textarea></div>
    <?php endforeach; ?>
    <div class="d-flex gap-2"><button class="btn btn-sm btn-primary">Save wording</button>
        <button class="btn btn-sm btn-outline-secondary" name="do" value="wording_reset" onclick="return confirm('Go back to the standard wording for all three emails?');">Back to standard</button></div>
</form></div></div>
<div class="mt-1"><button type="button" class="btn btn-sm btn-link px-0" data-bs-toggle="collapse" data-bs-target="#testMail">Send a test email</button>
<div class="collapse" id="testMail"><form method="post" class="card card-body p-3 mt-2"><?= csrf_field() ?><input type="hidden" name="do" value="test">
    <div class="small text-muted mb-2">A sample renewal contract, sent only to <?= h(AGM_TEST_TO) ?>.</div>
    <div class="d-flex flex-wrap gap-2">
    <select name="booking_id" class="form-select form-select-sm" style="max-width:420px" required>
        <option value="">Pick a booking</option>
        <?php foreach ($bookingsList as $bk): ?>
            <option value="<?= (int)$bk['id'] ?>"><?= h($bk['unit_number'] . ' · ' . trim($bk['first_name'] . ' ' . $bk['last_name']) . ' · ' . $bk['check_in'] . ' to ' . $bk['check_out']) ?></option>
        <?php endforeach; ?>
    </select>
    <button name="mode" value="send" class="btn btn-sm btn-primary"<?= $connected ? '' : ' disabled' ?>>Send test</button>
    <button name="mode" value="draft" class="btn btn-sm btn-outline-primary"<?= $connected ? '' : ' disabled' ?>>Save as draft</button></div>
</form></div></div>
<?php endif; ?>

<?php if ($tab === 'cases'): ?>
<div class="card"><div class="card-body p-3">
    <h6 class="mb-3">Renewal cases</h6>
    <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Tenant</th><th>Unit</th><th>Check-out</th><th>Stage</th><th>History</th><th class="text-end">Next step</th></tr></thead><tbody>
    <?php foreach ($cases as $c):
        $s = $c['stage'];
        $noReply = $s === 'reminded' && !$c['replied_at'] && $c['reminder_at'] && strtotime($c['reminder_at']) <= strtotime('-' . (int)$set['reminder_days'] . ' days');
        $dates = array_filter(['1st email' => $c['first_at'], 'Replied' => $c['replied_at'], 'Reminder' => $c['reminder_at'], 'Contract' => $c['contract_at'], 'Signed' => $c['signed_at'], 'Paid' => $c['paid_at']]);
    ?>
        <tr><td><?= h(trim($c['first_name'] . ' ' . $c['last_name'])) ?></td><td><?= h($c['unit_number']) ?></td><td><?= h($c['check_out']) ?></td>
            <td><span class="badge bg-<?= in_array($s, ['paid', 'signed'], true) ? 'success' : ($s === 'declined' ? 'secondary' : ($noReply ? 'danger' : 'primary')) ?>"><?= h(ARF_STAGES[$s] ?? $s) ?></span>
                <?= $c['replied_at'] ? '<span class="badge bg-info text-dark ms-1">Replied</span>' : '' ?><?= $noReply ? '<div class="small text-danger mt-1">No reply, call them</div>' : '' ?></td>
            <td class="small text-muted"><?php foreach ($dates as $k => $d) { echo h($k . ': ' . substr((string)$d, 5, 11)) . '<br>'; } ?></td>
            <td class="text-end">
            <?php if (str_ends_with($s, '_draft')): ?>
                <?= $btn('send_now', (int)$c['id'], 'Send now', 'btn-primary') ?><?= $btn('mark_sent', (int)$c['id'], 'I sent it from Gmail') ?>
            <?php elseif (in_array($s, ['first_sent', 'reminded', 'renew'], true)): ?>
                <button type="button" class="btn btn-sm btn-success py-0" data-bs-toggle="collapse" data-bs-target="#rn<?= (int)$c['id'] ?>">Tenant said yes</button><?= $btn('declined', (int)$c['id'], 'Not renewing', 'btn-outline-secondary') ?>
            <?php elseif ($s === 'contract_sent'): ?><?= $btn('signed', (int)$c['id'], 'Mark signed') ?>
            <?php elseif ($s === 'signed'): ?><?= $btn('paid', (int)$c['id'], 'Mark paid') ?>
            <?php endif; ?>
            <?php if (in_array($s, ['first_sent', 'reminded', 'renew'], true)): ?>
                <div class="collapse text-start mt-2" id="rn<?= (int)$c['id'] ?>"><form method="post" class="border rounded p-2 bg-light"><?= csrf_field() ?><input type="hidden" name="do" value="renew"><input type="hidden" name="case_id" value="<?= (int)$c['id'] ?>">
                    <div class="small fw-semibold mb-1">Check what was agreed:</div><?= $renewFields($c, (int)$c['id']) ?>
                    <button class="btn btn-sm btn-success mt-2" onclick="return confirm('Make the renewal contract with these figures and save it as a Gmail draft?');">Make contract</button></form></div>
            <?php endif; ?>
            </td></tr>
    <?php endforeach; ?>
    <?php if (!$cases): ?><tr><td colspan="6" class="text-muted py-4 text-center">No cases yet.</td></tr><?php endif; ?>
    </tbody></table></div>
    <div class="small text-muted mt-3">"Tenant said yes" makes the renewal contract and saves it as a Gmail draft. Check it, then press Send now. The contract is never sent without a person.</div>
</div></div>
<?php endif; ?>

<?php if ($tab === 'history'): ?>
<div class="card"><div class="card-body p-3">
    <h6 class="mb-3">Send history</h6>
    <div class="table-responsive"><table class="table table-sm"><thead><tr><th>When</th><th>Action</th><th>To</th><th>Subject</th><th>Status</th></tr></thead><tbody>
    <?php foreach ($logRows as $l): ?>
        <tr><td class="text-nowrap"><?= h($l['created_at']) ?></td><td><?= h(str_replace('_', ' ', $l['action'])) ?></td><td><?= h($l['to_email']) ?></td><td><?= h($l['subject']) ?></td>
            <td><?= $l['status'] === 'ok' ? '<span class="text-success">ok</span>' : '<span class="text-danger" title="' . h((string)$l['error']) . '">failed</span>' ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$logRows): ?><tr><td colspan="5" class="text-muted py-4 text-center">Nothing sent yet.</td></tr><?php endif; ?>
    </tbody></table></div>
</div></div>
<?php endif; ?>
</div>
<?php ars_shell_end(); ?>

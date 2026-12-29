<?php
/**
 * ARS → WhatsApp payments: what guests said they paid through Reem's WhatsApp agent, with the receipt.
 * Nothing is in the books until an admin taps Confirm here; then it is recorded as the booking page records
 * a payment, under that admin. Reject records nothing. Owner, Admin and ARS Core only.
 * The Date changes tab holds the date moves the agent could not make itself (other nights, or a paid booking):
 * the admin changes the booking on its own page, then taps Done here, or Refuses with a reason the guest is told.
 */
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/includes/ars_helpers.php';
require_once __DIR__ . '/includes/ars_permissions.php';
require_once __DIR__ . '/includes/ars_shell.php';
require_once __DIR__ . '/includes/ars_wa_payments.php';
require_once __DIR__ . '/includes/ars_wa_dates.php';
require_once __DIR__ . '/includes/ars_wa_observer.php';

$arsCompanyId = arsPageAuth($conn);
$userId = (int)current_user_id();
if (!ars_wa_can_confirm($conn, $userId)) {
    http_response_code(403);
    echo 'Only Owner, Admin or ARS Core can check WhatsApp payments.';
    exit;
}
ars_wa_payments_ensure($conn);
ars_wa_dates_ensure($conn);
ars_wa_observer_ensure($conn);
ars_wa_observer_fix_orphans($conn, $arsCompanyId);
$show = in_array($_GET['show'] ?? '', ['done', 'dates', 'dates_done', 'bookings', 'bookings_done'], true) ? $_GET['show'] : 'waiting';

$flash = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_verify();
    $waId = (int)($_POST['id'] ?? 0);
    $do = (string)($_POST['do'] ?? '');
    if ($do === 'bk_confirm') {
        [$ok, $msg] = ars_wa_booking_request_confirm($conn, $waId, $userId);
    } elseif ($do === 'bk_reject') {
        [$ok, $msg] = ars_wa_booking_request_reject($conn, $waId, $userId, (string)($_POST['reason'] ?? ''));
    } elseif ($do === 'dates_done' || $do === 'dates_refuse') {
        [$ok, $msg] = ars_wa_dates_decide($conn, $waId, $userId, $do === 'dates_done', (string)($_POST['reason'] ?? ''));
    } else {
        $hintRow = $conn->prepare('SELECT account_hint FROM ars_wa_payments WHERE id = ? AND company_id = ?');
        $hintRow->execute([$waId, $arsCompanyId]);
        $hint = (string)($hintRow->fetchColumn() ?: '');
        // A payment from WA Observer is checked against what the booking still owes right now, so two waiting
        // payments cannot together overpay it (the booking page's own check is not in this path).
        $over = null;
        if ($do !== 'reject') {
            $ow = $conn->prepare("SELECT b.* FROM ars_wa_payments w JOIN ars_bookings b ON b.id = w.booking_id
                WHERE w.id = ? AND w.company_id = ? AND w.status = 'waiting' AND w.source = 'observer'");
            $ow->execute([$waId, $arsCompanyId]);
            if ($ob = $ow->fetch(PDO::FETCH_ASSOC)) {
                $left = ars_wa_balance($conn, $ob)['balance'];
                if (round((float)($_POST['amount'] ?? 0), 2) - $left > 0.004) {
                    $over = 'AED ' . number_format((float)($_POST['amount'] ?? 0), 2) . ' is more than the balance of AED ' . number_format(max($left, 0), 2) . ' on ' . $ob['booking_number'] . '. Change the amount, or reject it.';
                }
            }
        }
        [$ok, $msg] = $over !== null ? [false, $over] : ($do === 'reject'
            ? ars_wa_payment_reject($conn, $waId, $userId, (string)($_POST['reason'] ?? ''))
            : ars_wa_payment_confirm($conn, $waId, $userId, $_POST));
        if ($ok && $do !== 'reject' && $hint !== '') {   // the next payment that says the same is one tap
            ars_wa_observer_learn($conn, $arsCompanyId, (string)($_POST['payment_method'] ?? ''), $hint, trim((string)($_POST['receipt_account_code'] ?? '')));
        }
    }
    $_SESSION['ars_wa_flash'] = [$ok, $msg];
    header('Location: wa_payments.php' . ($show !== 'waiting' ? '?show=' . $show : ''));
    exit;
}
if (!empty($_SESSION['ars_wa_flash'])) {
    $flash = $_SESSION['ars_wa_flash'];
    unset($_SESSION['ars_wa_flash']);
}

// Bookings WA Observer sent from the group, waiting for one Confirm (the booking then goes on the calendar).
$bookingRows = [];
if ($show === 'bookings' || $show === 'bookings_done') {
    $bq = $conn->prepare("SELECT r.*, b.booking_number, COALESCE(NULLIF(du.fullname,''), du.username) AS decided_name
        FROM ars_wa_booking_requests r
        LEFT JOIN ars_bookings b ON b.id = r.booking_id
        LEFT JOIN `user` du ON du.id = r.decided_by
        WHERE r.company_id = ? AND " . ($show === 'bookings_done' ? "r.status NOT IN ('waiting', 'confirming')" : "r.status IN ('waiting', 'confirming')") . "
        ORDER BY r.id " . ($show === 'bookings_done' ? 'DESC LIMIT 100' : 'ASC'));
    $bq->execute([$arsCompanyId]);
    $bookingRows = $bq->fetchAll(PDO::FETCH_ASSOC);
}
$waitingBookings = $conn->prepare("SELECT COUNT(*) FROM ars_wa_booking_requests WHERE company_id = ? AND status IN ('waiting', 'confirming')");
$waitingBookings->execute([$arsCompanyId]);
$waitingBookings = (int)$waitingBookings->fetchColumn();
$waitingPays = $conn->prepare("SELECT COUNT(*) FROM ars_wa_payments WHERE company_id = ? AND status = 'waiting'");
$waitingPays->execute([$arsCompanyId]);
$waitingPays = (int)$waitingPays->fetchColumn();

$dateRows = [];
if ($show === 'dates' || $show === 'dates_done') {
    $d = $conn->prepare("SELECT r.*, b.check_in AS now_check_in, b.check_out AS now_check_out, b.total_amount, b.status AS booking_status,
            g.first_name, g.last_name, u.unit_number, bd.name AS building_name, COALESCE(NULLIF(du.fullname,''), du.username) AS decided_name
        FROM ars_wa_date_requests r
        LEFT JOIN ars_bookings b ON b.id = r.booking_id
        LEFT JOIN ars_guests g ON g.id = r.guest_id
        LEFT JOIN re_units u ON u.id = b.unit_id
        LEFT JOIN re_buildings bd ON bd.id = u.building_id
        LEFT JOIN `user` du ON du.id = r.decided_by
        WHERE r.company_id = ? AND " . ($show === 'dates_done' ? "r.status <> 'waiting'" : "r.status = 'waiting'") . "
        ORDER BY r.id " . ($show === 'dates_done' ? 'DESC LIMIT 100' : 'ASC'));
    $d->execute([$arsCompanyId]);
    $dateRows = $d->fetchAll(PDO::FETCH_ASSOC);
}
$waitingDates = $conn->prepare("SELECT COUNT(*) FROM ars_wa_date_requests WHERE company_id = ? AND status = 'waiting'");
$waitingDates->execute([$arsCompanyId]);
$waitingDates = (int)$waitingDates->fetchColumn();
$s = $conn->prepare("SELECT w.*, g.first_name, g.last_name, u.unit_number, bd.name AS building_name, COALESCE(NULLIF(du.fullname,''), du.username) AS decided_name,
        q.guest_name AS req_guest, q.unit_label AS req_unit
    FROM ars_wa_payments w
    LEFT JOIN ars_wa_booking_requests q ON q.id = w.booking_request_id
    LEFT JOIN ars_bookings b ON b.id = w.booking_id
    LEFT JOIN ars_guests g ON g.id = w.guest_id
    LEFT JOIN re_units u ON u.id = b.unit_id
    LEFT JOIN re_buildings bd ON bd.id = u.building_id
    LEFT JOIN `user` du ON du.id = w.decided_by
    WHERE w.company_id = ? AND " . ($show === 'done' ? "w.status <> 'waiting'" : "w.status = 'waiting'") . "
    ORDER BY w.id " . ($show === 'done' ? 'DESC LIMIT 100' : 'ASC'));
$s->execute([$arsCompanyId]);
$rows = in_array($show, ['waiting', 'done'], true) ? $s->fetchAll(PDO::FETCH_ASSOC) : [];

// The cash/bank accounts saifsys offers for each method, as on the booking page.
$gl = ars_financial_gl_company_id($conn, $arsCompanyId);
$accounts = [];
foreach (ARS_WA_PAY_METHODS as $m) {
    $accounts[$m] = array_map(fn($o) => ['code' => (string)$o['account_code'], 'name' => (string)$o['account_name']], ars_receipt_account_options($conn, $gl, $m));
}
$methodLabel = ['bank_transfer' => 'Bank transfer', 'cash' => 'Cash', 'card' => 'Card', 'online' => 'Online', 'cheque' => 'Cheque'];

ars_shell_begin([
    'title' => 'WhatsApp payments',
    'breadcrumbs' => [['label' => 'ARS', 'href' => 'index.php'], ['label' => 'WhatsApp payments']],
    'legacy_bootstrap' => true,
]);
?>
<p class="text-muted small mb-3">Bookings and payments sent on WhatsApp (by guests through Reem, or from the group through WA Observer), with their receipt. Nothing is on the calendar or in the books until you confirm it here.</p>
<div class="mb-3">
    <a href="wa_payments.php?show=bookings" class="btn btn-sm me-1 <?= $show === 'bookings' ? 'btn-ars' : 'btn-outline-secondary' ?>">Bookings<?= $waitingBookings ? ' (' . $waitingBookings . ')' : '' ?></a>
    <a href="wa_payments.php?show=bookings_done" class="btn btn-sm me-2 <?= $show === 'bookings_done' ? 'btn-ars' : 'btn-outline-secondary' ?>">Bookings done</a>
    <a href="wa_payments.php" class="btn btn-sm <?= $show === 'waiting' ? 'btn-ars' : 'btn-outline-secondary' ?>">Waiting for check<?= $waitingPays ? ' (' . $waitingPays . ')' : '' ?></a>
    <a href="wa_payments.php?show=done" class="btn btn-sm <?= $show === 'done' ? 'btn-ars' : 'btn-outline-secondary' ?>">Done</a>
    <a href="wa_payments.php?show=dates" class="btn btn-sm ms-2 <?= $show === 'dates' ? 'btn-ars' : 'btn-outline-secondary' ?>">Date changes<?= $waitingDates ? ' (' . $waitingDates . ')' : '' ?></a>
    <a href="wa_payments.php?show=dates_done" class="btn btn-sm <?= $show === 'dates_done' ? 'btn-ars' : 'btn-outline-secondary' ?>">Date changes done</a>
</div>
<?php if ($flash): ?>
<div class="alert alert-<?= $flash[0] ? 'success' : 'danger' ?>"><?= h($flash[1]) ?></div>
<?php endif; ?>

<?php if (in_array($show, ['waiting', 'done'], true) && !$rows): ?>
<div class="ars-card"><div class="card-body text-center text-muted py-4"><?= $show === 'done' ? 'Nothing checked yet.' : 'No payments waiting.' ?></div></div>
<?php endif; ?>
<?php if (in_array($show, ['dates', 'dates_done'], true) && !$dateRows): ?>
<div class="ars-card"><div class="card-body text-center text-muted py-4"><?= $show === 'dates_done' ? 'None dealt with yet.' : 'No date changes waiting.' ?></div></div>
<?php endif; ?>

<?php if (in_array($show, ['bookings', 'bookings_done'], true) && !$bookingRows): ?>
<div class="ars-card"><div class="card-body text-center text-muted py-4"><?= $show === 'bookings_done' ? 'No bookings dealt with yet.' : 'No bookings waiting.' ?></div></div>
<?php endif; ?>

<?php foreach ($bookingRows as $r):
    $q = json_decode((string)$r['payload'], true) ?: [];
    $isWaiting = in_array($r['status'], ['waiting', 'confirming'], true);
    $free = true; $busy = [];
    $guestFound = null;
    if ($isWaiting) {
        $conf = ars_wa_booking_conflicts($conn, (int)$r['unit_id'], $r['check_in'], $r['check_out'], (string)($q['internal_notes'] ?? ''));
        $busy = array_merge($conf['unavailable'], $conf['same_code']);
        $free = !$busy;
        $guestFound = ars_wa_booking_find_guest($conn, $arsCompanyId, (string)$r['guest_phone'], (string)$r['guest_email']);
    }
?>
<div class="ars-card mb-3">
    <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
            <div>
                <span class="fw-semibold"><?= h($r['guest_name']) ?></span>
                <?= $r['guest_phone'] ? ' · ' . h($r['guest_phone']) : '' ?><?= $r['guest_email'] ? ' · ' . h($r['guest_email']) : '' ?>
                <div class="small text-muted"><?= h($r['unit_label']) ?> · sent <?= h($r['created_at']) ?></div>
            </div>
            <div class="text-end">
                <div class="fw-semibold"><?= h($r['check_in']) ?> → <?= h($r['check_out']) ?> (<?= (int)$r['nights'] ?> nights)</div>
                <div class="small text-muted"><?= h((string)$r['amount_text']) ?><?= $r['num_guests'] ? ' · ' . (int)$r['num_guests'] . ' guests' : '' ?></div>
            </div>
        </div>
        <?php if (!empty($q['internal_notes'])): ?><div class="small mb-2">Notes: <?= nl2br(h((string)$q['internal_notes'])) ?></div><?php endif; ?>
        <?php if ($isWaiting): ?>
        <div class="small mb-2">
            <?php if ($free): ?><span class="badge bg-success">Unit is free for these nights</span>
            <?php else: ?><span class="badge bg-danger">Not free: <?= h(implode(', ', $busy)) ?></span><?php endif; ?>
            <?= $guestFound ? '<span class="badge bg-secondary">Guest already in saifsys</span>' : '<span class="badge bg-info text-dark">New guest</span>' ?>
        </div>
        <div class="d-flex flex-wrap gap-2 align-items-start">
            <?php if ($free): ?>
            <form method="post">
                <?php csrf_field(); ?>
                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="do" value="bk_confirm">
                <button class="btn btn-ars btn-sm" onclick="return confirm('Create this booking and put it on the calendar?')">Confirm booking</button>
            </form>
            <?php endif; ?>
            <form method="post" class="d-flex gap-2 flex-grow-1">
                <?php csrf_field(); ?>
                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="do" value="bk_reject">
                <input name="reason" placeholder="Why it is rejected" class="form-control form-control-sm" required minlength="3" style="max-width:340px">
                <button class="btn btn-outline-danger btn-sm">Reject</button>
            </form>
        </div>
        <?php else: ?>
        <div class="small">
            <span class="badge bg-<?= $r['status'] === 'confirmed' ? 'success' : 'secondary' ?>"><?= $r['status'] === 'confirmed' ? 'Booked' : 'Rejected' ?></span>
            <?php if ($r['booking_id']): ?><a href="booking_view.php?id=<?= (int)$r['booking_id'] ?>"><?= h($r['booking_number']) ?></a><?php endif; ?>
            by <?= h($r['decided_name'] ?? '—') ?> on <?= h($r['decided_at']) ?><?= $r['reject_reason'] ? ' · ' . h($r['reject_reason']) : '' ?>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php endforeach; ?>

<?php foreach ($dateRows as $r):
    $guest = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));
    $moved = substr((string)$r['now_check_in'], 0, 10) === $r['new_check_in'] && substr((string)$r['now_check_out'], 0, 10) === $r['new_check_out'];
?>
<div class="ars-card mb-3">
    <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
            <div>
                <a href="booking_view.php?id=<?= (int)$r['booking_id'] ?>" class="fw-semibold"><?= h($r['booking_number']) ?></a>
                · <?= h($guest ?: 'Guest') ?> · +<?= h($r['wa_phone']) ?>
                <div class="small text-muted"><?= h(trim(($r['building_name'] ?? '') . ' ' . ($r['unit_number'] ?? ''))) ?> · asked <?= h($r['created_at']) ?> · booking <?= h($r['booking_status'] ?? '—') ?>, AED <?= number_format((float)($r['total_amount'] ?? 0), 2) ?></div>
            </div>
            <div class="text-end small">
                <div>Now: <?= h($r['old_check_in']) ?> → <?= h($r['old_check_out']) ?> (<?= (int)$r['old_nights'] ?> nights)</div>
                <div class="fw-semibold">Wants: <?= h($r['new_check_in']) ?> → <?= h($r['new_check_out']) ?> (<?= (int)$r['new_nights'] ?> nights)</div>
                <div class="text-muted"><?= $r['why'] === 'nights_change' ? 'Number of nights changes: you decide the price' : 'Booking already paid or invoiced' ?></div>
            </div>
        </div>
        <?php if ($r['guest_note']): ?><div class="small mb-2">Guest wrote: <?= h($r['guest_note']) ?></div><?php endif; ?>
        <?php if ($r['status'] === 'waiting'): ?>
        <div class="small mb-2">Change the dates on the <a href="booking_view.php?id=<?= (int)$r['booking_id'] ?>">booking page</a>, then tap Done.
            <?= $moved ? '<span class="badge bg-success">The booking already has these dates</span>' : '' ?></div>
        <form method="post" class="d-inline">
            <?php csrf_field(); ?>
            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="do" value="dates_done">
            <button class="btn btn-ars btn-sm" onclick="return <?= $moved ? 'true' : "confirm('The booking does not have the new dates yet. Mark done anyway?')" ?>">Done</button>
        </form>
        <form method="post" class="row g-2 mt-1">
            <?php csrf_field(); ?>
            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="do" value="dates_refuse">
            <div class="col-9 col-md-6"><input name="reason" placeholder="Why it is refused (the guest is told this)" class="form-control form-control-sm" required minlength="3"></div>
            <div class="col-3 col-md-2"><button class="btn btn-outline-danger btn-sm w-100">Refuse</button></div>
        </form>
        <?php else: ?>
        <div class="small">
            <span class="badge bg-<?= $r['status'] === 'done' ? 'success' : 'secondary' ?>"><?= $r['status'] === 'done' ? 'Done' : 'Refused' ?></span>
            by <?= h($r['decided_name'] ?? '—') ?> on <?= h($r['decided_at']) ?><?= $r['refuse_reason'] ? ' · ' . h($r['refuse_reason']) : '' ?>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php endforeach; ?>

<?php foreach ($rows as $r):
    $guest = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));
    $receipt = $r['attachment_id'] ? 'document_download.php?booking_id=' . (int)$r['booking_id'] . '&attachment_id=' . (int)$r['attachment_id'] . '&inline=1' : null;
?>
<div class="ars-card mb-3">
    <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
            <div>
                <?php if ((int)$r['booking_id'] > 0): ?>
                <a href="booking_view.php?id=<?= (int)$r['booking_id'] ?>" class="fw-semibold"><?= h($r['booking_number']) ?></a>
                · <?= h($guest ?: 'Guest') ?> · +<?= h($r['wa_phone']) ?>
                <div class="small text-muted"><?= h(trim(($r['building_name'] ?? '') . ' ' . ($r['unit_number'] ?? ''))) ?> · sent <?= h($r['created_at']) ?></div>
                <?php else: ?>
                <span class="fw-semibold"><?= h($r['req_guest'] ?: 'Guest') ?></span> · +<?= h($r['wa_phone']) ?>
                <div class="small text-muted"><?= h($r['req_unit'] ?? '') ?> · sent <?= h($r['created_at']) ?></div>
                <?php endif; ?>
            </div>
            <div class="text-end">
                <div class="fs-5 fw-semibold">AED <?= number_format((float)$r['amount'], 2) ?></div>
                <div class="small text-muted"><?= h($methodLabel[$r['payment_method']] ?? $r['payment_method']) ?><?= $r['reference_number'] ? ' · ref ' . h($r['reference_number']) : '' ?></div>
            </div>
        </div>
        <?php if ($r['guest_note']): ?><div class="small mb-2">Guest wrote: <?= h($r['guest_note']) ?></div><?php endif; ?>
        <?php if ($receipt): ?><a href="<?= h($receipt) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary mb-2"><i class="bi bi-receipt me-1"></i>Open receipt</a><?php endif; ?>

        <?php
        // From WA Observer the message already said the date, the method and the account: one tap, when the account is found.
        $oneTap = ($r['source'] ?? '') === 'observer' && $r['status'] === 'waiting'
            ? ars_wa_observer_account($conn, $arsCompanyId, (string)$r['payment_method'], $accounts[$r['payment_method']] ?? [], (string)($r['account_hint'] ?? '')) : '';
        ?>
        <?php if ($r['status'] === 'waiting' && (int)$r['booking_id'] === 0): ?>
        <div class="alert alert-warning py-2 small mb-2">This guest's booking is not confirmed yet. Confirm it on the <a href="wa_payments.php?show=bookings">Bookings</a> tab first; the payment is then ready here.</div>
        <form method="post" class="row g-2 mt-1">
            <?php csrf_field(); ?>
            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="do" value="reject">
            <div class="col-9 col-md-6"><input name="reason" placeholder="Why it is rejected" class="form-control form-control-sm" required minlength="3"></div>
            <div class="col-3 col-md-2"><button class="btn btn-outline-danger btn-sm w-100">Reject</button></div>
        </form>
        <?php elseif ($r['status'] === 'waiting' && $oneTap !== ''): ?>
        <div class="small mb-2 text-muted">Paid <?= h($r['payment_date'] ?: substr((string)$r['created_at'], 0, 10)) ?> · <?= h($methodLabel[$r['payment_method']] ?? $r['payment_method']) ?> · into <?= h($r['account_hint'] ?: $oneTap) ?></div>
        <form method="post" class="d-inline">
            <?php csrf_field(); ?>
            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
            <input type="hidden" name="amount" value="<?= h($r['amount']) ?>">
            <input type="hidden" name="payment_method" value="<?= h($r['payment_method']) ?>">
            <input type="hidden" name="receipt_account_code" value="<?= h($oneTap) ?>">
            <input type="hidden" name="payment_date" value="<?= h($r['payment_date'] ?: substr((string)$r['created_at'], 0, 10)) ?>">
            <input type="hidden" name="reference_number" value="<?= h($r['reference_number'] ?? '') ?>">
            <button class="btn btn-ars btn-sm" onclick="return confirm('Record this payment in the books?')">Confirm payment</button>
        </form>
        <form method="post" class="row g-2 mt-1">
            <?php csrf_field(); ?>
            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="do" value="reject">
            <div class="col-9 col-md-6"><input name="reason" placeholder="Why it is rejected (e.g. receipt unclear, amount not received)" class="form-control form-control-sm" required minlength="3"></div>
            <div class="col-3 col-md-2"><button class="btn btn-outline-danger btn-sm w-100">Reject</button></div>
        </form>
        <?php elseif ($r['status'] === 'waiting'): ?>
        <form method="post" class="row g-2 align-items-end wa-confirm">
            <?php csrf_field(); ?>
            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
            <div class="col-6 col-md-2"><label class="form-label small">Amount</label>
                <input name="amount" type="number" step="0.01" min="0.01" value="<?= h($r['amount']) ?>" class="form-control form-control-sm" required></div>
            <div class="col-6 col-md-2"><label class="form-label small">Paid by</label>
                <select name="payment_method" class="form-select form-select-sm wa-method">
                    <?php foreach (ARS_WA_PAY_METHODS as $m): ?><option value="<?= $m ?>" <?= $m === $r['payment_method'] ? 'selected' : '' ?>><?= h($methodLabel[$m]) ?></option><?php endforeach; ?>
                </select></div>
            <div class="col-6 col-md-3"><label class="form-label small">Into account</label>
                <select name="receipt_account_code" class="form-select form-select-sm wa-account" data-current="<?= h($r['payment_method']) ?>" required></select></div>
            <div class="col-6 col-md-2"><label class="form-label small">Payment date</label>
                <input name="payment_date" type="date" value="<?= h($r['payment_date'] ?: substr((string)$r['created_at'], 0, 10)) ?>" class="form-control form-control-sm" required></div>
            <div class="col-6 col-md-2"><label class="form-label small">Reference</label>
                <input name="reference_number" value="<?= h($r['reference_number'] ?? '') ?>" class="form-control form-control-sm"></div>
            <div class="col-6 col-md-1"><button class="btn btn-ars btn-sm w-100" onclick="return confirm('Record this payment in the books?')">Confirm</button></div>
        </form>
        <form method="post" class="row g-2 mt-1">
            <?php csrf_field(); ?>
            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="do" value="reject">
            <div class="col-9 col-md-6"><input name="reason" placeholder="Why it is rejected (e.g. receipt unclear, amount not received)" class="form-control form-control-sm" required minlength="3"></div>
            <div class="col-3 col-md-2"><button class="btn btn-outline-danger btn-sm w-100">Reject</button></div>
        </form>
        <?php else: ?>
        <div class="small">
            <span class="badge bg-<?= $r['status'] === 'confirmed' ? 'success' : 'secondary' ?>"><?= $r['status'] === 'confirmed' ? 'Confirmed' : 'Rejected' ?></span>
            by <?= h($r['decided_name'] ?? '—') ?> on <?= h($r['decided_at']) ?><?= $r['reject_reason'] ? ' · ' . h($r['reject_reason']) : '' ?>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php endforeach; ?>

<script>
// The accounts follow the method, as on the booking page; one account is picked for you.
(function () {
    var accounts = <?= json_encode($accounts, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
    document.querySelectorAll('form.wa-confirm').forEach(function (f) {
        var method = f.querySelector('.wa-method'), acc = f.querySelector('.wa-account');
        function fill() {
            var list = accounts[method.value] || [];
            acc.innerHTML = list.length > 1 ? '<option value="">Pick an account</option>' : '';
            list.forEach(function (a) { var o = document.createElement('option'); o.value = a.code; o.textContent = a.code + ' ' + a.name; acc.appendChild(o); });
            if (!list.length) acc.innerHTML = '<option value="">No account for this method</option>';
        }
        method.addEventListener('change', fill);
        fill();
    });
})();
</script>
<?php ars_shell_end();

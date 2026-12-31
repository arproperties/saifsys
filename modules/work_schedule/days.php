<?php
/**
 * Daily Work Schedule — history: every saved day, and where a person worked.
 */
require_once __DIR__ . '/includes/ws_helper.php';
ws_require_access($conn);

$month = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['month'] ?? '')) ? $_GET['month'] : date('Y-m');
$empId = (int)($_GET['employee_id'] ?? 0);
$employees = ws_employees($conn);
$from = $month . '-01';
$to = date('Y-m-t', strtotime($from));

$st = $conn->prepare("SELECT d.id, d.work_date, d.status, d.sent_at,
        (SELECT COUNT(*) FROM ws_blocks b WHERE b.day_id = d.id) AS sites,
        (SELECT COUNT(DISTINCT w.employee_id) FROM ws_line_workers w JOIN ws_lines l ON l.id = w.line_id JOIN ws_blocks b ON b.id = l.block_id WHERE b.day_id = d.id AND w.employee_id IS NOT NULL) AS staff
    FROM ws_days d WHERE d.work_date BETWEEN ? AND ? ORDER BY d.work_date DESC");
$st->execute([$from, $to]);
$days = $st->fetchAll(PDO::FETCH_ASSOC);

$personRows = [];
if ($empId && isset($employees[$empId])) {
    $st = $conn->prepare("SELECT d.work_date, b.site_name, b.time_text, l.task
        FROM ws_line_workers w
        JOIN ws_lines l ON l.id = w.line_id
        JOIN ws_blocks b ON b.id = l.block_id
        JOIN ws_days d ON d.id = b.day_id
        WHERE w.employee_id = ? AND d.work_date BETWEEN ? AND ?
        ORDER BY d.work_date DESC, b.sort_order");
    $st->execute([$empId, $from, $to]);
    $personRows = $st->fetchAll(PDO::FETCH_ASSOC);
}

$pageTitle = 'History';
require __DIR__ . '/includes/ws_layout_header.php';
?>

<?= co_ui_page_header('History', 'Every saved day, and where one person worked', [['label' => 'Work Schedule', 'href' => 'index.php'], ['label' => 'History']]) ?>

<?= co_ui_filter_bar_open() ?>
<form method="get" class="row g-2 align-items-end">
    <div class="col-6 col-md-3">
        <label class="form-label small">Month</label>
        <input type="month" name="month" value="<?= h($month) ?>" class="form-control form-control-sm">
    </div>
    <div class="col-6 col-md-5">
        <label class="form-label small">Person (optional)</label>
        <select name="employee_id" class="form-select form-select-sm">
            <option value="">Everyone</option>
            <?php foreach ($employees as $e): ?>
                <option value="<?= $e['id'] ?>" <?= $e['id'] === $empId ? 'selected' : '' ?>><?= h($e['full_name']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-12 col-md-2"><button class="btn btn-primary btn-sm w-100">Show</button></div>
</form>
<?= co_ui_filter_bar_close() ?>

<?php if ($empId && isset($employees[$empId])): ?>
<div class="card card-round mb-3">
    <div class="card-header"><strong><?= h($employees[$empId]['full_name']) ?></strong> <span class="text-muted small">— <?= count($personRows) ?> line(s) in <?= h(date('F Y', strtotime($from))) ?></span></div>
    <div class="card-body p-0">
        <?php if (!$personRows): ?>
            <div class="p-3"><?= co_ui_empty('Not on any schedule this month.', 'user-x') ?></div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover mb-0 align-middle">
                <thead><tr><th>Date</th><th>Site</th><th>Task</th></tr></thead>
                <tbody>
                <?php foreach ($personRows as $r): ?>
                    <tr>
                        <td><a href="day.php?date=<?= h($r['work_date']) ?>"><?= h(date('D, j M', strtotime($r['work_date']))) ?></a></td>
                        <td><?= h($r['site_name']) ?><?= $r['time_text'] ? ' <span class="text-muted small">(' . h($r['time_text']) . ')</span>' : '' ?></td>
                        <td><?= h($r['task']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<div class="card card-round">
    <div class="card-header"><strong>Days in <?= h(date('F Y', strtotime($from))) ?></strong></div>
    <div class="card-body p-0">
        <?php if (!$days): ?>
            <div class="p-3"><?= co_ui_empty('No schedules this month.', 'calendar') ?></div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover mb-0 align-middle">
                <thead><tr><th>Date</th><th class="text-end">Sites</th><th class="text-end">Staff</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($days as $r): ?>
                    <tr style="cursor:pointer" onclick="location.href='day.php?date=<?= h($r['work_date']) ?>'">
                        <td><?= h(date('l, j M Y', strtotime($r['work_date']))) ?></td>
                        <td class="text-end"><?= (int)$r['sites'] ?></td>
                        <td class="text-end"><?= (int)$r['staff'] ?></td>
                        <td><?= $r['status'] === 'sent' ? co_ui_status_pill('active', 'Sent') : co_ui_status_pill('pending', 'Draft') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php require __DIR__ . '/includes/ws_layout_footer.php';

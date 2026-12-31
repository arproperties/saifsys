<?php
/**
 * Daily Work Schedule — dashboard.
 */
require_once __DIR__ . '/includes/ws_helper.php';
ws_require_access($conn);

$places = ws_places($conn);
$employees = ws_employees($conn);
$travel = ws_travel_map($conn);
$skills = ws_skills($conn);

$today = date('Y-m-d');
$tomorrow = date('Y-m-d', strtotime('+1 day'));
$focus = [];
foreach ([$today => 'Today', $tomorrow => 'Tomorrow'] as $d => $label) {
    $x = ws_load_day($conn, $d);
    $focus[$d] = [
        'label' => $label,
        'day' => $x['day'],
        'blocks' => $x['blocks'],
        'counts' => ws_day_counts($x['blocks']),
        'drive' => ws_day_drive_minutes($x['blocks'], $employees, $travel),
        'insights' => $x['day'] ? ws_insights($x['blocks'], $employees, $travel, $places, $skills) : [],
    ];
}
$t = $focus[$today];
$m = $focus[$tomorrow];

// Setup gaps
$withHome = 0;
foreach ($employees as $e) if ($e['home_place_id']) $withHome++;
$homes = array_filter($places, fn($p) => $p['is_active'] && $p['kind'] !== 'site');
$sites = array_filter($places, fn($p) => $p['is_active'] && $p['kind'] !== 'home');
$pairsNeeded = 0; $pairsSet = 0;
foreach ($homes as $hp) foreach ($sites as $sp) {
    if ($hp['id'] === $sp['id']) continue;
    $pairsNeeded++;
    if (ws_minutes($travel, $hp['id'], $sp['id']) !== null) $pairsSet++;
}

// Last 14 days: staff per day (chart) and the recent list
$from = date('Y-m-d', strtotime('-13 days'));
$st = $conn->prepare("SELECT d.work_date, d.status,
        (SELECT COUNT(*) FROM ws_blocks b WHERE b.day_id = d.id) AS sites,
        (SELECT COUNT(DISTINCT w.employee_id) FROM ws_line_workers w JOIN ws_lines l ON l.id = w.line_id JOIN ws_blocks b ON b.id = l.block_id WHERE b.day_id = d.id AND w.employee_id IS NOT NULL) AS staff
    FROM ws_days d WHERE d.work_date >= ? ORDER BY d.work_date");
$st->execute([$from]);
$byDate = [];
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $byDate[$r['work_date']] = $r;
$chartLabels = []; $chartData = [];
for ($i = 13; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i days"));
    $chartLabels[] = date('D j', strtotime($d));
    $chartData[] = (int)($byDate[$d]['staff'] ?? 0);
}
$recent = $conn->query("SELECT d.work_date, d.status, d.sent_at,
        (SELECT COUNT(*) FROM ws_blocks b WHERE b.day_id = d.id) AS sites,
        (SELECT COUNT(DISTINCT w.employee_id) FROM ws_line_workers w JOIN ws_lines l ON l.id = w.line_id JOIN ws_blocks b ON b.id = l.block_id WHERE b.day_id = d.id AND w.employee_id IS NOT NULL) AS staff
    FROM ws_days d ORDER BY d.work_date DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC);

// Staff by site, today (chart)
$siteLabels = []; $siteData = [];
foreach ($t['blocks'] as $b) {
    $n = 0;
    foreach ($b['lines'] as $l) $n += count($l['workers']);
    $siteLabels[] = $b['site_name'];
    $siteData[] = $n;
}

// Advice: today and tomorrow, plus setup gaps
$insights = [];
foreach ($focus as $d => $f) {
    foreach ($f['insights'] as $ins) {
        $ins['title'] = $f['label'] . ': ' . $ins['title'];
        $ins['linkText'] = isset($ins['link']) ? 'Open setup' : 'Open ' . strtolower($f['label']);
        $ins['link'] = $ins['link'] ?? ('day.php?date=' . $d);
        $insights[] = $ins;
    }
}
if (!$m['day'] && (int)date('G') >= 12) {
    $insights[] = ['type' => 'info', 'title' => 'Tomorrow not made yet', 'message' => 'Start tomorrow\'s schedule. You can copy today and change what is different.', 'link' => 'day.php?date=' . $tomorrow . '&copy=1', 'linkText' => 'Start tomorrow'];
}
if ($pairsNeeded > $pairsSet) {
    $insights[] = ['type' => 'info', 'title' => 'Drive times missing', 'message' => ($pairsNeeded - $pairsSet) . ' of ' . $pairsNeeded . ' home → site drive times are not set. The advice needs them.', 'link' => 'setup.php#travel', 'linkText' => 'Set drive times'];
}
if (!$insights && $t['day']) {
    $insights[] = ['type' => 'success', 'title' => 'On track', 'message' => 'No closer team found and nobody is booked twice.', 'link' => '', 'linkText' => ''];
}

$statusText = function (?array $day): string {
    if (!$day) return 'Not made';
    return $day['status'] === 'sent' ? 'Sent' : 'Draft';
};

// "At a glance" board: today, or tomorrow when today is empty.
$boardDate = $t['blocks'] ? $today : ($m['blocks'] ? $tomorrow : $today);
$boardLabel = $boardDate === $today ? 'Today' : 'Tomorrow';
$board = $focus[$boardDate]['blocks'];
$reemDay = ws_reem_day($conn, $boardDate, $places); // planned vs recorded in Reem, linked sites only

$pageTitle = 'Dashboard';
$pageStyles = '
.ws-board { display:grid; grid-template-columns:repeat(auto-fill, minmax(280px, 1fr)); gap:14px; }
.ws-site { border:1px solid var(--co-border); border-radius:16px; background:var(--co-bg-card); overflow:hidden; box-shadow:var(--co-shadow); display:flex; flex-direction:column; }
.ws-site-head { display:flex; align-items:center; gap:10px; padding:12px 14px; background:color-mix(in srgb, var(--construction-primary) 8%, transparent); border-bottom:1px solid var(--co-border); }
.ws-site-num { width:30px; height:30px; border-radius:9px; display:grid; place-items:center; font-weight:700; background:var(--construction-primary); color:#04201c; flex-shrink:0; }
.ws-site-name { font-weight:600; color:var(--construction-heading-color); line-height:1.2; }
.ws-site-meta { font-size:.75rem; color:var(--construction-muted-text); }
.ws-site-body { padding:10px 14px 14px; font-size:.85rem; }
.ws-site-line + .ws-site-line { border-top:1px dashed var(--co-border); margin-top:8px; padding-top:8px; }
.ws-person { display:inline-flex; align-items:center; gap:5px; margin:0 8px 4px 0; }
.ws-person .av { width:22px; height:22px; border-radius:50%; display:grid; place-items:center; font-size:.68rem; font-weight:700; background:var(--construction-primary); color:#04201c; }
.ws-person.typed .av { background:#64748b; color:#fff; }
.ws-person .min { font-size:.68rem; color:var(--construction-success); }
.ws-person .min.far { color:var(--construction-warning); }
.ws-tag { font-size:.68rem; padding:1px 7px; border-radius:999px; background:rgba(56,189,248,.14); color:var(--construction-info); margin-left:4px; }
.ws-task { color:var(--construction-muted-text); }
.ws-reem { font-size:.72rem; color:var(--construction-muted-text); line-height:1.3; }
';
require __DIR__ . '/includes/ws_layout_header.php';
?>

<?= co_ui_page_header(
    'Work Schedule Dashboard',
    'Who works where each day — and which team lives closest to each job',
    [['label' => 'Work Schedule'], ['label' => 'Dashboard']],
    '<a href="day.php?date=' . h($today) . '" class="btn btn-primary btn-sm"><i data-lucide="calendar-check" style="width:14px;height:14px"></i> Today</a>'
    . '<a href="day.php?date=' . h($tomorrow) . ($m['day'] ? '' : '&copy=1') . '" class="btn btn-outline-secondary btn-sm"><i data-lucide="calendar-plus" style="width:14px;height:14px"></i> Tomorrow</a>'
) ?>

<div class="row g-3 mb-4">
    <div class="col-6 col-md-3"><?= co_ui_kpi(['label' => 'Today', 'value' => $statusText($t['day']), 'icon' => 'calendar-check', 'tone' => $t['day'] && $t['day']['status'] === 'sent' ? 'teal' : ($t['day'] ? '' : 'danger'), 'href' => 'day.php?date=' . $today, 'sub' => date('l, j M')]) ?></div>
    <div class="col-6 col-md-3"><?= co_ui_kpi(['label' => 'Sites today', 'value' => (string)$t['counts']['sites'], 'icon' => 'map-pin', 'tone' => 'info', 'href' => 'day.php?date=' . $today]) ?></div>
    <div class="col-6 col-md-3"><?= co_ui_kpi(['label' => 'Staff today', 'value' => (string)$t['counts']['staff'], 'icon' => 'users', 'tone' => 'teal', 'href' => 'day.php?date=' . $today, 'sub' => $t['counts']['typed'] ? '+ ' . $t['counts']['typed'] . ' typed / third party' : 'From HR']) ?></div>
    <div class="col-6 col-md-3"><?= co_ui_kpi(['label' => 'Driving today', 'value' => $t['drive'] . ' min', 'icon' => 'car', 'href' => 'day.php?date=' . $today, 'sub' => 'One way, staff with home set']) ?></div>
</div>

<div class="row g-3 mb-4">
    <div class="col-6 col-md-3"><?= co_ui_kpi(['label' => 'Tomorrow', 'value' => $statusText($m['day']), 'icon' => 'calendar-plus', 'tone' => $m['day'] ? ($m['day']['status'] === 'sent' ? 'teal' : '') : 'danger', 'href' => 'day.php?date=' . $tomorrow . ($m['day'] ? '' : '&copy=1'), 'sub' => date('l, j M', strtotime($tomorrow))]) ?></div>
    <div class="col-6 col-md-3"><?= co_ui_kpi(['label' => 'Staff tomorrow', 'value' => (string)$m['counts']['staff'], 'icon' => 'user-check', 'tone' => 'info', 'href' => 'day.php?date=' . $tomorrow]) ?></div>
    <div class="col-6 col-md-3"><?= co_ui_kpi(['label' => 'Homes set', 'value' => $withHome . ' / ' . count($employees), 'icon' => 'home', 'href' => 'setup.php#workers', 'sub' => 'Where staff live']) ?></div>
    <div class="col-6 col-md-3"><?= co_ui_kpi(['label' => 'Drive times set', 'value' => $pairsSet . ' / ' . $pairsNeeded, 'icon' => 'route', 'tone' => $pairsSet < $pairsNeeded ? 'danger' : 'teal', 'href' => 'setup.php#travel', 'sub' => 'Home → site']) ?></div>
</div>

<?php if ($insights): ?>
<div class="card card-round mb-4">
    <div class="card-header d-flex align-items-center gap-2">
        <i data-lucide="lightbulb" style="width:18px;height:18px;color:var(--co-gold)"></i>
        <strong>Smart Insights</strong>
    </div>
    <div class="card-body">
        <div class="row g-2">
            <?php foreach (array_slice($insights, 0, 6) as $ins):
                $tone = in_array($ins['type'], ['danger', 'warning', 'success'], true) ? $ins['type'] : 'info'; ?>
            <div class="col-12 col-md-6 col-lg-4">
                <div class="p-3 rounded border h-100" style="border-color:var(--co-border)!important;background:var(--co-bg-elevated)">
                    <strong class="text-<?= h($tone) ?>"><?= h($ins['title']) ?></strong>
                    <p class="mb-1 small text-muted"><?= h($ins['message']) ?></p>
                    <?php if (!empty($ins['link'])): ?><a href="<?= h($ins['link']) ?>" class="small"><?= h($ins['linkText'] ?? 'Open') ?> →</a><?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="card card-round mb-4">
    <div class="card-header d-flex align-items-center gap-2">
        <i data-lucide="layout-grid" style="width:18px;height:18px;color:var(--co-teal)"></i>
        <strong><?= h($boardLabel) ?> at a glance</strong>
        <span class="small text-muted ms-1"><?= h(date('l, j M', strtotime($boardDate))) ?></span>
        <a href="day.php?date=<?= h($boardDate) ?>" class="small ms-auto">Open →</a>
    </div>
    <div class="card-body">
        <?php if (!$board): ?>
            <?= co_ui_empty('No schedule for today or tomorrow yet.', 'calendar-plus') ?>
        <?php else: ?>
        <div class="ws-board">
            <?php foreach ($board as $i => $b):
                $n = 0; foreach ($b['lines'] as $l) $n += count($l['workers']); ?>
            <div class="ws-site">
                <div class="ws-site-head">
                    <div class="ws-site-num"><?= $i + 1 ?></div>
                    <div><div class="ws-site-name"><?= h($b['site_name']) ?></div>
                        <div class="ws-site-meta"><?= $n ?> <?= $n === 1 ? 'person' : 'people' ?><?= $b['time_text'] !== '' ? ' · ' . h($b['time_text']) : '' ?></div></div>
                    <?php $rd = $b['place_id'] ? ($reemDay[$b['place_id']] ?? null) : null; if ($rd): ?>
                        <div class="ms-auto text-end ws-reem" title="From Reem: the plan sent on Save, and what the site confirmed">
                            <?php if (isset($rd['error'])): ?><span class="text-warning" title="<?= h($rd['error']) ?>">Reem ?</span>
                            <?php else: ?><div>Plan <strong><?= $rd['planned'] ?? '–' ?></strong></div><div>On site <strong class="<?= $rd['recorded'] === null ? 'text-muted' : ($rd['planned'] !== null && $rd['recorded'] < $rd['planned'] ? 'text-warning' : 'text-success') ?>"><?= $rd['recorded'] ?? 'not sent' ?></strong></div><?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="ws-site-body">
                    <?php if (trim($b['notes']) !== ''): ?><div class="ws-task mb-2"><?= nl2br(h($b['notes'])) ?></div><?php endif; ?>
                    <?php foreach ($b['lines'] as $l): ?>
                        <div class="ws-site-line">
                            <?php foreach ($l['workers'] as $w):
                                $e = $w['employee_id'] ? ($employees[$w['employee_id']] ?? null) : null;
                                $min = $e ? ws_minutes($travel, $e['home_place_id'], $b['place_id']) : null; ?>
                                <span class="ws-person<?= $e ? '' : ' typed' ?>"><span class="av"><?= h(mb_strtoupper(mb_substr($w['name'], 0, 1))) ?></span><?= h($w['name']) ?><?php if ($min !== null): ?> <span class="min<?= $min >= WS_FAR_MINUTES ? ' far' : '' ?>"><?= $min ?>m</span><?php endif; ?></span>
                            <?php endforeach; ?>
                            <?php if ($l['task'] !== '' || !empty($l['skill_id'])): ?>
                                <div class="ws-task"><?= h($l['task']) ?><?php if (!empty($l['skill_id']) && isset($skills[$l['skill_id']])): ?><span class="ws-tag"><?= h($skills[$l['skill_id']]['name']) ?></span><?php endif; ?></div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-12 col-lg-6">
        <div class="card card-round h-100">
            <div class="card-header d-flex align-items-center gap-2">
                <i data-lucide="bar-chart-3" style="width:16px;height:16px;color:var(--co-teal)"></i>
                <strong class="small mb-0">Staff on the schedule (last 14 days)</strong>
            </div>
            <div class="card-body"><div class="co-chart-wrap"><canvas id="chartDays"></canvas></div></div>
        </div>
    </div>
    <div class="col-12 col-lg-6">
        <div class="card card-round h-100">
            <div class="card-header d-flex align-items-center gap-2">
                <i data-lucide="pie-chart" style="width:16px;height:16px;color:var(--co-gold)"></i>
                <strong class="small mb-0">People by site today</strong>
            </div>
            <div class="card-body">
                <?php if ($siteData): ?>
                    <div class="co-chart-wrap"><canvas id="chartSites"></canvas></div>
                <?php else: ?>
                    <?= co_ui_empty('Today\'s schedule is not made yet.', 'calendar-x') ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-12 col-lg-7">
        <div class="card card-round h-100">
            <div class="card-header d-flex align-items-center"><strong>Recent days</strong><a href="days.php" class="small ms-auto">All days →</a></div>
            <div class="card-body p-0">
                <?php if (!$recent): ?>
                    <div class="p-3"><?= co_ui_empty('No schedules yet.', 'calendar') ?></div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover mb-0 align-middle">
                        <thead><tr><th>Date</th><th class="text-end">Sites</th><th class="text-end">Staff</th><th>Status</th></tr></thead>
                        <tbody>
                        <?php foreach ($recent as $r): ?>
                            <tr style="cursor:pointer" onclick="location.href='day.php?date=<?= h($r['work_date']) ?>'">
                                <td><?= h(date('D, j M Y', strtotime($r['work_date']))) ?></td>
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
    </div>
    <div class="col-12 col-lg-5">
        <div class="card card-round h-100">
            <div class="card-header"><strong>Quick Actions</strong></div>
            <div class="card-body">
                <div class="co-quick-actions">
                    <a class="co-qa" href="day.php?date=<?= h($today) ?>"><i data-lucide="calendar-check" style="width:18px;height:18px"></i> Today's schedule</a>
                    <a class="co-qa" href="day.php?date=<?= h($tomorrow) ?><?= $m['day'] ? '' : '&copy=1' ?>"><i data-lucide="calendar-plus" style="width:18px;height:18px"></i> Tomorrow's schedule</a>
                    <a class="co-qa" href="days.php"><i data-lucide="history" style="width:18px;height:18px"></i> History</a>
                    <a class="co-qa" href="setup.php#workers"><i data-lucide="home" style="width:18px;height:18px"></i> Where staff live</a>
                    <a class="co-qa" href="setup.php#travel"><i data-lucide="route" style="width:18px;height:18px"></i> Drive times</a>
                    <a class="co-qa" href="setup.php#places"><i data-lucide="map-pin" style="width:18px;height:18px"></i> Sites</a>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
$pageScripts = '<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
(function () {
  var theme = (window.CoUiV2 && CoUiV2.chartTheme) ? CoUiV2.chartTheme : {gold:"#2dd4bf",teal:"#38bdf8",info:"#d4af37",danger:"#f87171",muted:"#94a3b8"};
  if (window.CoUiV2 && CoUiV2.applyChartDefaults) CoUiV2.applyChartDefaults();
  var el = document.getElementById("chartDays");
  if (el) new Chart(el, {
    type: "bar",
    data: { labels: ' . json_encode($chartLabels) . ', datasets: [{ label: "Staff", data: ' . json_encode($chartData) . ', backgroundColor: "rgba(45,212,191,0.45)", borderColor: theme.gold, borderWidth: 1 }] },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } },
      scales: { y: { beginAtZero: true, ticks: { precision: 0 }, grid: { color: "rgba(148,163,184,0.15)" } }, x: { grid: { display: false } } } }
  });
  var el2 = document.getElementById("chartSites");
  if (el2) new Chart(el2, {
    type: "doughnut",
    data: { labels: ' . json_encode($siteLabels, JSON_HEX_TAG) . ', datasets: [{ data: ' . json_encode($siteData) . ', backgroundColor: [theme.chart1 || theme.gold, theme.chart2 || theme.teal, theme.chart3 || theme.info, theme.chart4 || theme.danger, theme.chart5 || theme.muted, theme.muted], borderColor: (theme.border || "#132033"), borderWidth: 2 }] },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: "bottom" } } }
  });
})();
</script>';
require __DIR__ . '/includes/ws_layout_footer.php';

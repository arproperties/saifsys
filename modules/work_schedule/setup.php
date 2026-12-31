<?php
/**
 * Daily Work Schedule — setup: sites and homes, where each person lives,
 * and drive minutes from each home to each site.
 */
require_once __DIR__ . '/includes/ws_helper.php';
ws_require_access($conn);

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';
    $kinds = ['site', 'home', 'both'];
    try {
        if ($action === 'add_place') {
            $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 150);
            $kind = in_array($_POST['kind'] ?? '', $kinds, true) ? $_POST['kind'] : 'site';
            if ($name === '') throw new RuntimeException('Type a name.');
            $st = $conn->prepare('SELECT COUNT(*) FROM ws_places WHERE name = ?');
            $st->execute([$name]);
            if ($st->fetchColumn()) throw new RuntimeException('That name is already in the list.');
            $sort = (int)$conn->query('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM ws_places')->fetchColumn();
            $conn->prepare('INSERT INTO ws_places (name, area, kind, sort_order) VALUES (?, ?, ?, ?)')
                ->execute([$name, mb_substr(trim((string)($_POST['area'] ?? '')), 0, 150) ?: null, $kind, $sort]);
            header('Location: setup.php?ok=place#places');
            exit;
        }
        if ($action === 'save_places') {
            $up = $conn->prepare('UPDATE ws_places SET name = ?, area = ?, kind = ?, is_active = ? WHERE id = ?');
            foreach ((array)($_POST['place'] ?? []) as $id => $p) {
                $name = mb_substr(trim((string)($p['name'] ?? '')), 0, 150);
                if ($name === '') continue;
                $kind = in_array($p['kind'] ?? '', $kinds, true) ? $p['kind'] : 'site';
                $up->execute([$name, mb_substr(trim((string)($p['area'] ?? '')), 0, 150) ?: null, $kind, empty($p['active']) ? 0 : 1, (int)$id]);
            }
            header('Location: setup.php?ok=places#places');
            exit;
        }
        if ($action === 'save_workers') {
            $places = ws_places($conn);
            $up = $conn->prepare('INSERT INTO ws_workers (employee_id, home_place_id, short_name) VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE home_place_id = VALUES(home_place_id), short_name = VALUES(short_name)');
            $del = $conn->prepare('DELETE FROM ws_workers WHERE employee_id = ?');
            $valid = ws_employees($conn);
            foreach ((array)($_POST['worker'] ?? []) as $eid => $w) {
                $eid = (int)$eid;
                if (!isset($valid[$eid])) continue;
                $home = (int)($w['home'] ?? 0);
                $home = isset($places[$home]) ? $home : null;
                $short = mb_substr(trim((string)($w['short'] ?? '')), 0, 60);
                if (!$home && $short === '') $del->execute([$eid]);
                else $up->execute([$eid, $home, $short !== '' ? $short : null]);
            }
            header('Location: setup.php?ok=workers#workers');
            exit;
        }
        if ($action === 'save_travel') {
            $up = $conn->prepare('INSERT INTO ws_travel (place_a, place_b, minutes) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE minutes = VALUES(minutes)');
            $del = $conn->prepare('DELETE FROM ws_travel WHERE place_a = ? AND place_b = ?');
            foreach ((array)($_POST['travel'] ?? []) as $key => $val) {
                if (!preg_match('/^(\d+)-(\d+)$/', (string)$key, $mm)) continue;
                $a = min((int)$mm[1], (int)$mm[2]);
                $b = max((int)$mm[1], (int)$mm[2]);
                if ($a === $b) continue;
                $val = trim((string)$val);
                if ($val === '') $del->execute([$a, $b]);
                elseif (ctype_digit($val) && (int)$val <= 600) $up->execute([$a, $b, (int)$val]);
            }
            header('Location: setup.php?ok=travel#travel');
            exit;
        }
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        error_log('work_schedule setup: ' . $e->getMessage());
        $error = 'Could not save. Try again.';
    }
}

$places = ws_places($conn);
$employees = ws_employees($conn);
$travel = ws_travel_map($conn);
$homes = array_filter($places, fn($p) => $p['is_active'] && $p['kind'] !== 'site');
$sites = array_filter($places, fn($p) => $p['is_active'] && $p['kind'] !== 'home');
$kindLabel = ['site' => 'Work site', 'home' => 'Where staff live', 'both' => 'Both'];

$pageTitle = 'Setup';
$pageStyles = '.ws-min { width: 76px; } .ws-grid th, .ws-grid td { white-space: nowrap; } .ws-grid th:first-child, .ws-grid td:first-child { position: sticky; left: 0; background: var(--co-bg-card); z-index: 1; }';
require __DIR__ . '/includes/ws_layout_header.php';
$ok = $_GET['ok'] ?? '';
?>

<?= co_ui_page_header('Sites, homes & drive times', 'The advice uses this: where each person lives and how far it is to each site.', [['label' => 'Work Schedule', 'href' => 'index.php'], ['label' => 'Setup']]) ?>

<?php if ($error): ?><?= co_ui_alert(h($error), 'danger') ?><?php endif; ?>
<?php if ($ok): ?><?= co_ui_alert('Saved.', 'success') ?><?php endif; ?>

<!-- 1. Drive times -->
<div class="card card-round mb-4" id="travel">
    <div class="card-header"><strong>1. Drive times (minutes, one way)</strong>
        <div class="small text-muted">Rows: where staff live. Columns: work sites. Leave a box empty if you don't know it yet.</div></div>
    <div class="card-body">
        <?php if (!$homes || !$sites): ?>
            <?= co_ui_empty('Add at least one home and one site below first.', 'route') ?>
        <?php else: ?>
        <form method="post">
            <?php csrf_field(); ?>
            <input type="hidden" name="action" value="save_travel">
            <div class="table-responsive">
                <table class="table table-sm align-middle ws-grid mb-3">
                    <thead><tr><th>From \ To</th><?php foreach ($sites as $s): ?><th class="text-center small"><?= h($s['name']) ?></th><?php endforeach; ?></tr></thead>
                    <tbody>
                    <?php foreach ($homes as $hp): ?>
                        <tr>
                            <td class="small fw-semibold"><?= h($hp['name']) ?></td>
                            <?php foreach ($sites as $s): ?>
                                <td class="text-center">
                                    <?php if ($hp['id'] === $s['id']): ?>
                                        <span class="text-muted small">0</span>
                                    <?php else: $v = ws_minutes($travel, $hp['id'], $s['id']); ?>
                                        <input type="number" min="0" max="600" class="form-control form-control-sm ws-min mx-auto" name="travel[<?= $hp['id'] ?>-<?= $s['id'] ?>]" value="<?= $v === null ? '' : (int)$v ?>">
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <button class="btn btn-primary btn-sm">Save drive times</button>
        </form>
        <?php endif; ?>
    </div>
</div>

<!-- 2. Where staff live -->
<div class="card card-round mb-4" id="workers">
    <div class="card-header d-flex flex-wrap align-items-center gap-2">
        <div><strong>2. Where staff live</strong>
            <div class="small text-muted">Short name is what the message shows (e.g. “Jagath”). Empty = HR nickname or first name.</div></div>
        <input type="search" class="form-control form-control-sm ms-auto" style="max-width:220px" placeholder="Search name" id="wsFind">
    </div>
    <div class="card-body p-0">
        <form method="post">
            <?php csrf_field(); ?>
            <input type="hidden" name="action" value="save_workers">
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead><tr><th>Name</th><th>Job</th><th>Company</th><th>Lives at</th><th>Short name</th></tr></thead>
                    <tbody>
                    <?php foreach ($employees as $e): ?>
                        <tr data-find="<?= h(mb_strtolower($e['full_name'] . ' ' . $e['position_title'])) ?>">
                            <td class="small"><?= h($e['full_name']) ?></td>
                            <td class="small text-muted"><?= h($e['position_title']) ?></td>
                            <td class="small text-muted"><?= h($e['company']) ?></td>
                            <td>
                                <select name="worker[<?= $e['id'] ?>][home]" class="form-select form-select-sm" style="min-width:180px">
                                    <option value="">—</option>
                                    <?php foreach ($homes as $hp): ?>
                                        <option value="<?= $hp['id'] ?>" <?= $e['home_place_id'] === $hp['id'] ? 'selected' : '' ?>><?= h($hp['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td><input type="text" maxlength="60" name="worker[<?= $e['id'] ?>][short]" class="form-control form-control-sm" style="min-width:120px" placeholder="<?= h($e['short_name']) ?>" value="<?= h($e['own_short']) ?>"></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="p-3"><button class="btn btn-primary btn-sm">Save</button></div>
        </form>
    </div>
</div>

<!-- 3. Places -->
<div class="card card-round mb-4" id="places">
    <div class="card-header"><strong>3. Sites and homes</strong>
        <div class="small text-muted">“Both” means people live there and it is also a work site (e.g. Park Place).</div></div>
    <div class="card-body">
        <form method="post" class="mb-4">
            <?php csrf_field(); ?>
            <input type="hidden" name="action" value="save_places">
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-2">
                    <thead><tr><th>Name</th><th>Area</th><th>Type</th><th class="text-center">In use</th></tr></thead>
                    <tbody>
                    <?php foreach ($places as $p): ?>
                        <tr>
                            <td><input type="text" maxlength="150" class="form-control form-control-sm" name="place[<?= $p['id'] ?>][name]" value="<?= h($p['name']) ?>"></td>
                            <td><input type="text" maxlength="150" class="form-control form-control-sm" name="place[<?= $p['id'] ?>][area]" value="<?= h($p['area']) ?>"></td>
                            <td>
                                <select class="form-select form-select-sm" name="place[<?= $p['id'] ?>][kind]">
                                    <?php foreach ($kindLabel as $k => $lbl): ?><option value="<?= $k ?>" <?= $p['kind'] === $k ? 'selected' : '' ?>><?= h($lbl) ?></option><?php endforeach; ?>
                                </select>
                            </td>
                            <td class="text-center"><input type="checkbox" class="form-check-input" name="place[<?= $p['id'] ?>][active]" value="1" <?= $p['is_active'] ? 'checked' : '' ?>></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <button class="btn btn-primary btn-sm">Save</button>
        </form>

        <form method="post" class="row g-2 align-items-end">
            <?php csrf_field(); ?>
            <input type="hidden" name="action" value="add_place">
            <div class="col-12 col-md-4"><label class="form-label small">New place</label><input type="text" name="name" maxlength="150" class="form-control form-control-sm" placeholder="e.g. Warsan Hotel" required></div>
            <div class="col-6 col-md-3"><label class="form-label small">Area</label><input type="text" name="area" maxlength="150" class="form-control form-control-sm"></div>
            <div class="col-6 col-md-3"><label class="form-label small">Type</label>
                <select name="kind" class="form-select form-select-sm"><?php foreach ($kindLabel as $k => $lbl): ?><option value="<?= $k ?>"><?= h($lbl) ?></option><?php endforeach; ?></select></div>
            <div class="col-12 col-md-2"><button class="btn btn-outline-secondary btn-sm w-100"><i class="bi bi-plus-lg"></i> Add</button></div>
        </form>
    </div>
</div>

<?php
$pageScripts = '<script>
(function () {
  var f = document.getElementById("wsFind");
  if (!f) return;
  f.addEventListener("input", function () {
    var q = f.value.trim().toLowerCase();
    document.querySelectorAll("tr[data-find]").forEach(function (tr) { tr.style.display = !q || tr.dataset.find.indexOf(q) !== -1 ? "" : "none"; });
  });
})();
</script>';
require __DIR__ . '/includes/ws_layout_footer.php';

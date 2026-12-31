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
            $up = $conn->prepare('UPDATE ws_places SET name = ?, area = ?, kind = ?, is_active = ?, reem_project_id = ? WHERE id = ?');
            foreach ((array)($_POST['place'] ?? []) as $id => $p) {
                $name = mb_substr(trim((string)($p['name'] ?? '')), 0, 150);
                if ($name === '') continue;
                $kind = in_array($p['kind'] ?? '', $kinds, true) ? $p['kind'] : 'site';
                $reem = (int)($p['reem'] ?? 0);
                $up->execute([$name, mb_substr(trim((string)($p['area'] ?? '')), 0, 150) ?: null, $kind, empty($p['active']) ? 0 : 1, $reem > 0 ? $reem : null, (int)$id]);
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
            $allSkills = ws_skills($conn);
            $conn->beginTransaction();
            $delSk = $conn->prepare('DELETE FROM ws_worker_skills WHERE employee_id = ?');
            $insSk = $conn->prepare('INSERT IGNORE INTO ws_worker_skills (employee_id, skill_id) VALUES (?, ?)');
            foreach ((array)($_POST['worker'] ?? []) as $eid => $w) {
                $eid = (int)$eid;
                if (!isset($valid[$eid])) continue;
                $home = (int)($w['home'] ?? 0);
                $home = isset($places[$home]) ? $home : null;
                $short = mb_substr(trim((string)($w['short'] ?? '')), 0, 60);
                if (!$home && $short === '') $del->execute([$eid]);
                else $up->execute([$eid, $home, $short !== '' ? $short : null]);
                // Skills: only the active ones are on the form, so keep ticks on inactive skills.
                $keep = array_filter($valid[$eid]['skills'], fn($sid) => isset($allSkills[$sid]) && !$allSkills[$sid]['is_active']);
                $delSk->execute([$eid]);
                foreach (array_unique(array_merge($keep, array_map('intval', (array)($w['skills'] ?? [])))) as $sid) {
                    if (isset($allSkills[$sid])) $insSk->execute([$eid, $sid]);
                }
            }
            $conn->commit();
            header('Location: setup.php?ok=workers#workers');
            exit;
        }
        if ($action === 'add_skill') {
            $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 60);
            if ($name === '') throw new RuntimeException('Type a skill name.');
            $st = $conn->prepare('SELECT COUNT(*) FROM ws_skills WHERE name = ?');
            $st->execute([$name]);
            if ($st->fetchColumn()) throw new RuntimeException('That skill is already in the list.');
            $sort = (int)$conn->query('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM ws_skills')->fetchColumn();
            $conn->prepare('INSERT INTO ws_skills (name, sort_order) VALUES (?, ?)')->execute([$name, $sort]);
            header('Location: setup.php?ok=skill#skills');
            exit;
        }
        if ($action === 'save_skills') {
            $up = $conn->prepare('UPDATE ws_skills SET name = ?, is_active = ? WHERE id = ?');
            foreach ((array)($_POST['skill'] ?? []) as $id => $sk) {
                $name = mb_substr(trim((string)($sk['name'] ?? '')), 0, 60);
                if ($name === '') continue;
                $up->execute([$name, empty($sk['active']) ? 0 : 1, (int)$id]);
            }
            header('Location: setup.php?ok=skills#skills');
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
        if ($conn->inTransaction()) $conn->rollBack();
        error_log('work_schedule setup: ' . $e->getMessage());
        $error = 'Could not save. Try again.';
    }
}

$places = ws_places($conn);
$employees = ws_employees($conn);
$travel = ws_travel_map($conn);
$skills = ws_skills($conn);
$activeSkills = array_filter($skills, fn($sk) => $sk['is_active']);
$homes = array_filter($places, fn($p) => $p['is_active'] && $p['kind'] !== 'site');
$sites = array_filter($places, fn($p) => $p['is_active'] && $p['kind'] !== 'home');
$kindLabel = ['site' => 'Work site', 'home' => 'Where staff live', 'both' => 'Both'];

// Reem projects this person may see, for linking a site (the plan is sent there on Save).
$reemProjects = [];
$reemNote = '';
if (!binv_reem_configured()) {
    $reemNote = 'Reem is not connected (REEM_URL / REEM_DOOR_KEY missing in config.php).';
} else {
    try {
        foreach (ws_reem($conn, 'GET', '', null, 5) as $rp) $reemProjects[(int)$rp['id']] = (string)$rp['name'];
    } catch (Throwable $e) {
        $reemNote = 'Reem: ' . $e->getMessage();
    }
}

$pageTitle = 'Setup';
$pageStyles = '.ws-skill { display:inline-block; font-size:.72rem; padding:2px 8px; margin:0 3px 3px 0; border-radius:999px; border:1px solid var(--co-border-strong); color:var(--construction-muted-text); cursor:pointer; user-select:none; } .btn-check:checked + .ws-skill { background:var(--construction-primary); border-color:var(--construction-primary); color:#04201c; font-weight:600; } .ws-skills { min-width:280px; } .ws-min { width: 76px; } .ws-grid th, .ws-grid td { white-space: nowrap; } .ws-grid th:first-child, .ws-grid td:first-child { position: sticky; left: 0; background: var(--co-bg-card); z-index: 1; }';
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
            <div class="small text-muted">Short name is what the message shows (e.g. “Jagath”). Skills: tap to turn on. The first ticks were guessed from the HR job title — please check them.</div></div>
        <input type="search" class="form-control form-control-sm ms-auto" style="max-width:220px" placeholder="Search name" id="wsFind">
    </div>
    <div class="card-body p-0">
        <form method="post">
            <?php csrf_field(); ?>
            <input type="hidden" name="action" value="save_workers">
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead><tr><th>Name</th><th>Lives at</th><th>Short name</th><th>Skills</th></tr></thead>
                    <tbody>
                    <?php foreach ($employees as $e): ?>
                        <tr data-find="<?= h(mb_strtolower($e['full_name'] . ' ' . $e['position_title'])) ?>">
                            <td class="small"><div class="fw-semibold"><?= h($e['full_name']) ?></div><div class="text-muted" style="font-size:.75rem"><?= h(trim($e['position_title'] . ' · ' . $e['company'], ' ·')) ?></div></td>
                            <td>
                                <select name="worker[<?= $e['id'] ?>][home]" class="form-select form-select-sm" style="min-width:180px">
                                    <option value="">—</option>
                                    <?php foreach ($homes as $hp): ?>
                                        <option value="<?= $hp['id'] ?>" <?= $e['home_place_id'] === $hp['id'] ? 'selected' : '' ?>><?= h($hp['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td><input type="text" maxlength="60" name="worker[<?= $e['id'] ?>][short]" class="form-control form-control-sm" style="min-width:110px" placeholder="<?= h($e['short_name']) ?>" value="<?= h($e['own_short']) ?>"></td>
                            <td class="ws-skills">
                                <?php foreach ($activeSkills as $sk): $cid = 'sk' . $e['id'] . '_' . $sk['id']; ?>
                                    <input type="checkbox" class="btn-check" id="<?= $cid ?>" name="worker[<?= $e['id'] ?>][skills][]" value="<?= $sk['id'] ?>" <?= in_array($sk['id'], $e['skills'], true) ? 'checked' : '' ?>>
                                    <label class="ws-skill" for="<?= $cid ?>"><?= h($sk['name']) ?></label>
                                <?php endforeach; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="p-3"><button class="btn btn-primary btn-sm">Save</button></div>
        </form>
    </div>
</div>

<!-- 3. Skills list -->
<div class="card card-round mb-4" id="skills">
    <div class="card-header"><strong>3. Skills list</strong>
        <div class="small text-muted">Turn a skill off to hide it; ticks on people are kept.</div></div>
    <div class="card-body">
        <form method="post" class="mb-3">
            <?php csrf_field(); ?>
            <input type="hidden" name="action" value="save_skills">
            <div class="row g-2">
                <?php foreach ($skills as $sk): ?>
                    <div class="col-6 col-md-4 col-lg-3">
                        <div class="input-group input-group-sm">
                            <div class="input-group-text"><input type="checkbox" class="form-check-input mt-0" name="skill[<?= $sk['id'] ?>][active]" value="1" <?= $sk['is_active'] ? 'checked' : '' ?> title="In use"></div>
                            <input type="text" maxlength="60" class="form-control" name="skill[<?= $sk['id'] ?>][name]" value="<?= h($sk['name']) ?>">
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <button class="btn btn-primary btn-sm mt-3">Save</button>
        </form>
        <form method="post" class="row g-2 align-items-end">
            <?php csrf_field(); ?>
            <input type="hidden" name="action" value="add_skill">
            <div class="col-8 col-md-4"><input type="text" name="name" maxlength="60" class="form-control form-control-sm" placeholder="New skill, e.g. Painting" required></div>
            <div class="col-4 col-md-2"><button class="btn btn-outline-secondary btn-sm w-100"><i class="bi bi-plus-lg"></i> Add</button></div>
        </form>
    </div>
</div>

<!-- 4. Places -->
<div class="card card-round mb-4" id="places">
    <div class="card-header"><strong>4. Sites and homes</strong>
        <div class="small text-muted">“Both” means people live there and it is also a work site (e.g. Park Place). A site linked to a Reem project sends the day's plan to Reem on Save, and the dashboard shows planned vs recorded on site.</div>
        <?php if ($reemNote !== ''): ?><div class="small text-warning mt-1"><?= h($reemNote) ?></div><?php endif; ?></div>
    <div class="card-body">
        <form method="post" class="mb-4">
            <?php csrf_field(); ?>
            <input type="hidden" name="action" value="save_places">
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-2">
                    <thead><tr><th>Name</th><th>Area</th><th>Type</th><th>Reem project</th><th class="text-center">In use</th></tr></thead>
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
                            <td>
                                <?php if ($reemProjects || $p['reem_project_id']): ?>
                                    <select class="form-select form-select-sm" name="place[<?= $p['id'] ?>][reem]" <?= $p['kind'] === 'home' ? 'disabled' : '' ?>>
                                        <option value="">— not linked —</option>
                                        <?php foreach ($reemProjects as $rid => $rname): ?><option value="<?= $rid ?>" <?= $p['reem_project_id'] === $rid ? 'selected' : '' ?>><?= h($rname) ?></option><?php endforeach; ?>
                                        <?php if ($p['reem_project_id'] && !isset($reemProjects[$p['reem_project_id']])): ?><option value="<?= (int)$p['reem_project_id'] ?>" selected>Project #<?= (int)$p['reem_project_id'] ?></option><?php endif; ?>
                                    </select>
                                <?php else: ?><span class="small text-muted">—</span><?php endif; ?>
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

<?php
/**
 * Documents — add a document: 1) what is it for, 2) which one, 3) the file.
 * Saved into the store that kind already uses, so HR and Real Estate show it too.
 */
require_once __DIR__ . '/includes/docs_helper.php';
docs_require_access($conn);

$companies = docs_companies($conn);
$targets = [
    'employee' => ['Employee', 'user', 'Passport, visa, Emirates ID, labour contract…'],
    'company'  => ['Company', 'building-2', 'Trade licence, MOA, Ejari, VAT certificate…'],
    'building' => ['Building', 'home', 'Title deed, insurance, DEWA, NOC…'],
    'unit'     => ['Unit', 'door-open', 'Unit papers, inspection report…'],
    'lease'    => ['Lease / contract', 'file-signature', 'Tenancy contract, Ejari, cheques…'],
    'tenant'   => ['Tenant', 'users', 'Tenant passport, Emirates ID, trade licence…'],
];

$old = [];
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $old = $_POST;
    $res = docs_save($conn, $_POST, $_FILES['file'] ?? []);
    if ($res['ok']) {
        $_SESSION['docs_flash'] = [
            'ok' => true,
            'text' => 'Saved. You can find it here and on its ' . strtolower($targets[$_POST['for']][0] ?? '') . ' page.',
            'open' => docs_file_url(['src' => $res['src'], 'id' => $res['id']]),
        ];
        $q = trim((string)($_POST['target_label'] ?? ''));
        header('Location: index.php' . ($q !== '' ? '?q=' . rawurlencode($q) : ''));
        exit;
    }
    $error = $res['error'];
}

$pageTitle = 'Add document';
$pageStyles = '
.docs-step { font-size:.78rem; text-transform:uppercase; letter-spacing:.08em; color:var(--construction-muted-text); margin-bottom:8px; }
.docs-targets { display:grid; grid-template-columns:repeat(auto-fill, minmax(190px, 1fr)); gap:10px; }
.docs-target { display:flex; gap:10px; align-items:flex-start; padding:14px; border:2px solid var(--co-border); border-radius:14px; background:var(--co-bg-card); cursor:pointer; text-align:left; color:inherit; }
.docs-target:hover { border-color:var(--construction-primary); }
.docs-target.on { border-color:var(--construction-primary); background:color-mix(in srgb, var(--construction-primary) 10%, var(--co-bg-card)); }
.docs-target .t { font-weight:600; color:var(--construction-heading-color); }
.docs-target .s { font-size:.75rem; color:var(--construction-muted-text); }
.docs-results { border:1px solid var(--co-border); border-radius:12px; overflow:hidden; max-height:320px; overflow-y:auto; }
.docs-result { display:block; width:100%; text-align:left; padding:10px 14px; background:var(--co-bg-card); border:0; border-bottom:1px solid var(--co-border); color:inherit; }
.docs-result:hover { background:var(--co-bg-elevated); }
.docs-result .s { font-size:.78rem; color:var(--construction-muted-text); }
.docs-picked { display:flex; align-items:center; gap:10px; padding:12px 14px; border-radius:12px; border:2px solid var(--construction-primary); }
.docs-drop { border:2px dashed var(--co-border); border-radius:14px; padding:26px; text-align:center; cursor:pointer; }
.docs-drop.has { border-color:var(--construction-primary); border-style:solid; }
.form-control, .form-select { min-height:46px; }
';
require __DIR__ . '/includes/docs_layout_header.php';
?>

<?= co_ui_page_header(
    'Add document',
    'Three steps. It is saved in the right place, so HR and Real Estate see it too.',
    [['label' => 'Documents', 'href' => 'index.php'], ['label' => 'Add']],
    '<a href="index.php" class="btn btn-outline-secondary btn-sm">Back to search</a>'
) ?>

<?php if ($error !== ''): ?><div class="alert alert-danger"><?= h($error) ?></div><?php endif; ?>

<form method="post" enctype="multipart/form-data" id="docsForm" style="max-width:900px">
    <?php csrf_field(); ?>
    <input type="hidden" name="for" id="f_for" value="<?= h($old['for'] ?? '') ?>">
    <input type="hidden" name="target_id" id="f_target" value="<?= h($old['target_id'] ?? '') ?>">
    <input type="hidden" name="target_label" id="f_target_label" value="<?= h($old['target_label'] ?? '') ?>">
    <input type="hidden" id="f_target_company" value="<?= h($old['target_company'] ?? '') ?>" name="target_company">

    <div class="card card-round mb-3"><div class="card-body">
        <div class="docs-step">Step 1 · What is the document for?</div>
        <div class="docs-targets">
            <?php foreach ($targets as $k => [$label, $icon, $sub]): ?>
                <button type="button" class="docs-target" data-for="<?= h($k) ?>">
                    <i data-lucide="<?= h($icon) ?>" style="width:22px;height:22px;color:var(--construction-primary);flex-shrink:0"></i>
                    <span><span class="t d-block"><?= h($label) ?></span><span class="s"><?= h($sub) ?></span></span>
                </button>
            <?php endforeach; ?>
        </div>
    </div></div>

    <div class="card card-round mb-3 d-none" id="step2"><div class="card-body">
        <div class="docs-step">Step 2 · <span id="step2Title">Which one?</span></div>
        <div id="pickCompany" class="d-none">
            <select name="company_id" id="f_company" class="form-select">
                <option value="">Choose the company…</option>
                <?php foreach ($companies as $cid => $cname): ?>
                    <option value="<?= (int)$cid ?>" <?= (string)$cid === (string)($old['company_id'] ?? '') ? 'selected' : '' ?>><?= h($cname) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div id="pickSearch" class="d-none">
            <div id="pickedBox" class="docs-picked d-none mb-2">
                <i data-lucide="check-circle-2" style="width:20px;height:20px;color:var(--construction-primary)"></i>
                <div class="flex-grow-1"><div class="fw-semibold" id="pickedLabel"></div><div class="small text-muted" id="pickedSub"></div></div>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="pickAgain">Change</button>
            </div>
            <div id="searchBox">
                <input type="search" id="pickQ" class="form-control mb-2" placeholder="Type to search…" autocomplete="off">
                <div class="docs-results" id="pickResults"></div>
            </div>
        </div>
    </div></div>

    <div class="card card-round mb-3 d-none" id="step3"><div class="card-body">
        <div class="docs-step">Step 3 · The document</div>
        <div class="row g-3">
            <div class="col-12 col-md-6">
                <label class="form-label">Type</label>
                <select name="type" id="f_type" class="form-select" required><option value="">Choose…</option></select>
                <div class="small text-muted mt-1 d-none" id="noTypes">This company has no document types yet — it will be saved as a general document.</div>
            </div>
            <div class="col-12 col-md-6" id="titleWrap">
                <label class="form-label">Name <span class="text-muted small">(optional)</span></label>
                <input type="text" name="title" class="form-control" maxlength="200" value="<?= h($old['title'] ?? '') ?>" placeholder="e.g. Title deed 2026">
            </div>
            <div class="col-12 col-md-4">
                <label class="form-label">Number <span class="text-muted small">(optional)</span></label>
                <input type="text" name="number" class="form-control" maxlength="100" value="<?= h($old['number'] ?? '') ?>">
            </div>
            <div class="col-6 col-md-4">
                <label class="form-label">Issue date <span class="text-muted small">(optional)</span></label>
                <input type="date" name="issued" class="form-control" value="<?= h($old['issued'] ?? '') ?>">
            </div>
            <div class="col-6 col-md-4">
                <label class="form-label">Expiry date</label>
                <input type="date" name="expiry" id="f_expiry" class="form-control" value="<?= h($old['expiry'] ?? '') ?>">
                <div class="form-check mt-1" id="noExpiryWrap">
                    <input class="form-check-input" type="checkbox" name="no_expiry" value="1" id="f_noexp" <?= !empty($old['no_expiry']) ? 'checked' : '' ?>>
                    <label class="form-check-label small" for="f_noexp">No expiry date</label>
                </div>
            </div>
            <div class="col-12">
                <label class="form-label">File</label>
                <label class="docs-drop d-block" id="drop">
                    <input type="file" name="file" id="f_file" class="d-none" required>
                    <i data-lucide="upload-cloud" style="width:30px;height:30px;color:var(--construction-primary)"></i>
                    <div class="fw-semibold mt-1" id="dropText">Tap to choose the file</div>
                    <div class="small text-muted" id="dropHint">PDF or photo, up to 10 MB</div>
                </label>
            </div>
            <div class="col-12">
                <label class="form-label">Note <span class="text-muted small">(optional)</span></label>
                <input type="text" name="notes" class="form-control" maxlength="255" value="<?= h($old['notes'] ?? '') ?>">
            </div>
            <div class="col-12 small text-muted d-none" id="tenantNote">
                <i data-lucide="info" style="width:14px;height:14px"></i> Lease and unit documents also show to the tenant in their portal, the same as when added in Real Estate.
            </div>
            <div class="col-12">
                <button class="btn btn-primary btn-lg px-5" id="saveBtn"><i data-lucide="save" style="width:18px;height:18px"></i> Save document</button>
            </div>
        </div>
    </div></div>
</form>

<?php
$jsTargets = [];
foreach ($targets as $k => $t) $jsTargets[$k] = $t[0];
ob_start(); ?>
<script>
(function () {
    var TARGETS = <?= json_encode($jsTargets) ?>;
    var OLD_TYPE = <?= json_encode((string)($old['type'] ?? '')) ?>;
    var $ = function (id) { return document.getElementById(id); };
    var forEl = $('f_for'), targetEl = $('f_target'), labelEl = $('f_target_label'), tcoEl = $('f_target_company');
    var timer = null;

    function show(el, on) { el.classList.toggle('d-none', !on); }
    function icons() { if (window.lucide) lucide.createIcons(); }

    function loadTypes(companyId) {
        var f = forEl.value, sel = $('f_type');
        sel.innerHTML = '<option value="">Loading…</option>';
        fetch('lookup.php?types=1&for=' + encodeURIComponent(f) + '&company_id=' + encodeURIComponent(companyId || ''), {credentials: 'same-origin'})
            .then(function (r) { return r.json(); })
            .then(function (d) {
                var keys = Object.keys(d.types || {});
                sel.innerHTML = '<option value="">Choose…</option>';
                keys.forEach(function (k) {
                    var o = document.createElement('option'); o.value = k; o.textContent = d.types[k];
                    if (k === OLD_TYPE) o.selected = true;
                    sel.appendChild(o);
                });
                var none = keys.length === 0;
                sel.required = !none; show(sel, !none); show($('noTypes'), none);
            })
            .catch(function () { sel.innerHTML = '<option value="">Could not load types</option>'; });
    }

    function step3(companyId) {
        var f = forEl.value;
        show($('step3'), true);
        show($('noExpiryWrap'), f === 'employee');
        show($('titleWrap'), f !== 'employee');
        show($('tenantNote'), f === 'lease' || f === 'unit');
        $('dropHint').textContent = (f === 'employee' || f === 'company') ? 'PDF, JPG or PNG, up to 10 MB' : 'PDF, photo, Word or Excel, up to 10 MB';
        $('f_file').accept = (f === 'employee' || f === 'company') ? '.pdf,.jpg,.jpeg,.png' : '.pdf,.jpg,.jpeg,.png,.doc,.docx,.xls,.xlsx';
        loadTypes(companyId);
        icons();
    }

    function picked(item) {
        targetEl.value = item.id; labelEl.value = item.label; tcoEl.value = item.company_id;
        $('pickedLabel').textContent = item.label; $('pickedSub').textContent = item.sub || '';
        show($('pickedBox'), true); show($('searchBox'), false);
        step3(item.company_id);
    }

    function search() {
        var q = $('pickQ').value, box = $('pickResults');
        fetch('lookup.php?for=' + encodeURIComponent(forEl.value) + '&q=' + encodeURIComponent(q), {credentials: 'same-origin'})
            .then(function (r) { return r.json(); })
            .then(function (d) {
                box.innerHTML = '';
                (d.items || []).forEach(function (it) {
                    var b = document.createElement('button'); b.type = 'button'; b.className = 'docs-result';
                    var t = document.createElement('div'); t.className = 'fw-semibold'; t.textContent = it.label;
                    var s = document.createElement('div'); s.className = 's'; s.textContent = it.sub || '';
                    b.appendChild(t); b.appendChild(s);
                    b.addEventListener('click', function () { picked(it); });
                    box.appendChild(b);
                });
                if (!box.children.length) box.innerHTML = '<div class="p-3 small text-muted">Nothing found. Try a shorter word.</div>';
            });
    }

    function choose(f, keep) {
        forEl.value = f;
        document.querySelectorAll('.docs-target').forEach(function (b) { b.classList.toggle('on', b.dataset.for === f); });
        show($('step2'), true);
        $('step2Title').textContent = 'Which ' + TARGETS[f].toLowerCase() + '?';
        var isCo = f === 'company';
        show($('pickCompany'), isCo); show($('pickSearch'), !isCo);
        if (!keep) { targetEl.value = ''; labelEl.value = ''; tcoEl.value = ''; OLD_TYPE = ''; }
        show($('step3'), false);
        if (isCo) {
            if ($('f_company').value) { labelEl.value = $('f_company').selectedOptions[0].textContent; step3($('f_company').value); }
        } else if (keep && targetEl.value) {
            picked({id: targetEl.value, label: labelEl.value, sub: '', company_id: tcoEl.value});
        } else {
            show($('pickedBox'), false); show($('searchBox'), true);
            $('pickQ').value = ''; search(); $('pickQ').focus();
        }
    }

    document.querySelectorAll('.docs-target').forEach(function (b) {
        b.addEventListener('click', function () { choose(b.dataset.for, false); });
    });
    $('pickQ').addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(search, 250); });
    $('pickAgain').addEventListener('click', function () {
        targetEl.value = ''; show($('pickedBox'), false); show($('searchBox'), true); show($('step3'), false); $('pickQ').focus();
    });
    $('f_company').addEventListener('change', function () {
        if (this.value) { labelEl.value = this.selectedOptions[0].textContent; step3(this.value); } else show($('step3'), false);
    });
    $('f_file').addEventListener('change', function () {
        var f = this.files[0];
        $('dropText').textContent = f ? f.name : 'Tap to choose the file';
        $('drop').classList.toggle('has', !!f);
    });
    $('f_noexp').addEventListener('change', function () { if (this.checked) $('f_expiry').value = ''; });
    $('docsForm').addEventListener('submit', function (e) {
        if (forEl.value !== 'company' && !targetEl.value) { e.preventDefault(); alert('Please pick who or what the document is for (step 2).'); return; }
        $('saveBtn').disabled = true; $('saveBtn').textContent = 'Saving…';
    });

    if (forEl.value && TARGETS[forEl.value]) choose(forEl.value, true);
})();
</script>
<?php
$pageScripts = ob_get_clean();
require __DIR__ . '/includes/docs_layout_footer.php';

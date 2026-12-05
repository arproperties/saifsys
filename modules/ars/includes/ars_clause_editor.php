<?php
/**
 * The clause editor: a dropdown of the clauses, and under it the chosen clause in English and Arabic side by side.
 * Used by the Clauses popup of a contract (rental_contract.php) and by the Standard clauses page (rental_contract_clauses.php).
 *
 * $ce = [
 *   'mode'     => 'contract' | 'standard',
 *   'list'     => clauses in order (acl_contract_clauses / acl_standard(..., false)),
 *   'std'      => acl_standard_by_key(), for "changed" / "added",
 *   'editable' => bool (a draft contract, or the standard clauses),
 *   'post'     => hidden fields every form sends (action, id …),
 *   'missing'  => standard clauses the contract does not have (contract mode),
 *   'show'     => ckey to open first,
 * ]
 */

$ceE = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$ceHidden = function (array $extra = []) use ($ce, $ceE): string {
    $out = '<input type="hidden" name="_csrf" value="' . $ceE(csrf_token()) . '">';
    foreach ($ce['post'] + $extra as $k => $v) {
        $out .= '<input type="hidden" name="' . $ceE($k) . '" value="' . $ceE($v) . '">';
    }
    return $out;
};
$ceStatus = fn($c) => $ce['mode'] === 'contract' ? acl_status($c, $ce['std']) : '';
$ceShow = $ce['show'] !== '' ? $ce['show'] : ($ce['list'][0]['ckey'] ?? 'new');
$ceNum = 0;
?>
<div class="ce" data-mode="<?= $ceE($ce['mode']) ?>">
    <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
        <label class="small fw-semibold mb-0" for="ceSelect">Clause</label>
        <select class="form-select form-select-sm ce-select" id="ceSelect" style="max-width:520px">
            <?php foreach ($ce['list'] as $c): $st = $ceStatus($c); $off = $ce['mode'] === 'standard' && empty($c['is_active']); ?>
                <option value="<?= $ceE($c['ckey']) ?>" <?= $c['ckey'] === $ceShow ? 'selected' : '' ?>>
                    <?= $c['ckey'] === 'intro' ? '' : (++$ceNum) . '. ' ?><?= $ceE(acl_name($c)) ?><?= $st === 'changed' ? '  ● changed' : ($st === 'added' ? '  ● added' : '') ?><?= $off ? '  (off)' : '' ?>
                </option>
            <?php endforeach; ?>
            <?php if ($ce['editable']): ?>
                <option disabled>──────────</option>
                <option value="new" <?= $ceShow === 'new' ? 'selected' : '' ?>>+ New clause</option>
                <?php foreach ($ce['missing'] as $m): ?>
                    <option value="add:<?= $ceE($m['ckey']) ?>">↺ Add back: <?= $ceE(acl_name($m)) ?></option>
                <?php endforeach; ?>
            <?php endif; ?>
        </select>
    </div>

    <?php
    $panels = $ce['list'];
    if ($ce['editable']) {
        $panels[] = ['ckey' => 'new', 'title_en' => '', 'body_en' => '', 'title_ar' => '', 'body_ar' => '', 'split' => false, 'is_active' => 1];
    }
    foreach ($panels as $i => $c):
        $isNew = $c['ckey'] === 'new';
        $st = $isNew ? '' : $ceStatus($c);
        $ro = $ce['editable'] ? '' : 'readonly';
    ?>
    <div class="ce-panel <?= $c['ckey'] === $ceShow ? '' : 'd-none' ?>" data-ckey="<?= $ceE($c['ckey']) ?>">
        <?php if ($st !== ''): ?>
            <div class="small mb-2"><span class="badge text-bg-warning"><?= $st === 'changed' ? 'Changed in this contract' : 'Added to this contract only' ?></span>
                <?php if ($st === 'changed'): ?><span class="text-muted">The standard wording is different. Only this contract has this wording.</span><?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($ce['mode'] === 'standard' && !$isNew && empty($c['is_active'])): ?>
            <div class="small mb-2"><span class="badge text-bg-secondary">Off</span> <span class="text-muted">New contracts do not get this clause.</span></div>
        <?php endif; ?>
        <form method="POST" class="ce-form">
            <?= $ceHidden(['do' => 'save', 'ckey' => $c['ckey']]) ?>
            <div class="row g-3">
                <div class="col-lg-6">
                    <div class="small fw-semibold mb-1">English</div>
                    <?php if ($c['ckey'] !== 'intro'): ?>
                        <input type="text" name="title_en" class="form-control form-control-sm mb-2 ce-t" placeholder="Title, e.g. Clause Eighteen: Pets" maxlength="300" value="<?= $ceE($c['title_en']) ?>" data-orig="<?= $ceE($c['title_en']) ?>" data-lang="en" <?= $ro ?>>
                    <?php endif; ?>
                    <textarea name="body_en" class="form-control form-control-sm ce-t" rows="10" placeholder="The text. Each line is a paragraph." data-orig="<?= $ceE($c['body_en']) ?>" data-lang="en" <?= $ro ?>><?= $ceE($c['body_en']) ?></textarea>
                </div>
                <div class="col-lg-6" dir="rtl">
                    <div class="small fw-semibold mb-1">العربية</div>
                    <?php if ($c['ckey'] !== 'intro'): ?>
                        <input type="text" name="title_ar" class="form-control form-control-sm mb-2 ce-t" placeholder="العنوان" maxlength="300" value="<?= $ceE($c['title_ar']) ?>" data-orig="<?= $ceE($c['title_ar']) ?>" data-lang="ar" <?= $ro ?>>
                    <?php endif; ?>
                    <textarea name="body_ar" class="form-control form-control-sm ce-t" rows="10" placeholder="النص. كل سطر فقرة." data-orig="<?= $ceE($c['body_ar']) ?>" data-lang="ar" <?= $ro ?>><?= $ceE($c['body_ar']) ?></textarea>
                </div>
            </div>
            <?php if ($ce['editable']): ?>
                <div class="small text-muted mt-2">
                    <i class="bi bi-info-circle"></i> Words in <code>{{ }}</code>, such as <code>{{RENT}}</code> or <code>{{TENANT_NAME}}</code>, are form fields:
                    they are filled in from the contract form. <?= $ce['mode'] === 'contract' ? 'To change them, edit the form.' : 'They are changed on each contract\'s form.' ?>
                </div>
                <div class="small text-warning-emphasis mt-1 d-none ce-warn"><i class="bi bi-exclamation-triangle"></i> <span></span></div>
                <div class="d-flex flex-wrap gap-2 mt-3">
                    <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-save"></i> <?= $isNew ? 'Add clause' : 'Save clause' ?></button>
                </div>
            <?php endif; ?>
        </form>
        <?php if ($ce['editable'] && !$isNew): ?>
            <div class="d-flex flex-wrap gap-2 mt-2">
                <?php if ($c['ckey'] !== 'intro'): ?>
                    <form method="POST" class="ce-form"><?= $ceHidden(['do' => 'up', 'ckey' => $c['ckey']]) ?><button class="btn btn-sm btn-outline-secondary" title="Move up"><i class="bi bi-arrow-up"></i></button></form>
                    <form method="POST" class="ce-form"><?= $ceHidden(['do' => 'down', 'ckey' => $c['ckey']]) ?><button class="btn btn-sm btn-outline-secondary" title="Move down"><i class="bi bi-arrow-down"></i></button></form>
                <?php endif; ?>
                <?php if ($ce['mode'] === 'contract' && $st === 'changed'): ?>
                    <form method="POST" class="ce-form" onsubmit="return confirm('Put this clause back to the standard wording?');"><?= $ceHidden(['do' => 'reset', 'ckey' => $c['ckey']]) ?><button class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-counterclockwise"></i> Back to standard</button></form>
                <?php endif; ?>
                <?php if ($ce['mode'] === 'contract' && $c['ckey'] !== 'intro'): ?>
                    <form method="POST" class="ce-form" onsubmit="return confirm('Remove this clause from this contract?');"><?= $ceHidden(['do' => 'remove', 'ckey' => $c['ckey']]) ?><button class="btn btn-sm btn-outline-danger"><i class="bi bi-x-circle"></i> Remove from this contract</button></form>
                <?php endif; ?>
                <?php if ($ce['mode'] === 'standard' && $c['ckey'] !== 'intro'): ?>
                    <form method="POST" class="ce-form"><?= $ceHidden(['do' => 'toggle', 'ckey' => $c['ckey']]) ?><button class="btn btn-sm <?= empty($c['is_active']) ? 'btn-outline-success' : 'btn-outline-danger' ?>"><i class="bi bi-power"></i> <?= empty($c['is_active']) ? 'Switch on' : 'Switch off' ?></button></form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>

    <?php foreach ($ce['editable'] ? $ce['missing'] : [] as $m): ?>
        <div class="ce-panel d-none" data-ckey="add:<?= $ceE($m['ckey']) ?>">
            <div class="row g-3 small">
                <div class="col-lg-6"><div class="fw-semibold"><?= $ceE($m['title_en']) ?></div><div style="white-space:pre-line"><?= $ceE($m['body_en']) ?></div></div>
                <div class="col-lg-6" dir="rtl"><div class="fw-semibold"><?= $ceE($m['title_ar']) ?></div><div style="white-space:pre-line"><?= $ceE($m['body_ar']) ?></div></div>
            </div>
            <form method="POST" class="ce-form mt-3"><?= $ceHidden(['do' => 'add_std', 'ckey' => $m['ckey']]) ?><button class="btn btn-sm btn-primary"><i class="bi bi-plus-lg"></i> Add this clause back</button></form>
        </div>
    <?php endforeach; ?>
</div>
<script>
(function () {
    var root = document.currentScript.previousElementSibling;
    var sel = root.querySelector('.ce-select');
    function show() {
        root.querySelectorAll('.ce-panel').forEach(function (p) { p.classList.toggle('d-none', p.dataset.ckey !== sel.value); });
    }
    sel.addEventListener('change', show);
    // Fields go in at the cursor of the box last typed in (English body by default).
    root.querySelectorAll('.ce-panel').forEach(function (panel) {
        var last = panel.querySelector('textarea[name=body_en]');
        panel.querySelectorAll('.ce-t').forEach(function (t) { t.addEventListener('focus', function () { last = t; }); });
        panel.querySelectorAll('.ce-field').forEach(function (b) {
            b.addEventListener('click', function () {
                if (!last || last.readOnly) return;
                var s = last.selectionStart || 0, e = last.selectionEnd || 0;
                last.value = last.value.slice(0, s) + b.textContent + last.value.slice(e);
                last.focus(); last.selectionStart = last.selectionEnd = s + b.textContent.length;
                last.dispatchEvent(new Event('input'));
            });
        });
        // One language changed and not the other: say so.
        var warn = panel.querySelector('.ce-warn');
        function check() {
            if (!warn) return;
            var changed = { en: false, ar: false };
            panel.querySelectorAll('.ce-t').forEach(function (t) { if (t.value.trim() !== (t.dataset.orig || '').trim()) changed[t.dataset.lang] = true; });
            var msg = changed.en && !changed.ar ? 'English changed, Arabic not changed.' : (changed.ar && !changed.en ? 'Arabic changed, English not changed.' : '');
            warn.classList.toggle('d-none', msg === '' || panel.dataset.ckey === 'new');
            warn.querySelector('span').textContent = msg;
        }
        panel.querySelectorAll('.ce-t').forEach(function (t) { t.addEventListener('input', check); });
    });
    // Unsaved changes in the contract form (rental_contract.php) are lost when a clause is saved: ask first.
    root.querySelectorAll('.ce-form').forEach(function (f) {
        f.addEventListener('submit', function (ev) {
            if (window.arcFormDirty && !confirm('The changes you typed in the contract form are not saved yet and will be lost. Go on?')) {
                ev.preventDefault();
            }
        });
    });
})();
</script>

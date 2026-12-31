<?php
/**
 * Documents — find any document: one search box over every store.
 */
require_once __DIR__ . '/includes/docs_helper.php';
docs_require_access($conn);

$kinds = docs_kinds();
$companies = docs_companies($conn);

$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
$kind = isset($kinds[$_GET['kind'] ?? '']) ? (string)$_GET['kind'] : '';
$companyId = (int)($_GET['company'] ?? 0);
if (!isset($companies[$companyId])) $companyId = 0;
$state = in_array($_GET['state'] ?? '', ['attention', 'expired', 'soon', 'nofile'], true) ? (string)$_GET['state'] : '';
$page = max(1, (int)($_GET['page'] ?? 1));

$all = docs_all($conn);

// Counts for the cards and chips follow the company + search, not the kind/state picked.
$base = docs_filter($all, '', $companyId, '', $q);
$count = ['total' => count($base), 'expired' => 0, 'soon' => 0, 'nofile' => 0];
$byKind = array_fill_keys(array_keys($kinds), 0);
foreach ($base as $r) {
    if ($r['state'] === 'expired') $count['expired']++;
    if ($r['state'] === 'soon') $count['soon']++;
    if (!$r['has_file']) $count['nofile']++;
    $byKind[$r['kind']]++;
}

$rows = docs_filter($all, $kind, $companyId, $state, $q);
docs_sort($rows);
$total = count($rows);
$pages = max(1, (int)ceil($total / DOCS_PER_PAGE));
$page = min($page, $pages);
$shown = array_slice($rows, ($page - 1) * DOCS_PER_PAGE, DOCS_PER_PAGE);

$url = function (array $change = []) use ($q, $kind, $companyId, $state) {
    $p = array_merge(['q' => $q, 'kind' => $kind, 'company' => $companyId ?: '', 'state' => $state], $change);
    $p = array_filter($p, fn($v) => $v !== '' && $v !== null && $v !== 0);
    return 'index.php' . ($p ? '?' . http_build_query($p) : '');
};

$flash = $_SESSION['docs_flash'] ?? null;
unset($_SESSION['docs_flash']);

$pageTitle = 'Find documents';
$pageStyles = '
.docs-search { position:relative; }
.docs-search input { height:56px; font-size:1.1rem; padding-left:48px; border-radius:14px; }
.docs-search .ico { position:absolute; left:16px; top:50%; transform:translateY(-50%); color:var(--construction-muted-text); }
.docs-chips { display:flex; flex-wrap:wrap; gap:8px; }
.docs-chip { display:inline-flex; align-items:center; gap:6px; padding:7px 14px; border-radius:999px; border:1px solid var(--co-border); background:var(--co-bg-card); color:var(--construction-heading-color); text-decoration:none; font-size:.88rem; }
.docs-chip:hover { border-color:var(--construction-primary); color:var(--construction-heading-color); }
.docs-chip.on, .docs-chip.on:hover { background:var(--construction-primary); border-color:var(--construction-primary); color:#04201c !important; font-weight:600; }
.docs-chip.on .n { opacity:.85; }
.docs-chip .n { font-size:.75rem; opacity:.75; }
.docs-list { display:flex; flex-direction:column; gap:8px; }
.docs-row { display:flex; align-items:center; gap:14px; padding:12px 14px; border:1px solid var(--co-border); border-radius:14px; background:var(--co-bg-card); }
.docs-row.expired { border-left:4px solid var(--construction-danger, #ef4444); }
.docs-row.soon { border-left:4px solid var(--construction-warning, #f59e0b); }
.docs-ic { width:42px; height:42px; border-radius:12px; display:grid; place-items:center; flex-shrink:0; background:color-mix(in srgb, var(--construction-primary) 14%, transparent); color:var(--construction-primary); }
.docs-main { min-width:0; flex:1; }
.docs-title { font-weight:600; color:var(--construction-heading-color); }
.docs-owner { font-size:.88rem; }
.docs-meta { font-size:.78rem; color:var(--construction-muted-text); }
.docs-exp { text-align:right; font-size:.82rem; white-space:nowrap; }
.docs-exp .big { font-weight:600; }
.docs-btns { display:flex; gap:6px; flex-shrink:0; }
.docs-tag { font-size:.68rem; padding:1px 7px; border-radius:999px; background:rgba(148,163,184,.18); color:var(--construction-muted-text); margin-left:6px; }
@media (max-width: 767px) {
  .docs-row { flex-wrap:wrap; }
  .docs-exp { text-align:left; order:3; width:100%; padding-left:56px; }
  .docs-btns { order:4; width:100%; padding-left:56px; }
}
';
require __DIR__ . '/includes/docs_layout_header.php';
?>

<?= co_ui_page_header(
    'Documents',
    'Every document in one place — employees, companies, buildings, leases, tenants and suppliers',
    [['label' => 'Documents'], ['label' => 'Find']],
    '<a href="add.php" class="btn btn-primary"><i data-lucide="upload" style="width:16px;height:16px"></i> Add document</a>'
) ?>

<?php if ($flash): ?>
    <div class="alert alert-<?= $flash['ok'] ? 'success' : 'danger' ?>"><?= h($flash['text']) ?>
        <?php if (!empty($flash['open'])): ?> <a href="<?= h($flash['open']) ?>" target="_blank" class="alert-link">Open it</a><?php endif; ?>
    </div>
<?php endif; ?>

<form method="get" action="index.php" class="mb-3">
    <input type="hidden" name="kind" value="<?= h($kind) ?>">
    <input type="hidden" name="state" value="<?= h($state) ?>">
    <div class="row g-2 align-items-center">
        <div class="col-12 col-lg">
            <div class="docs-search">
                <i data-lucide="search" class="ico" style="width:22px;height:22px"></i>
                <input type="search" name="q" value="<?= h($q) ?>" class="form-control" placeholder="Type a name, unit, building, employee code, passport or document number…" autofocus>
            </div>
        </div>
        <?php if (count($companies) > 1): ?>
        <div class="col-8 col-lg-3">
            <select name="company" class="form-select" style="height:56px;border-radius:14px" onchange="this.form.submit()">
                <option value="">All companies</option>
                <?php foreach ($companies as $cid => $cname): ?>
                    <option value="<?= (int)$cid ?>" <?= $cid === $companyId ? 'selected' : '' ?>><?= h($cname) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div class="col-4 col-lg-auto">
            <button class="btn btn-primary w-100" style="height:56px;border-radius:14px;min-width:110px">Search</button>
        </div>
    </div>
</form>

<div class="docs-chips mb-3">
    <a href="<?= h($url(['kind' => '', 'page' => ''])) ?>" class="docs-chip <?= $kind === '' ? 'on' : '' ?>">All <span class="n"><?= number_format($count['total']) ?></span></a>
    <?php foreach ($kinds as $k => $info): if (!$byKind[$k] && $kind !== $k) continue; ?>
        <a href="<?= h($url(['kind' => $k, 'page' => ''])) ?>" class="docs-chip <?= $kind === $k ? 'on' : '' ?>">
            <i data-lucide="<?= h($info['icon']) ?>" style="width:14px;height:14px"></i><?= h($info['label']) ?> <span class="n"><?= number_format($byKind[$k]) ?></span>
        </a>
    <?php endforeach; ?>
</div>

<div class="row g-3 mb-4">
    <div class="col-6 col-md-3"><?= co_ui_kpi(['label' => 'All documents', 'value' => number_format($count['total']), 'icon' => 'files', 'tone' => 'info', 'href' => $url(['state' => '', 'page' => ''])]) ?></div>
    <div class="col-6 col-md-3"><?= co_ui_kpi(['label' => 'Expired', 'value' => number_format($count['expired']), 'icon' => 'alert-octagon', 'tone' => $count['expired'] ? 'danger' : 'teal', 'href' => $url(['state' => 'expired', 'page' => '']), 'sub' => 'Need renewing']) ?></div>
    <div class="col-6 col-md-3"><?= co_ui_kpi(['label' => 'Expiring in ' . DOCS_SOON_DAYS . ' days', 'value' => number_format($count['soon']), 'icon' => 'clock', 'tone' => $count['soon'] ? 'warning' : 'teal', 'href' => $url(['state' => 'soon', 'page' => '']), 'sub' => 'Renew soon']) ?></div>
    <div class="col-6 col-md-3"><?= co_ui_kpi(['label' => 'No file attached', 'value' => number_format($count['nofile']), 'icon' => 'file-x', 'href' => $url(['state' => 'nofile', 'page' => '']), 'sub' => 'Details only']) ?></div>
</div>

<div class="d-flex align-items-center flex-wrap gap-2 mb-2">
    <strong><?= number_format($total) ?> document<?= $total === 1 ? '' : 's' ?></strong>
    <?php if ($state !== ''): ?>
        <span class="docs-tag"><?= h(['attention' => 'Needs attention', 'expired' => 'Expired', 'soon' => 'Expiring soon', 'nofile' => 'No file'][$state]) ?></span>
        <a href="<?= h($url(['state' => '', 'page' => ''])) ?>" class="small">show all</a>
    <?php endif; ?>
    <span class="small text-muted ms-auto">Expired and expiring documents are shown first</span>
</div>

<?php if (!$shown): ?>
    <div class="card card-round"><div class="card-body">
        <?= co_ui_empty($q !== '' ? 'Nothing found for "' . $q . '". Try fewer words, or a unit or employee code.' : 'No documents here yet.', 'search-x') ?>
    </div></div>
<?php else: ?>
<div class="docs-list">
    <?php foreach ($shown as $r):
        $info = $kinds[$r['kind']];
        $who = $r['kind'] === 'company' ? $r['company'] : $r['owner']; ?>
    <div class="docs-row <?= h($r['state']) ?>">
        <div class="docs-ic"><i data-lucide="<?= h($info['icon']) ?>" style="width:20px;height:20px"></i></div>
        <div class="docs-main">
            <div class="docs-title"><?= h($r['title']) ?><?php if ($r['number'] !== ''): ?> <span class="text-muted fw-normal small">· <?= h($r['number']) ?></span><?php endif; ?></div>
            <div class="docs-owner"><?= h($who) ?><?php if ($r['left']): ?><span class="docs-tag">left</span><?php endif; ?>
                <?php if ($r['owner_sub'] !== ''): ?><span class="text-muted small"> · <?= h($r['owner_sub']) ?></span><?php endif; ?></div>
            <div class="docs-meta"><?= h($info['one']) ?><?= $r['kind'] !== 'company' && $r['company'] !== '' ? ' · ' . h($r['company']) : '' ?><?= $r['added'] ? ' · added ' . h(docs_date($r['added'])) : '' ?></div>
        </div>
        <div class="docs-exp">
            <?php if ($r['state'] === 'expired'): ?>
                <div class="big text-danger">Expired</div><div class="text-muted"><?= h(docs_date($r['expiry'])) ?> · <?= abs($r['days']) ?> days ago</div>
            <?php elseif ($r['state'] === 'soon'): ?>
                <div class="big text-warning"><?= $r['days'] === 0 ? 'Expires today' : 'In ' . $r['days'] . ' day' . ($r['days'] === 1 ? '' : 's') ?></div><div class="text-muted"><?= h(docs_date($r['expiry'])) ?></div>
            <?php elseif ($r['state'] === 'ok'): ?>
                <div class="text-muted">Expires</div><div><?= h(docs_date($r['expiry'])) ?></div>
            <?php else: ?>
                <div class="text-muted">No expiry</div>
            <?php endif; ?>
        </div>
        <div class="docs-btns">
            <?php if ($r['has_file']): ?>
                <a href="<?= h(docs_file_url($r)) ?>" target="_blank" rel="noopener" class="btn btn-primary btn-sm"><i data-lucide="eye" style="width:14px;height:14px"></i> Open</a>
                <a href="<?= h(docs_file_url($r, true)) ?>" class="btn btn-outline-secondary btn-sm" title="Download"><i data-lucide="download" style="width:14px;height:14px"></i></a>
            <?php else: ?>
                <span class="btn btn-sm btn-outline-secondary disabled">No file</span>
            <?php endif; ?>
            <?php if ($r['page'] !== ''): ?>
                <a href="<?= h($r['page']) ?>" class="btn btn-outline-secondary btn-sm" title="Go to <?= h($r['page_label']) ?>"><i data-lucide="external-link" style="width:14px;height:14px"></i></a>
            <?php endif; ?>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<?php if ($pages > 1): ?>
<nav class="mt-3 d-flex justify-content-center gap-2 align-items-center">
    <?php if ($page > 1): ?><a class="btn btn-outline-secondary btn-sm" href="<?= h($url(['page' => $page - 1])) ?>">← Previous</a><?php endif; ?>
    <span class="small text-muted">Page <?= $page ?> of <?= $pages ?></span>
    <?php if ($page < $pages): ?><a class="btn btn-outline-secondary btn-sm" href="<?= h($url(['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
</nav>
<?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/includes/docs_layout_footer.php'; ?>

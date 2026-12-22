<?php
/**
 * Finance > Supplier Groups: which payable account (group) each supplier sits
 * under. Groups not saved yet are proposed from the supplier's past entries or
 * its name; Save keeps every row as shown. A voucher line then takes the
 * supplier's group as its ledger account when the supplier is picked.
 */
require_once __DIR__ . '/../includes/fin_context.php';
require_once __DIR__ . '/../includes/fin_voucher_helper.php';
require_once __DIR__ . '/../includes/fin_partner_group_helper.php';

$tableOk = fin_coa_table_ready($conn) && fin_voucher_tables_ready($conn) && fin_pgroup_ready($conn);
$msg = $_GET['msg'] ?? '';
$err = '';

if ($tableOk && $company && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    // One JSON field, so a long list never runs into PHP's limit on form fields.
    $choices = json_decode((string)($_POST['groups'] ?? ''), true);
    try {
        if (!is_array($choices)) {
            throw new InvalidArgumentException('Nothing was sent. Reload the page and try again.');
        }
        $conn->beginTransaction();
        $n = fin_pgroup_save($conn, $companyId, $choices, $userId);
        $conn->commit();
        header('Location: fin_supplier_groups.php?msg=' . urlencode($n . ' supplier group' . ($n === 1 ? '' : 's') . ' saved.'));
        exit;
    } catch (Throwable $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        if ($e instanceof InvalidArgumentException) {
            $err = $e->getMessage();
        } else {
            error_log('fin_supplier_groups: ' . $e->getMessage());
            $err = 'The supplier groups could not be saved.';
        }
    }
}

$groups = ($tableOk && $company) ? fin_pgroup_accounts($conn, $companyId) : [];
$rows = $groups ? fin_pgroup_suppliers($conn, $companyId) : [];
$counts = array_fill_keys(array_keys(FIN_PGROUP_HOW), 0);
foreach ($rows as $r) {
    $counts[$r['how']]++;
}

$pageTitle = 'Supplier Groups';
$finActive = 'sgroups';
$pageSubtitle = $rows ? count($rows) . ' suppliers' : '';
$pageStyles = '
  .sg-table td { vertical-align: middle; }
  .sg-table select { min-width: 260px; }
  .sg-how { font-size: .72rem; }
  .sg-bar { position: sticky; bottom: 0; z-index: 5; background: #f8f9fb; border-top: 1px solid #dfe3e8; padding: .75rem 1rem; }
  body.dark-mode .sg-bar { background: rgba(30,41,59,.98); border-color: #334155; }';
require __DIR__ . '/../includes/fin_layout_header.php';
?>

  <?php if ($msg): ?><div class="alert alert-success"><?= h($msg) ?></div><?php endif; ?>
  <?php if ($err): ?><div class="alert alert-danger"><?= h($err) ?></div><?php endif; ?>

  <?php if (!$tableOk): ?>
    <div class="alert alert-warning">Run migrations/fin_chart_of_accounts.sql, fin_ledger_entries.sql, fin_vouchers.sql and fin_partners.sql first.</div>
  <?php elseif (!$company): ?>
    <div class="alert alert-warning">Select a company to see its suppliers.</div>
  <?php elseif (!$groups): ?>
    <div class="alert alert-info">This company's chart has no supplier group accounts (such as Building Materials Suppliers or Service Providers under Accounts Payables).</div>
  <?php elseif (!$rows): ?>
    <div class="alert alert-info">This company has no suppliers yet.</div>
  <?php else: ?>

  <div class="alert alert-light border small">
    Each supplier's group is the ledger account a voucher line takes when you pick that supplier.
    Groups not saved yet are proposed: <strong>Used before</strong> means the supplier was already posted to that account, <strong>From name</strong> is a guess from words in the name, and <strong>Not matched</strong> means Service Providers.
    Change the ones that are wrong, then <strong>Save all</strong>.
  </div>

  <div class="card mb-3">
    <div class="card-body">
      <div class="row g-2 align-items-end">
        <div class="col-md-4">
          <label class="form-label small mb-1" for="sgSearch">Search</label>
          <input class="form-control form-control-sm" id="sgSearch" placeholder="Supplier name">
        </div>
        <div class="col-md-4">
          <label class="form-label small mb-1" for="sgGroup">Group</label>
          <select class="form-select form-select-sm" id="sgGroup">
            <option value="">All groups</option>
            <?php foreach ($groups as $g): ?>
              <option value="<?= (int)$g['id'] ?>"><?= h($g['code'] . ' ' . $g['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-4">
          <label class="form-label small mb-1" for="sgHow">Status</label>
          <select class="form-select form-select-sm" id="sgHow">
            <option value="">All (<?= count($rows) ?>)</option>
            <?php foreach (FIN_PGROUP_HOW as $k => $label): ?>
              <option value="<?= h($k) ?>"><?= h($label) ?> (<?= (int)$counts[$k] ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
    </div>
  </div>

  <form method="post" id="sgForm" class="card">
    <?php csrf_field(); ?>
    <input type="hidden" name="groups" id="sgData">
    <div class="table-responsive">
      <table class="table table-sm table-hover mb-0 sg-table">
        <thead class="table-light">
          <tr><th style="width:3rem">#</th><th>Supplier</th><th>Group (ledger account)</th><th style="width:9rem">Status</th></tr>
        </thead>
        <tbody>
          <?php $i = 0; foreach ($rows as $r): $i++; ?>
          <tr data-key="<?= h($r['key']) ?>" data-name="<?= h(mb_strtolower($r['name'])) ?>" data-how="<?= h($r['how']) ?>">
            <td class="text-muted small"><?= $i ?></td>
            <td><?= h($r['name']) ?></td>
            <td>
              <select class="form-select form-select-sm sg-sel" data-plain aria-label="Group of <?= h($r['name']) ?>">
                <?php foreach ($groups as $g): ?>
                  <option value="<?= (int)$g['id'] ?>" <?= (int)$g['id'] === (int)$r['account_id'] ? 'selected' : '' ?>><?= h($g['code'] . ' ' . $g['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </td>
            <td><span class="badge sg-how <?= $r['how'] === 'saved' ? 'text-bg-success' : ($r['how'] === 'other' ? 'text-bg-warning' : 'text-bg-light border') ?>"><?= h(FIN_PGROUP_HOW[$r['how']]) ?></span></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="sg-bar d-flex flex-wrap align-items-center gap-2">
      <span class="small text-muted me-auto" id="sgShown"></span>
      <button class="btn btn-primary" id="sgSave"><i class="bi bi-check2"></i> Save all</button>
    </div>
  </form>
  <?php endif; ?>
<?php require __DIR__ . '/../includes/fin_layout_footer.php'; ?>
<script>
(function () {
  const form = document.getElementById('sgForm');
  if (!form) return;
  const rows = Array.from(form.querySelectorAll('tbody tr'));
  const search = document.getElementById('sgSearch');
  const group = document.getElementById('sgGroup');
  const how = document.getElementById('sgHow');
  const shown = document.getElementById('sgShown');

  function filter() {
    const q = search.value.trim().toLowerCase();
    let n = 0;
    rows.forEach(tr => {
      const ok = (!q || tr.dataset.name.includes(q))
        && (!group.value || tr.querySelector('.sg-sel').value === group.value)
        && (!how.value || tr.dataset.how === how.value);
      tr.style.display = ok ? '' : 'none';
      if (ok) n++;
    });
    shown.textContent = 'Showing ' + n + ' of ' + rows.length + '. Save all keeps every supplier, shown or not.';
  }
  [search, group, how].forEach(el => { el.addEventListener('input', filter); el.addEventListener('change', filter); });
  rows.forEach(tr => tr.querySelector('.sg-sel').addEventListener('change', () => tr.classList.add('table-info')));
  filter();

  form.addEventListener('submit', () => {
    const data = {};
    rows.forEach(tr => { data[tr.dataset.key] = tr.querySelector('.sg-sel').value; });
    document.getElementById('sgData').value = JSON.stringify(data);
    document.getElementById('sgSave').disabled = true;
  });
})();
</script>
</body>
</html>

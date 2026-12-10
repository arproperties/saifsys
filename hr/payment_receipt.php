<?php
/**
 * Printable receipt for payments against a loan / advance or a fine / deduction.
 *   One payment:    payment_receipt.php?type=loan&pay=PAYMENT    or  ?type=deduction&pay=PAYMENT
 *                   (PAYMENT = id of the payment, a row of hr_loan_settlements / hr_deduction_settlements)
 *   All payments:   payment_receipt.php?type=loan&id=LOAN        or  ?type=deduction&id=DEDUCTION
 *                   (combined receipt: every payment against it, one line each)
 * Says how each payment was made (from salary, cash, bank transfer, cheque), the balance
 * before and after, and whether the loan / deduction is paid or partially paid.
 * Owner, Admin and HR only.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/includes/hr_loans.php';
require_role(['Owner', 'Admin', 'HR'], $conn);

$isLoan = ($_GET['type'] ?? '') === 'loan';
$payId = (int)($_GET['pay'] ?? 0);
$itemId = (int)($_GET['id'] ?? 0);
$payTable = $isLoan ? 'hr_loan_settlements' : 'hr_deduction_settlements';
$payKey = $isLoan ? 'loan_id' : 'deduction_id';
$paysReady = $isLoan ? hr_loan_settlements_table_ready($conn) : hr_deduction_settlements_table_ready($conn);

$rec = null;      // the loan / deduction
$payments = [];   // its payments, oldest first, each with the balance before and after it
$one = null;      // the payment asked for (one-payment receipt)
try {
    if ($payId > 0 && $paysReady) {
        $st = $conn->prepare("SELECT $payKey FROM $payTable WHERE id = ?");
        $st->execute([$payId]);
        $itemId = (int)$st->fetchColumn();
    }
    if ($itemId > 0) {
        $st = $conn->prepare($isLoan
            ? "SELECT i.id, i.employee_id, i.tx_date, COALESCE(i.principal, i.amount) AS amount,
                      COALESCE(i.remaining_balance, i.principal, i.amount) AS remaining, i.status AS state,
                      i.description AS notes, i.product_type AS kind, e.full_name, e.employee_code, c.name AS company_name
                 FROM cash_advances i
                 JOIN employees e ON e.id = i.employee_id
                 LEFT JOIN companies c ON c.id = e.company_id
                WHERE i.id = ?"
            : "SELECT i.id, i.employee_id, i.tx_date, i.amount,
                      COALESCE(i.remaining_balance, i.amount) AS remaining, i.settle_status AS state,
                      i.notes, i.dtype AS kind, e.full_name, e.employee_code, c.name AS company_name
                 FROM employee_deductions i
                 JOIN employees e ON e.id = i.employee_id
                 LEFT JOIN companies c ON c.id = e.company_id
                WHERE i.id = ?");
        $st->execute([$itemId]);
        $rec = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if ($rec && $paysReady) {
        $st = $conn->prepare("
            SELECT s.*, pr.period_from, pr.period_to, u.fullname AS by_name, u.username AS by_username
              FROM $payTable s
              LEFT JOIN payroll_runs pr ON pr.id = s.payroll_run_id
              LEFT JOIN user u ON u.id = s.created_by
             WHERE s.$payKey = ?
             ORDER BY s.settle_date, s.id");
        $st->execute([$itemId]);
        $payments = $st->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    $rec = null;
}

$amount = $rec ? (float)$rec['amount'] : 0.0;
$state = (string)($rec['state'] ?? 'open');
$remaining = $rec ? ($state === 'settled' ? 0.0 : max(0.0, (float)$rec['remaining'])) : 0.0;
$paid = max(0.0, round($amount - $remaining, 2));
// Paid before payments were recorded one by one: counted before the first payment, so the balances add up.
$noRecord = max(0.0, round($paid - array_sum(array_column($payments, 'amount')), 2));
$balance = round($amount - $noRecord, 2);
foreach ($payments as $k => $p) {
    $payments[$k]['before'] = $balance;
    $balance = max(0.0, round($balance - (float)$p['amount'], 2));
    $payments[$k]['after'] = $balance;
    if ($payId > 0 && (int)$p['id'] === $payId) {
        $one = $payments[$k];
    }
}
if (!$rec || ($payId > 0 && !$one)) {
    http_response_code(404);
    exit($payId > 0 ? 'Payment not found.' : ($isLoan ? 'Loan / advance not found.' : 'Deduction not found.'));
}

[$statusLabel, $statusColor] = $one ? hr_pay_status($amount, (float)$one['after']) : hr_pay_status($amount, $remaining, $state);
$kind = $isLoan
    ? ($rec['kind'] === 'loan' ? 'Loan' : 'Salary advance')
    : ucfirst(str_replace('_', ' ', (string)$rec['kind']));
$receiptNo = ($isLoan ? 'LR-' : 'DR-') . str_pad((string)($one ? $payId : $itemId), 5, '0', STR_PAD_LEFT) . ($one ? '' : '-ALL');
$nf = static fn($n) => number_format((float)$n, 2);
$byName = static fn(array $p) => trim((string)($p['by_name'] ?? '')) ?: (string)($p['by_username'] ?? '');

$pageTitle = 'Payment receipt ' . $receiptNo;
$pageStyles = <<<'CSS'
.receipt{max-width:760px;margin:0 auto;background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:28px}
.receipt .line{display:flex;justify-content:space-between;gap:16px;padding:8px 0;border-top:1px dashed #e5e7eb}
.receipt .line:first-of-type{border-top:0}
.receipt .line span:last-child{text-align:right}
.receipt .amount{font-size:26px;font-weight:700}
.receipt table{margin-top:18px}
.receipt .sign{display:flex;gap:40px;margin-top:56px}
.receipt .sign div{flex:1;border-top:1px solid #111;padding-top:6px;font-size:.85rem;color:#374151}
@media print{
  .hr-sidebar,.hr-topbar,.hr-unsaved-bar,.no-print{display:none!important}
  .hr-shell{display:block}
  .hr-content{padding:0}
  body{background:#fff}
  .receipt{border:0}
}
CSS;
require_once __DIR__ . '/includes/hr_layout_header.php';

echo hr_ui_page_header(
    'Payment receipt',
    $rec['full_name'] . ' · ' . $receiptNo,
    [
        ['label' => 'HR', 'href' => $hrBase . '/dashboard'],
        ['label' => $rec['full_name'], 'href' => 'employee_view.php?id=' . (int)$rec['employee_id'] . ($isLoan ? '#tab-cashadv' : '#tab-deduct')],
        ['label' => 'Receipt'],
    ],
    '<button type="button" class="btn btn-sm btn-outline-secondary no-print" onclick="print()">Print</button>'
);
?>

<div class="receipt">
  <div class="d-flex justify-content-between align-items-start mb-3">
    <div>
      <h5 class="mb-1"><?= $isLoan ? 'Loan / advance' : 'Fine / deduction' ?> — <?= $one ? 'payment receipt' : 'combined payment receipt' ?></h5>
      <?php if (!empty($rec['company_name'])): ?><div class="text-muted small"><?= h($rec['company_name']) ?></div><?php endif; ?>
    </div>
    <div class="text-end small">
      <div><strong><?= h($receiptNo) ?></strong></div>
      <div class="text-muted"><?= $one ? 'Date ' . h($one['settle_date']) : 'Printed ' . date('Y-m-d') ?></div>
    </div>
  </div>

  <div class="line"><span>Employee</span><span><strong><?= h($rec['full_name']) ?></strong> (<?= h($rec['employee_code']) ?>)</span></div>
  <div class="line"><span><?= $isLoan ? 'Loan' : 'Deduction' ?></span><span><?= h($kind) ?> · dated <?= h($rec['tx_date']) ?> · AED <?= $nf($amount) ?><?php if (trim((string)($rec['notes'] ?? '')) !== ''): ?><br><span class="text-muted small"><?= h($rec['notes']) ?></span><?php endif; ?></span></div>

  <?php if ($one): $fromSalary = ($one['method'] ?? '') === 'payroll'; ?>
    <div class="line"><span>Balance before</span><span>AED <?= $nf($one['before']) ?></span></div>
    <div class="line align-items-center"><span>Amount <?= $fromSalary ? 'deducted' : 'received' ?></span><span class="amount">AED <?= $nf($one['amount']) ?></span></div>
    <div class="line"><span>Paid by</span><span><strong><?= h(hr_settle_how($one)) ?></strong></span></div>
    <?php if ($fromSalary && !empty($one['payroll_run_id'])): ?>
      <div class="line"><span>Payroll</span><span><?= !empty($one['period_from']) ? h($one['period_from']) . ' → ' . h($one['period_to']) : 'Run #' . (int)$one['payroll_run_id'] ?>
        <a class="no-print ms-1" href="payslip?run_id=<?= (int)$one['payroll_run_id'] ?>&amp;employee_id=<?= (int)$rec['employee_id'] ?>" target="_blank">Payslip</a></span></div>
    <?php elseif (trim((string)($one['notes'] ?? '')) !== ''): ?>
      <div class="line"><span>Notes</span><span><?= h($one['notes']) ?></span></div>
    <?php endif; ?>
    <div class="line"><span>Balance after</span><span><strong>AED <?= $nf($one['after']) ?></strong></span></div>
    <div class="line align-items-center"><span>Status after this payment</span><span><span class="badge text-bg-<?= h($statusColor) ?> fs-6"><?= h($statusLabel) ?></span></span></div>
    <div class="line"><span>Recorded by</span><span><?= h($byName($one) !== '' ? $byName($one) : '—') ?> · <?= h($one['created_at']) ?></span></div>
  <?php else: ?>
    <div class="line"><span>Paid so far</span><span>AED <?= $nf($paid) ?></span></div>
    <div class="line"><span>Still to pay</span><span><strong>AED <?= $nf($remaining) ?></strong></span></div>
    <div class="line align-items-center"><span>Status</span><span><span class="badge text-bg-<?= h($statusColor) ?> fs-6"><?= h($statusLabel) ?></span></span></div>

    <table class="table table-sm align-middle">
      <thead class="table-light">
        <tr><th>Date</th><th>Paid by</th><th>Details</th><th class="text-end">Amount (AED)</th><th class="text-end">Balance after</th></tr>
      </thead>
      <tbody>
      <?php if (!$payments && $noRecord <= 0.005): ?>
        <tr><td colspan="5" class="text-center text-muted py-3">No payment yet.</td></tr>
      <?php endif; ?>
      <?php if ($noRecord > 0.005): ?>
        <tr>
          <td>—</td>
          <td>Not recorded</td>
          <td class="small text-muted">Paid before payments were recorded one by one</td>
          <td class="text-end"><?= $nf($noRecord) ?></td>
          <td class="text-end"><?= $nf($amount - $noRecord) ?></td>
        </tr>
      <?php endif; ?>
      <?php foreach ($payments as $p): ?>
        <tr>
          <td class="text-nowrap"><?= h($p['settle_date']) ?></td>
          <td class="text-nowrap"><?= h(hr_settle_how($p)) ?></td>
          <td class="small">
            <?php if (($p['method'] ?? '') === 'payroll' && !empty($p['payroll_run_id'])): ?>
              <?php if (!empty($p['period_from'])): ?>Payroll <?= h($p['period_from']) ?> → <?= h($p['period_to']) ?><?php else: ?>Payroll<?php endif; ?>
              <a class="no-print ms-1" href="payslip?run_id=<?= (int)$p['payroll_run_id'] ?>&amp;employee_id=<?= (int)$rec['employee_id'] ?>" target="_blank">Payslip</a>
            <?php else: ?>
              <?= h((string)($p['notes'] ?? '')) ?>
              <?php if ($byName($p) !== ''): ?><span class="text-muted"><?= trim((string)($p['notes'] ?? '')) !== '' ? ' · ' : '' ?>recorded by <?= h($byName($p)) ?></span><?php endif; ?>
            <?php endif; ?>
          </td>
          <td class="text-end"><?= $nf($p['amount']) ?></td>
          <td class="text-end"><?= $nf($p['after']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr><th colspan="3" class="text-end">Total paid</th><th class="text-end"><?= $nf($paid) ?></th><th></th></tr>
      </tfoot>
    </table>
  <?php endif; ?>

  <div class="sign">
    <div>Employee signature</div>
    <div>HR signature</div>
  </div>
</div>

<?php require_once __DIR__ . '/includes/hr_layout_footer.php'; ?>

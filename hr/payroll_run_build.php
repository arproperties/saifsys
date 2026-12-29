<?php


require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/company_helper.php';
require_once __DIR__ . '/../includes/permissions.php';
require_once __DIR__ . '/includes/hr_payroll_company_access.php';
require_once __DIR__ . '/includes/hr_employee_lifecycle.php';
require_once __DIR__ . '/includes/hr_schedule_helper.php';
require_once __DIR__ . '/includes/hr_payroll_accounting.php';
require_once __DIR__ . '/includes/hr_loans.php';
require_once __DIR__ . '/includes/hr_wps_guards.php';
require_once __DIR__ . '/includes/hr_payroll_cashback.php';
require_once __DIR__ . '/includes/hr_employee_bills.php';
require_once __DIR__ . '/includes/hr_final_settlement.php';
require_once __DIR__ . '/includes/hr_bonus_month.php';
require_role(['Owner','Admin','HR'], $conn);

$run_id = (int)($_GET['id'] ?? $_POST['run_id'] ?? $_POST['id'] ?? 0);
if (!$run_id) { http_response_code(400); exit('Missing run id'); }

// Load payroll run
$run = $conn->prepare("SELECT * FROM payroll_runs WHERE id=?");
$run->execute([$run_id]);
$run = $run->fetch(PDO::FETCH_ASSOC);
if (!$run) { http_response_code(404); exit('Run not found'); }

hr_payroll_require_run_access($conn, $run);

$from       = $run['period_from'];
$to         = $run['period_to'];
$run_status = $run['status'];
$canEditRun = in_array($run_status, ['open', 'draft'], true);
$companyId  = (int)($run['company_id'] ?? 1);
$payrollType = (($run['payroll_type'] ?? 'wps') === 'cash') ? 'cash' : 'wps';
$canOverrideValidation = hr_payroll_can_override_validation($conn);
$runHasValidationOverride = hr_payroll_validation_override_schema_ready($conn)
    && !empty($run['validation_override']);
// Cashback: display only, never part of net pay or WPS (hr_payroll_cashback.php).
$cashbackReady = hr_payroll_cashback_ready($conn);
$cashbackOn = hr_payroll_cashback_on($conn, $run);

$companyName = '';
try {
    $cn = $conn->prepare("SELECT name FROM companies WHERE id = ? LIMIT 1");
    $cn->execute([$companyId]);
    $companyName = (string)($cn->fetchColumn() ?: '');
} catch (Throwable $e) {
    $companyName = '';
}

function n($v){ return ($v===''||$v===null)?0.0:(float)$v; }
/** Absent days for messages and notes: 9, 2.5 (no trailing zeros). */
function hr_payroll_abs_fmt(float $v): string { return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') ?: '0'; }

/* ---------------- Employees (company scope) ---------------- */
$emps = $conn->prepare("
  SELECT id, employee_code, full_name, COALESCE(payment_type, 'wps') AS payment_type,
         COALESCE(basic_salary,0) AS base_pay,
         COALESCE(allowance,0)    AS allowance
  FROM employees
  WHERE company_id = ?
    AND COALESCE(payment_type, 'wps') = ?
    AND " . hr_employee_is_employed_for_period_sql('employees') . "
  ORDER BY full_name
");
$emps->execute(array_merge([$companyId, $payrollType, $to], hr_employee_current_statuses(), [$from]));
$emps = $emps->fetchAll(PDO::FETCH_ASSOC);

// Final settlement completed: that person is paid through the settlement, so a run that can
// still be edited does not pay them (a finalized run keeps what it paid). They stay in the
// table as a marked row with no amounts. Someone who joined again after the settlement is back in.
$settledOut = [];
if ($canEditRun && $emps && hr_fs_table_ready($conn) && hr_fs_paid_ready($conn)) {
  $stSettled = $conn->query("
    SELECT s.employee_id, MAX(s.completed_at) AS completed_at
    FROM hr_final_settlements s
    INNER JOIN employees e ON e.id = s.employee_id
    WHERE s.completed_at IS NOT NULL
      AND (e.date_joined IS NULL OR e.date_joined = '0000-00-00' OR e.date_joined <= DATE(s.completed_at))
    GROUP BY s.employee_id
  ");
  $settledAt = $stSettled->fetchAll(PDO::FETCH_KEY_PAIR);
  foreach ($emps as $i => $employeeRow) {
    if (isset($settledAt[$employeeRow['id']])) {
      $settledOut[] = ['code' => $employeeRow['employee_code'], 'name' => $employeeRow['full_name'], 'on' => date('j M Y', strtotime($settledAt[$employeeRow['id']]))];
      unset($emps[$i]);
    }
  }
  $emps = array_values($emps);
}

/* ---------------- Schedule expectations + attendance absences ---------------- */
$scheduleByEmp = [];
foreach ($emps as $employeeRow) {
  $scheduleByEmp[(int)$employeeRow['id']] = hr_schedule_summary($conn, (int)$employeeRow['id'], $from, $to);
}

// Unpaid absence days from attendance: full absent = 1.0, half = 0.5 (on_leave ignored).
$absByEmp = [];
$absDatesByEmp = [];   // the days behind each figure, for the hover on "Attendance: n"
$stAbs = $conn->prepare("
  SELECT a.employee_id, a.work_date, a.status
  FROM attendance a
  INNER JOIN employees e ON e.id = a.employee_id AND e.company_id = ?
  WHERE a.work_date BETWEEN ? AND ?
    AND a.status IN ('absent', 'half')
  ORDER BY a.employee_id, a.work_date
");
$stAbs->execute([$companyId, $from,$to]);
foreach($stAbs->fetchAll(PDO::FETCH_ASSOC) as $r){
  $eid = (int)$r['employee_id'];
  $workDate = (string)$r['work_date'];
  $schedule = $scheduleByEmp[$eid] ?? ['has_schedule' => false, 'days' => []];
  if (!empty($schedule['has_schedule']) && empty($schedule['days'][$workDate]['is_workday'])) {
    continue;
  }
  $add = (($r['status'] ?? '') === 'half') ? 0.5 : 1.0;
  $absByEmp[$eid] = round(($absByEmp[$eid] ?? 0) + $add, 2);
  $absDatesByEmp[$eid][] = date('D d M', strtotime($workDate)) . (($r['status'] ?? '') === 'half' ? ' (half day)' : '');
}

/* ---------------- Overtime (approved) ---------------- */
$otByEmp = [];
$stOT = $conn->prepare("
  SELECT o.employee_id,
         COALESCE(SUM(o.pay_hours),0)  AS tot_hours,
         COALESCE(SUM(o.pay_amount),0) AS tot_amount
  FROM overtime_entries o
  INNER JOIN employees e ON e.id = o.employee_id AND e.company_id = ?
  WHERE o.ot_date BETWEEN ? AND ? AND o.status='approved'
  GROUP BY o.employee_id
");
$stOT->execute([$companyId, $from,$to]);
foreach($stOT->fetchAll(PDO::FETCH_ASSOC) as $r){
  $otByEmp[(int)$r['employee_id']] = [
    'hours'=>(float)$r['tot_hours'],
    'amount'=>(float)$r['tot_amount'],
  ];
}

/* ---------------- Current available balances ----------------
   Payroll may be built after the salary period closes, so HR needs the current
   outstanding balances visible while deciding deductions for this run.
----------------------------------------------------------------------------- */

// Loan / salary advance outstanding (prefer remaining_balance when migration applied)
$advGiven = [];
$advApplied = [];
if (hr_loans_schema_ready($conn)) {
  $stAdv = $conn->prepare("
    SELECT ca.employee_id, COALESCE(SUM(COALESCE(ca.remaining_balance, ca.amount)),0) amt
    FROM cash_advances ca
    INNER JOIN employees e ON e.id = ca.employee_id AND e.company_id = ?
    WHERE ca.status = 'open'
      AND (ca.request_status IS NULL OR ca.request_status = 'approved')
    GROUP BY ca.employee_id
  ");
  $stAdv->execute([$companyId]);
  foreach ($stAdv->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $advGiven[(int)$r['employee_id']] = (float)$r['amt'];
    $advApplied[(int)$r['employee_id']] = 0.0;
  }
} else {
  $stAdv = $conn->prepare("
    SELECT ca.employee_id, COALESCE(SUM(ca.amount),0) amt
    FROM cash_advances ca
    INNER JOIN employees e ON e.id = ca.employee_id AND e.company_id = ?
    WHERE ca.status <> 'void'
      AND (ca.request_status IS NULL OR ca.request_status = 'approved')
    GROUP BY ca.employee_id
  ");
  $stAdv->execute([$companyId]);
  foreach ($stAdv->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $advGiven[(int)$r['employee_id']] = (float)$r['amt'];
  }
  $stAdvApp = $conn->prepare("
    SELECT pi.employee_id, COALESCE(SUM(pi.adv_applied),0) repaid
    FROM payroll_items pi
    JOIN payroll_runs pr ON pr.id=pi.payroll_run_id
    WHERE pr.company_id = ?
      AND pr.id <> ?
      AND pr.status IN ('open','posted','finalized','paid')
    GROUP BY pi.employee_id
  ");
  $stAdvApp->execute([$companyId, $run_id]);
  foreach ($stAdvApp->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $advApplied[(int)$r['employee_id']] = (float)$r['repaid'];
  }
}

// Unpaid bonuses from the employee profile (Bonus tab) for this run's month:
// the month picked on the bonus, matched to the month the run's period ends in.
// A bonus is paid in that one run only, it does not carry into later months.
// Bonuses saved before the month existed (pay_month empty) keep the old rule:
// dated up to the end of this period. They are paid on top of the
// typed Bonus+ and kept apart in payroll_items.profile_bonus, so a bonus added,
// changed or deleted after a draft was saved is picked up without touching what
// was typed. Posting stamps employee_bonuses.paid_run_id so each bonus is paid
// once. Off until migrations/hr_employee_bonuses.sql has run.
$bonusByEmp = [];
$bonusIdsByEmp = [];
$hasProfileBonusCol = false;
try {
  $chkBonusCol = $conn->query("SHOW COLUMNS FROM payroll_items LIKE 'profile_bonus'");
  $chkBonusPaid = $conn->query("SHOW COLUMNS FROM employee_bonuses LIKE 'paid_run_id'");
  $hasProfileBonusCol = (bool)($chkBonusCol && $chkBonusCol->fetch(PDO::FETCH_ASSOC))
      && (bool)($chkBonusPaid && $chkBonusPaid->fetch(PDO::FETCH_ASSOC));
} catch (Throwable $e) {
  $hasProfileBonusCol = false;
}
if ($hasProfileBonusCol) try {
  $stBonus = $conn->prepare("
    SELECT eb.id, eb.employee_id, eb.amount
    FROM employee_bonuses eb
    INNER JOIN employees e ON e.id = eb.employee_id AND e.company_id = ?
    WHERE eb.paid_run_id IS NULL AND " . hr_bonus_due_sql($conn) . "
  ");
  $stBonus->execute(array_merge([$companyId], hr_bonus_due_params($conn, $to)));
  foreach ($stBonus->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $bonusEid = (int)$r['employee_id'];
    $bonusByEmp[$bonusEid] = round(($bonusByEmp[$bonusEid] ?? 0) + (float)$r['amount'], 2);
    $bonusIdsByEmp[$bonusEid][] = (int)$r['id'];
  }
} catch (Throwable $e) {
  $bonusByEmp = [];
  $bonusIdsByEmp = [];
}

// Other deductions (fines etc.) — prefer remaining_balance when available
$dedGiven = [];
$dedApplied = [];
$hasDedRemaining = false;
try {
  $chkDed = $conn->query("SHOW COLUMNS FROM employee_deductions LIKE 'remaining_balance'");
  $hasDedRemaining = $chkDed && $chkDed->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
  $hasDedRemaining = false;
}
if ($hasDedRemaining) {
  $stDed = $conn->prepare("
    SELECT ed.employee_id, COALESCE(SUM(COALESCE(ed.remaining_balance, ed.amount)),0) amt
    FROM employee_deductions ed
    INNER JOIN employees e ON e.id = ed.employee_id AND e.company_id = ?
    WHERE COALESCE(ed.settle_status, 'open') = 'open'
    GROUP BY ed.employee_id
  ");
  $stDed->execute([$companyId]);
  foreach ($stDed->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $dedGiven[(int)$r['employee_id']] = (float)$r['amt'];
    $dedApplied[(int)$r['employee_id']] = 0.0;
  }
} else {
  $stDed = $conn->prepare("
    SELECT ed.employee_id, COALESCE(SUM(ed.amount),0) amt
    FROM employee_deductions ed
    INNER JOIN employees e ON e.id = ed.employee_id AND e.company_id = ?
    GROUP BY ed.employee_id
  ");
  $stDed->execute([$companyId]);
  foreach ($stDed->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $dedGiven[(int)$r['employee_id']] = (float)$r['amt'];
  }
  $stDedApp = $conn->prepare("
    SELECT pi.employee_id, COALESCE(SUM(pi.other_applied),0) used_amt
    FROM payroll_items pi
    JOIN payroll_runs pr ON pr.id=pi.payroll_run_id
    WHERE pr.company_id = ?
      AND pr.id <> ?
      AND pr.status IN ('open','posted','finalized','paid')
    GROUP BY pi.employee_id
  ");
  $stDedApp->execute([$companyId, $run_id]);
  foreach ($stDedApp->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $dedApplied[(int)$r['employee_id']] = (float)$r['used_amt'];
  }
}

// Open bill excess (Employee > Bills) dated up to the period end. It is part of
// Other deductions; new rows start with it in Apply, and posting settles it first.
$billOpenByEmp = [];
if ($hasDedRemaining) try {
  $stBill = $conn->prepare("
    SELECT ed.employee_id, COALESCE(SUM(COALESCE(ed.remaining_balance, ed.amount)),0) amt
    FROM employee_deductions ed
    INNER JOIN employees e ON e.id = ed.employee_id AND e.company_id = ?
    WHERE ed.dtype = 'bill_excess' AND COALESCE(ed.settle_status, 'open') = 'open' AND ed.tx_date <= ?
    GROUP BY ed.employee_id
  ");
  $stBill->execute([$companyId, $to]);
  foreach ($stBill->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $billOpenByEmp[(int)$r['employee_id']] = round((float)$r['amt'], 2);
  }
} catch (Throwable $e) {
  $billOpenByEmp = []; // no 'bill_excess' type until migrations/hr_employee_bills.sql has run
}

// Open loans per employee, for the "Cash" repayment shortcut (employee pays HR outside WPS).
$openLoansByEmp = [];
if (hr_loans_schema_ready($conn) && hr_loan_settlements_table_ready($conn)) {
  $stOpenLoans = $conn->prepare("
    SELECT ca.id, ca.employee_id, ca.tx_date, ca.description, COALESCE(ca.remaining_balance, ca.amount) AS remaining
    FROM cash_advances ca
    INNER JOIN employees e ON e.id = ca.employee_id AND e.company_id = ?
    WHERE ca.status = 'open'
      AND (ca.request_status IS NULL OR ca.request_status = 'approved')
      AND COALESCE(ca.remaining_balance, ca.amount) > 0.005
    ORDER BY ca.tx_date ASC, ca.id ASC
  ");
  $stOpenLoans->execute([$companyId]);
  foreach ($stOpenLoans->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $openLoansByEmp[(int)$r['employee_id']][] = [
      'id' => (int)$r['id'],
      'date' => (string)$r['tx_date'],
      'desc' => (string)($r['description'] ?? ''),
      'remaining' => round((float)$r['remaining'], 2),
    ];
  }
}

/* ---------------- POST (save / post) ---------------- */
$msg = $err = '';
$cashReceiptId = 0;
$advPrefill = null;
if (isset($_GET['cash'])) {
  // Back from loan_settle_cash.php
  $msg = (string)($_SESSION['ok'] ?? '');
  $err = (string)($_SESSION['err'] ?? '');
  $cashReceiptId = (int)($_SESSION['loan_cash_receipt_id'] ?? 0);
  // WPS part of the agreed repayment, prefilled into Loan/Adv apply (unsaved) once the cash part is recorded.
  if ($err === '' && preg_match('/^(\d+):(\d+(?:\.\d{1,2})?)$/', (string)($_GET['adv_set'] ?? ''), $mAdv)) {
    $advPrefill = ['eid' => (int)$mAdv[1], 'amount' => (float)$mAdv[2]];
  }
  unset($_SESSION['ok'], $_SESSION['err'], $_SESSION['loan_cash_receipt_id'],
        $_SESSION['cash_advance_msg'], $_SESSION['cash_advance_err'], $_SESSION['deduction_msg']);
}
if (isset($_GET['saved']) && (string)$_GET['saved'] === '1') {
  $msg = 'Draft values saved. Post Run to finalize.';
  if (isset($_GET['override']) && (string)$_GET['override'] === '1') {
    $msg = 'Draft saved with Validation Override. Post Run to finalize.';
  }
}

if ($_SERVER['REQUEST_METHOD']==='POST' && $canEditRun){
  csrf_verify();
  $base       = $_POST['base']       ?? [];
  $allow      = $_POST['allow']      ?? [];
  $ot_amt     = $_POST['ot_amt']     ?? [];
  $bonus_plus = $_POST['bonus_plus'] ?? [];
  $abs_days   = $_POST['abs_days']   ?? [];
  $abs_reason = $_POST['abs_reason'] ?? [];
  $adv_apply  = $_POST['adv_apply']  ?? [];
  $ded_apply  = $_POST['ded_apply']  ?? [];
  $cashback_in = $_POST['cashback'] ?? [];
  $showCashback = $cashbackReady && !empty($_POST['show_cashback']);

  $is_post = isset($_POST['post_run']) && $_POST['post_run']==='1';

  $conn->beginTransaction();
  try{
    if (!$emps) {
      throw new RuntimeException($settledOut
        ? 'Nothing to save: everyone in this run has a completed final settlement, so there is nobody to pay.'
        : 'No employees found for this company and payroll type.');
    }

    // Save draft and post use the same persisted payroll_items rows.
    $conn->prepare("DELETE FROM payroll_items WHERE payroll_run_id=?")->execute([$run_id]);

    $guardRows = [];
    $postedItemIds = []; // employee_id => payroll_item_id for settlement linking

    foreach($emps as $e){
      $eid   = (int)$e['id'];
      $b     = n($base[$eid]       ?? $e['base_pay']);
      $a     = n($allow[$eid]      ?? $e['allowance']);
      $otA   = n($ot_amt[$eid]     ?? ($otByEmp[$eid]['amount'] ?? 0));
      $bonp  = n($bonus_plus[$eid] ?? 0);
      $bonProfile = (float)($bonusByEmp[$eid] ?? 0);
      $abs   = round((float)($abs_days[$eid] ?? ($absByEmp[$eid] ?? 0)), 2);
      if ($abs < 0) {
        $abs = 0.0;
      }
      // Absent days typed differently from attendance need a reason for this employee
      // (Aug–Sep 2026: 30 days were typed while attendance showed 9).
      $attAbs = round((float)($absByEmp[$eid] ?? 0), 2);
      $absReasonTxt = '';
      if (abs($abs - $attAbs) > 0.001) {
        $absReasonTxt = trim(preg_replace('/\s+/', ' ', (string)($abs_reason[$eid] ?? '')));
        if (mb_strlen($absReasonTxt) < 5) {
          throw new RuntimeException($e['full_name'] . ': absent days typed (' . hr_payroll_abs_fmt($abs) . ') are different from attendance ('
            . hr_payroll_abs_fmt($attAbs) . '). Write the reason under the Absent box (at least 5 letters), or set it back to ' . hr_payroll_abs_fmt($attAbs) . '.');
        }
        $absReasonTxt = mb_substr($absReasonTxt, 0, 120);
      }
      $advA  = n($adv_apply[$eid]   ?? 0);
      $dedA  = n($ded_apply[$eid]   ?? 0);
      $advAvailable = max(0.0, ($advGiven[$eid] ?? 0.0) - ($advApplied[$eid] ?? 0.0));
      $dedAvailable = max(0.0, ($dedGiven[$eid] ?? 0.0) - ($dedApplied[$eid] ?? 0.0));

      if ($advA > $advAvailable + 0.005) {
        throw new RuntimeException($e['full_name'] . ' loan/advance deduction exceeds available balance.');
      }
      if ($dedA > $dedAvailable + 0.005) {
        throw new RuntimeException($e['full_name'] . ' other deduction exceeds available balance.');
      }

      $daily  = hr_schedule_salary_daily_rate($b + $a, $scheduleByEmp[$eid] ?? []);
      $absDed = $abs * $daily;

      $bonus = $otA + $bonp + $bonProfile;
      $ded   = $advA + $dedA + $absDed;
      $net   = ($b + $a + $bonus) - $ded;
      // Cashback is kept apart from net: WPS still pays the whole net.
      $cashback = round(max(0.0, n($cashback_in[$eid] ?? 0)), 2);
      // Checked with the toggle off too: a hidden amount must still fit if it is switched on later.
      // Zero cashback never blocks; a negative net is the WPS guard's job (Override can lift it).
      if ($cashback > 0.005 && $cashback > $net + 0.005) {
        throw new RuntimeException($e['full_name'] . ' cashback (' . number_format($cashback, 2) . ') is more than net pay (' . number_format($net, 2) . ').'
          . ($showCashback ? '' : ' Turn on Show cashback to change it.'));
      }

      $guardRows[] = [
        'name' => $e['full_name'],
        'base' => $b,
        'allowance' => $a,
        'bonus' => $bonus,
        'adv' => $advA,
        'ded' => $dedA,
        'abs' => $absDed,
        'net' => $net,
      ];

      $ins = $conn->prepare("
        INSERT INTO payroll_items
          (payroll_run_id, employee_id, base_pay, allowance, bonus, overtime, ot_hours, unpaid_leave_days, deductions, net_pay, notes, adv_applied, other_applied" . ($hasProfileBonusCol ? ", profile_bonus" : "") . ($cashbackReady ? ", cashback" : "") . ")
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?" . ($hasProfileBonusCol ? ",?" : "") . ($cashbackReady ? ",?" : "") . ")
      ");
      $notes = [];
      if ($otA)   $notes[] = "OT ".number_format($otA,2);
      if ($bonp)  $notes[] = "Bonus+".number_format($bonp,2);
      if ($bonProfile) $notes[] = "Bonus ".number_format($bonProfile,2);
      if ($advA)  $notes[] = "Loan-".number_format($advA,2);
      $billPart = min($dedA, $billOpenByEmp[$eid] ?? 0.0);
      if ($dedA)  $notes[] = "Ded-".number_format($dedA,2) . ($billPart > 0.005 ? " (bill excess ".number_format($billPart,2).")" : "");
      if ($abs > 0.005) $notes[] = "Abs(".rtrim(rtrim(number_format($abs, 2, '.', ''), '0'), '.')." d)-".number_format($absDed,2);
      if ($absReasonTxt !== '') $notes[] = "Abs typed " . hr_payroll_abs_fmt($abs) . " vs attendance " . hr_payroll_abs_fmt($attAbs) . ": " . $absReasonTxt;

      $insParams = [
        $run_id,
        $eid,
        $b,
        $a,
        $bonus,
        $otA,
        (float)($otByEmp[$eid]['hours'] ?? 0),
        $abs,
        $ded,
        $net,
        implode(' | ',$notes),
        $advA,
        $dedA
      ];
      if ($hasProfileBonusCol) {
        $insParams[] = $bonProfile;
      }
      if ($cashbackReady) {
        $insParams[] = $cashback;
      }
      $ins->execute($insParams);
      $postedItemIds[$eid] = (int)$conn->lastInsertId();
      // Bills whose excess this run now includes are approved: they can no longer be edited or deleted under it.
      if ($billPart > 0.005 && hr_bills_ready($conn)) {
        hr_bills_approve_for_payroll($conn, $eid, $billPart, $to, $run_id, current_user_id());
      }
    }

    if ($cashbackReady) {
      $conn->prepare("UPDATE payroll_runs SET show_cashback = ? WHERE id = ?")->execute([$showCashback ? 1 : 0, $run_id]);
    }
    // WPS / take-home guards — override only when authorized + reason provided.
    $failures = hr_wps_collect_payroll_validation_failures($guardRows, $payrollType);
    $wantOverride = isset($_POST['validation_override']) && (string)$_POST['validation_override'] === '1';
    $overrideReason = trim((string)($_POST['validation_override_reason'] ?? ''));
    $usedOverride = false;

    if ($failures) {
      if (!$wantOverride) {
        $messages = array_map(static fn(array $f): string => (string)$f['message'], $failures);
        $hint = hr_payroll_can_override_validation($conn)
            ? ' Check Override Validation, enter a reason, then try again.'
            : ' Ask an authorized Owner/Admin (or a role with Payroll Override permission) to override, or fix the deductions.';
        throw new RuntimeException(
            ($is_post ? 'Post blocked' : 'Save draft blocked')
            . ' by payroll validation. '
            . implode(' ', $messages)
            . $hint
        );
      }
      if (!hr_payroll_can_override_validation($conn)) {
        throw new RuntimeException('You are not authorized to override payroll validation.');
      }
      if (strlen($overrideReason) < 5) {
        throw new RuntimeException('Override reason is required (minimum 5 characters).');
      }
      if (strlen($overrideReason) > 2000) {
        throw new RuntimeException('Override reason is too long (maximum 2000 characters).');
      }
      hr_payroll_store_validation_override($conn, $run_id, $overrideReason, $failures, (int)current_user_id());
      $usedOverride = true;
      $run['validation_override'] = 1;
    } else {
      hr_payroll_clear_validation_override($conn, $run_id);
      $run['validation_override'] = 0;
    }

    if ($is_post){
      // Apply loan + deduction settlements against open balances (FIFO).
      foreach ($emps as $e) {
        $eid = (int)$e['id'];
        $advA = n($adv_apply[$eid] ?? 0);
        $dedA = n($ded_apply[$eid] ?? 0);
        $itemId = $postedItemIds[$eid] ?? null;
        $uid = current_user_id();

        if ($advA > 0.005 && hr_loans_schema_ready($conn)) {
          $left = $advA;
          $loanStmt = $conn->prepare("
            SELECT id FROM cash_advances
            WHERE employee_id = ? AND status = 'open'
              AND (request_status IS NULL OR request_status = 'approved')
              AND COALESCE(remaining_balance, amount) > 0
            ORDER BY tx_date ASC, id ASC
            FOR UPDATE
          ");
          $loanStmt->execute([$eid]);
          foreach ($loanStmt->fetchAll(PDO::FETCH_COLUMN) as $loanId) {
            if ($left <= 0.005) break;
            $rem = hr_loan_remaining($conn, (int)$loanId);
            $take = min($left, $rem);
            if ($take <= 0.005) continue;
            hr_loan_record_settlement($conn, (int)$loanId, $take, 'payroll', $to, $uid, $run_id, $itemId, 'Payroll run #' . $run_id);
            $left -= $take;
          }
        }

        if ($dedA > 0.005 && $hasDedRemaining) {
          $left = $dedA;
          $dedStmt = $conn->prepare("
            SELECT id FROM employee_deductions
            WHERE employee_id = ?
              AND COALESCE(settle_status, 'open') = 'open'
              AND COALESCE(remaining_balance, amount) > 0
            ORDER BY (dtype = 'bill_excess') DESC, tx_date ASC, id ASC
            FOR UPDATE
          ");
          $dedStmt->execute([$eid]);
          foreach ($dedStmt->fetchAll(PDO::FETCH_COLUMN) as $dedId) {
            if ($left <= 0.005) break;
            $stRem = $conn->prepare("SELECT COALESCE(remaining_balance, amount) FROM employee_deductions WHERE id = ?");
            $stRem->execute([(int)$dedId]);
            $rem = (float)$stRem->fetchColumn();
            $take = min($left, $rem);
            if ($take <= 0.005) continue;
            hr_deduction_record_settlement($conn, (int)$dedId, $take, 'payroll', $to, $uid, $run_id, $itemId, 'Payroll run #' . $run_id);
            $left -= $take;
          }
        }
      }

      // Mark the profile bonuses this run paid, so no later run pays them again.
      $paidBonusIds = [];
      foreach ($emps as $e) {
        foreach ($bonusIdsByEmp[(int)$e['id']] ?? [] as $paidBonusId) {
          $paidBonusIds[] = $paidBonusId;
        }
      }
      if ($paidBonusIds) {
        $conn->prepare("UPDATE employee_bonuses SET paid_run_id = ? WHERE paid_run_id IS NULL AND id IN ("
            . implode(',', array_fill(0, count($paidBonusIds), '?')) . ")")
          ->execute(array_merge([$run_id], $paidBonusIds));
      }

      $conn->prepare("UPDATE payroll_runs SET status='finalized' WHERE id=?")->execute([$run_id]);
      $run['status'] = 'finalized';
      $journalId = hr_payroll_post_accounting($conn, $run, current_user_id());
      $conn->commit();
      try {
        require_once __DIR__ . '/../includes/AuditService.php';
        if ($usedOverride) {
          AuditService::logEvent([
            'action' => 'payroll_validation_override',
            'module' => 'hr',
            'company_id' => (int)$companyId,
            'object_type' => 'payroll_runs',
            'object_id' => (string)$run_id,
            'object_ref' => 'Payroll #' . $run_id,
            'summary' => 'Validation Override on post for payroll #' . $run_id
              . ' (' . $from . ' → ' . $to . ')',
            'new_data' => [
              'period_from' => $from,
              'period_to' => $to,
              'payroll_type' => $payrollType,
              'override_reason' => $overrideReason,
              'failed_validations' => $failures,
              'context' => 'post',
            ],
            'source' => 'user',
            'success' => true,
          ]);
        }
        AuditService::logEvent([
          'action' => 'payroll_posted',
          'module' => 'hr',
          'company_id' => isset($run['company_id']) ? (int)$run['company_id'] : current_company_id($conn),
          'object_type' => 'payroll_runs',
          'object_id' => (string)$run_id,
          'object_ref' => 'Payroll #' . $run_id,
          'summary' => 'Posted payroll run #' . $run_id . ' (journal #' . (int)$journalId . ')'
            . ($usedOverride ? ' [Validation Override]' : ''),
          'new_data' => [
            'journal_id' => (int)$journalId,
            'validation_override' => $usedOverride,
          ],
          'source' => 'user',
          'success' => true,
        ]);
      } catch (Throwable $ignored) {}
      $postMsg = "Run #$run_id posted with accounting journal #$journalId.";
      if ($usedOverride) {
        $postMsg .= ' Marked as Validation Override.';
      }
      header('Location: payroll_runs.php?msg='.urlencode($postMsg));
      exit;
    }

    // Mark run as draft and redirect so refresh keeps ?id= (PRG).
    $conn->prepare("UPDATE payroll_runs SET status='draft' WHERE id=? AND status IN ('open','draft')")->execute([$run_id]);
    $conn->commit();
    try {
      require_once __DIR__ . '/../includes/AuditService.php';
      if ($usedOverride) {
        AuditService::logEvent([
          'action' => 'payroll_validation_override',
          'module' => 'hr',
          'company_id' => (int)$companyId,
          'object_type' => 'payroll_runs',
          'object_id' => (string)$run_id,
          'object_ref' => 'Payroll #' . $run_id,
          'summary' => 'Validation Override on draft save for payroll #' . $run_id
            . ' (' . $from . ' → ' . $to . ')',
          'new_data' => [
            'period_from' => $from,
            'period_to' => $to,
            'payroll_type' => $payrollType,
            'override_reason' => $overrideReason,
            'failed_validations' => $failures,
            'context' => 'draft',
          ],
          'source' => 'user',
          'success' => true,
        ]);
      }
      AuditService::logEvent([
        'action' => 'payroll_draft_saved',
        'module' => 'hr',
        'company_id' => isset($run['company_id']) ? (int)$run['company_id'] : current_company_id($conn),
        'object_type' => 'payroll_runs',
        'object_id' => (string)$run_id,
        'object_ref' => 'Payroll #' . $run_id,
        'summary' => 'Saved payroll draft for run #' . $run_id
          . ($usedOverride ? ' [Validation Override]' : ''),
        'new_data' => ['validation_override' => $usedOverride],
        'source' => 'user',
        'success' => true,
      ]);
    } catch (Throwable $ignored) {}
    header('Location: payroll_run_build.php?id=' . (int)$run_id . '&saved=1' . ($usedOverride ? '&override=1' : ''));
    exit;
  }catch(Throwable $ex){
    if ($conn->inTransaction()) {
      $conn->rollBack();
    }
    if ($is_post) {
      try {
        hr_payroll_mark_accounting_result($conn, $run_id, null, $ex->getMessage());
      } catch (Throwable $ignore) {
        // Keep the original posting error visible to the user.
      }
    }
    $err = ($is_post ? 'Post' : 'Save draft') . ' failed: '.$ex->getMessage();
  }
}

/* ---------------- Existing draft/finalized payroll items ---------------- */
$savedItems = [];
$savedStmt = $conn->prepare("SELECT * FROM payroll_items WHERE payroll_run_id=?");
$savedStmt->execute([$run_id]);
foreach ($savedStmt->fetchAll(PDO::FETCH_ASSOC) as $savedRow) {
  $savedItems[(int)$savedRow['employee_id']] = $savedRow;
}

/* ---------------- Build view rows ---------------- */
$rows = [];
foreach ($emps as $e){
  $eid = (int)$e['id'];
  $saved = $savedItems[$eid] ?? null;
  $b   = $saved ? (float)$saved['base_pay'] : (float)$e['base_pay'];
  $a   = $saved ? (float)$saved['allowance'] : (float)$e['allowance'];

  $autoOT  = $otByEmp[$eid] ?? ['hours'=>0,'amount'=>0];
  $otAmount = $saved && $saved['overtime'] !== null ? (float)$saved['overtime'] : (float)$autoOT['amount'];
  $bonusTotal = $saved ? (float)$saved['bonus'] : $otAmount;
  // The profile part is live while the run is editable; a posted run keeps
  // what it was saved with. Bonus+ is whatever was typed on top.
  $bonusProfileSaved = $saved ? (float)($saved['profile_bonus'] ?? 0) : 0.0;
  $bonusProfile = ($canEditRun || !$saved) ? (float)($bonusByEmp[$eid] ?? 0) : $bonusProfileSaved;
  $bonusPlus = max(0.0, $bonusTotal - $otAmount - $bonusProfileSaved);
  $bonusChanged = $saved && $canEditRun && abs($bonusProfile - $bonusProfileSaved) > 0.005;
  $autoAbs = $saved && $saved['unpaid_leave_days'] !== null
    ? round((float)$saved['unpaid_leave_days'], 2)
    : round((float)($absByEmp[$eid] ?? 0), 2);
  $advApply = $saved ? (float)($saved['adv_applied'] ?? 0) : 0.0;
  $dedApply = $saved ? (float)($saved['other_applied'] ?? 0) : 0.0;

  // available balances as of end of period
  $adv_open = max(0.0, ($advGiven[$eid] ?? 0.0) - ($advApplied[$eid] ?? 0.0));
  $ded_open = max(0.0, ($dedGiven[$eid] ?? 0.0) - ($dedApplied[$eid] ?? 0.0));

  $scheduleSummary = $scheduleByEmp[$eid] ?? ['has_schedule'=>false,'expected_days'=>0,'expected_hours'=>0.0];
  $daily  = hr_schedule_salary_daily_rate($b + $a, $scheduleSummary);
  $absDed = $autoAbs * $daily;
  $bonus  = $otAmount + $bonusPlus + $bonusProfile;

  // Bill excess starts in Other deductions Apply, up to what the 15% WPS cap leaves
  // (a cent under it: the page blocks take-home at exactly 85%). The rest waits for next month.
  // A saved draft that has not included bill excess yet (saved before the bill
  // existed — its notes carry no "(bill excess …)") gets it added on top of
  // whatever HR typed. Once saved with it, HR's value is kept.
  $billOpen = min($billOpenByEmp[$eid] ?? 0.0, $ded_open);
  $billAlreadyIn = $saved && preg_match('/\(bill excess [0-9,.]+\)/', (string)($saved['notes'] ?? ''));
  if ($canEditRun && !$billAlreadyIn && $billOpen > 0.005) {
    $room = round(($b + $a + $bonus) * hr_wps_max_deduction_ratio(), 2) - $absDed - $advApply - $dedApply - 0.01;
    $billFits = min($billOpen, max(0.0, $ded_open - $dedApply));
    // All of it when it fits; otherwise whole dirhams, so no stray fils carry over.
    $dedApply += $billFits <= $room ? $billFits : max(0.0, floor($room));
  }
  $ded    = $advApply + $dedApply + $absDed;
  $net    = ($b + $a + $bonus) - $ded;

  $rows[] = [
    'id'=>$eid, 'code'=>$e['employee_code'], 'name'=>$e['full_name'],
    'payment_type'=>$e['payment_type'] ?? 'wps',
    'base'=>$b, 'allow'=>$a,
    'ot_hours'=>(float)$autoOT['hours'], 'ot_amount'=>$otAmount,
    'bonus_plus'=>$bonusPlus,
    'bonus_profile'=>$bonusProfile,
    'bonus_changed'=>$bonusChanged,
    'abs_days'=>$autoAbs, 'abs_ded'=>$absDed,
    'att_abs'=>round((float)($absByEmp[$eid] ?? 0), 2),
    'att_abs_dates'=>implode(', ', $absDatesByEmp[$eid] ?? []),
    'abs_reason'=>isset($_POST['abs_reason'][$eid]) ? (string)$_POST['abs_reason'][$eid]
      : (preg_match('/Abs typed [0-9.]+ vs attendance [0-9.]+: (.*?)(?: \| |$)/', (string)($saved['notes'] ?? ''), $absM) ? $absM[1] : ''),
    'daily_rate'=>$daily,
    'scheduled_days'=>(int)($scheduleSummary['expected_days'] ?? 0),
    'has_schedule'=>!empty($scheduleSummary['has_schedule']),
    'adv_open'=>$adv_open, 'ded_open'=>$ded_open,
    'adv_apply'=>$advApply, 'ded_apply'=>$dedApply,
    'net'=>$net,
    'cashback'=>$saved ? (float)($saved['cashback'] ?? 0) : 0.0,
    'bill_open'=>$billOpen,
    'bill_in_apply'=>min($dedApply, $billOpen),
  ];
}
$pageTitle = 'Build Payroll #' . (int)$run_id;
$pageStyles = '
  .payroll-build-wrap { max-width: 100%; }
  .payroll-meta .meta-chip {
    display: inline-flex; align-items: center; gap: .35rem;
    background: #fff; border: 1px solid #e5e7eb; border-radius: 999px;
    padding: .35rem .75rem; font-size: .85rem; color: #495057;
  }
  .payroll-table-card { border-radius: 16px; box-shadow: 0 10px 30px #0001; border: 0; overflow: hidden; }
  .payroll-table-scroll {
    overflow: auto;
    max-height: calc(100vh - 280px);
    border-top: 1px solid #eef0f3;
  }
  .payroll-build-table {
    margin: 0;
    min-width: 1480px;
    border-collapse: separate;
    border-spacing: 0;
  }
  .payroll-build-table thead th {
    position: sticky;
    top: 0;
    z-index: 3;
    background: #f8f9fa;
    white-space: nowrap;
    font-size: .78rem;
    text-transform: uppercase;
    letter-spacing: .02em;
    color: #495057;
    border-bottom: 2px solid #dee2e6;
    padding: .65rem .5rem;
    vertical-align: bottom;
  }
  .payroll-build-table thead th .small-note {
    display: block;
    text-transform: none;
    letter-spacing: 0;
    font-weight: 500;
    color: #6c757d;
    font-size: .72rem;
    margin-top: .15rem;
  }
  .payroll-build-table tbody td {
    vertical-align: middle;
    padding: .55rem .45rem;
    font-size: .875rem;
    white-space: nowrap;
  }
  .payroll-build-table tbody tr:hover { background: #fafbfc; }
  .col-sticky-code, .col-sticky-name {
    position: sticky;
    background: #fff;
    z-index: 2;
  }
  .payroll-build-table thead .col-sticky-code,
  .payroll-build-table thead .col-sticky-name {
    background: #f8f9fa;
    z-index: 4;
  }
  .col-sticky-code { left: 0; min-width: 84px; max-width: 96px; }
  .col-sticky-name { left: 84px; min-width: 200px; max-width: 240px; box-shadow: 4px 0 8px -4px rgba(0,0,0,.08); }
  .payroll-build-table tbody tr:hover .col-sticky-code,
  .payroll-build-table tbody tr:hover .col-sticky-name { background: #fafbfc; }
  .emp-name {
    font-weight: 600;
    white-space: normal;
    line-height: 1.25;
    max-width: 220px;
  }
  .emp-sub { font-size: .72rem; color: #6c757d; margin-top: .1rem; white-space: normal; }
  .payroll-build-table .form-control-sm {
    min-width: 0;
    width: 100%;
    font-variant-numeric: tabular-nums;
    padding: .25rem .4rem;
  }
  .col-money { min-width: 96px; width: 96px; }
  .col-ot { min-width: 150px; width: 150px; }
  .col-apply { min-width: 118px; width: 118px; }
  .col-abs { min-width: 88px; width: 88px; }
  .col-pct { min-width: 92px; text-align: center; }
  .col-net { min-width: 100px; font-variant-numeric: tabular-nums; }
  .col-pay { min-width: 120px; }
  .balance-pill {
    display: inline-flex; align-items: center; gap: .2rem;
    border-radius: 999px; padding: .18rem .5rem;
    font-size: .72rem; font-weight: 700;
    background: #eef6ff; color: #0d6efd; white-space: nowrap;
  }
  .balance-pill.empty { background: #f1f3f5; color: #6c757d; }
  .td-net { font-weight: 700; color: #1b4332; }
  .payroll-build-table:not(.show-cashback) .col-cashback { display: none; }
  .td-net-after { font-weight: 700; color: #7a4b00; }
  .footer-actions { position: sticky; bottom: 0; background: #fff; border-top: 1px solid #eef0f3; z-index: 5; }
';
?>
<?php require_once __DIR__ . '/includes/hr_layout_header.php'; ?>

<?php
$buildActions = '<a class="btn btn-outline-secondary" href="payroll_runs.php">Back to runs</a>';
if (!$canEditRun) {
    $buildActions .= '<a class="btn btn-outline-primary" href="payroll_run_view.php?id=' . (int)$run_id . '">View posted</a>';
}
echo hr_ui_page_header(
    'Build ' . hr_payroll_run_type_label($payrollType) . ' #' . (int)$run_id,
    $from . ' → ' . $to . ' · ' . count($rows) . ' employee(s) · Status: ' . $run_status,
    [
        ['label' => 'HR', 'href' => $hrBase . '/dashboard'],
        ['label' => 'Payroll', 'href' => $hrBase . '/payroll_runs'],
        ['label' => 'Build'],
    ],
    $buildActions
);
?>

  <div class="payroll-build-wrap">
    <div class="payroll-meta d-flex flex-wrap gap-2 mb-3">
      <?php if ($companyName !== ''): ?>
        <span class="meta-chip"><i class="bi bi-building"></i><?= htmlspecialchars($companyName) ?></span>
      <?php endif; ?>
      <span class="meta-chip"><i class="bi bi-calendar3"></i><?= htmlspecialchars($from) ?> → <?= htmlspecialchars($to) ?></span>
      <span class="meta-chip"><i class="bi bi-people"></i><?= count($rows) ?> employee(s)</span>
      <span class="meta-chip">
        Status:
        <span class="badge text-bg-<?= $run_status === 'open' ? 'primary' : ($run_status === 'draft' ? 'warning' : 'secondary') ?>"><?= htmlspecialchars($run_status) ?></span>
      </span>
      <?php if ($runHasValidationOverride): ?>
        <span class="meta-chip">
          <span class="badge text-bg-danger">Validation Override</span>
        </span>
      <?php endif; ?>
    </div>

    <?php if ($err): ?>
      <div class="alert alert-danger" id="payrollServerError" role="alert">
        <strong>Action blocked.</strong>
        <div class="mt-1"><?= htmlspecialchars($err) ?></div>
      </div>
    <?php endif; ?>
    <?php if ($msg): ?><div class="alert alert-success"><?= htmlspecialchars($msg) ?><?php if ($cashReceiptId > 0): ?> <a href="loan_cash_receipt.php?id=<?= $cashReceiptId ?>" class="btn btn-sm btn-outline-success ms-2" target="_blank">Print receipt</a><?php endif; ?></div><?php endif; ?>

    <div class="alert alert-danger d-none" id="payrollClientError" role="alert"></div>

    <div class="alert alert-warning py-2">
      <strong>WPS / deduction guards:</strong>
      Each employee must keep ≥ <strong>85%</strong> take-home (deductions ≤ <strong>15%</strong> of earnings).
      <?php if ($payrollType === 'wps'): ?>
        WPS company rule: ≥ <strong>90%</strong> of employees in this run must have net &gt; 0.
      <?php endif; ?>
      Violations block Save Draft and Post<?= $canOverrideValidation ? ' unless an authorized Validation Override is confirmed' : '' ?>.
    </div>

    <?php if ($runHasValidationOverride): ?>
      <div class="alert alert-danger py-2">
        <strong>Validation Override</strong> is recorded on this run.
        <?php if (!empty($run['validation_override_reason'])): ?>
          <div class="small mt-1">Reason: <?= htmlspecialchars((string)$run['validation_override_reason']) ?></div>
        <?php endif; ?>
        <?php if (!empty($run['validation_override_at'])): ?>
          <div class="small text-muted">At <?= htmlspecialchars((string)$run['validation_override_at']) ?></div>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <?php if (!$canEditRun): ?>
      <div class="alert alert-info">This payroll run is <strong><?= htmlspecialchars($run_status) ?></strong> and cannot be edited.</div>
    <?php endif; ?>

    <form method="post" action="payroll_run_build.php?id=<?= (int)$run_id ?>" id="payrollBuildForm">
      <?php csrf_field(); ?>
      <input type="hidden" name="run_id" value="<?= (int)$run_id ?>">
      <input type="hidden" name="validation_override" id="validationOverrideFlag" value="0">
      <input type="hidden" name="validation_override_reason" id="validationOverrideReason" value="">
      <div class="card payroll-table-card">
        <div class="card-header bg-white d-flex flex-wrap align-items-center justify-content-between gap-2 py-3">
          <div>
            <strong>Preview / Adjust</strong>
            <div class="small text-muted">Scroll horizontally if needed. Employee name stays fixed on the left.</div>
          </div>
          <div class="d-flex align-items-center gap-3">
            <?php if ($cashbackReady): ?>
              <div class="form-check form-switch mb-0" title="Extra line under Net only. Net pay and WPS do not change.">
                <input class="form-check-input" type="checkbox" role="switch" name="show_cashback" value="1" id="showCashbackToggle" <?= $cashbackOn ? 'checked' : '' ?> <?= $canEditRun ? '' : 'disabled' ?>>
                <label class="form-check-label small fw-semibold" for="showCashbackToggle">Show cashback</label>
              </div>
            <?php endif; ?>
            <div class="small text-muted d-none d-md-block">Take-home % starts at 100% · red at/below 85%</div>
          </div>
        </div>
        <?php if ($cashbackReady): ?>
          <div class="alert alert-info small rounded-0 border-0 border-bottom mb-0 py-2 col-cashback-note<?= $cashbackOn ? '' : ' d-none' ?>">
            <strong>Cashback:</strong> <?= htmlspecialchars(hr_payroll_cashback_note()) ?>
            Saved with Save Draft / Post.
          </div>
        <?php endif; ?>

        <div class="payroll-table-scroll">
          <table class="table table-hover payroll-build-table mb-0<?= $cashbackOn ? ' show-cashback' : '' ?>" id="payrollBuildTable">
            <thead>
              <tr>
                <th class="col-sticky-code">Code</th>
                <th class="col-sticky-name">Employee</th>
                <th class="col-pay">Payment</th>
                <th class="col-money">Base</th>
                <th class="col-money">Allow</th>
                <th class="col-ot">OT hrs / amt</th>
                <th class="col-money">Bonus+</th>
                <th class="col-apply">Loan / Adv<span class="small-note">balance → apply</span></th>
                <th class="col-apply">Other Ded.<span class="small-note">balance → apply</span></th>
                <th class="col-abs">Absence<span class="small-note">days · half=0.5</span></th>
                <th class="col-money">Abs Ded</th>
                <th class="col-pct">Take-home %<span class="small-note">from 100%</span></th>
                <th class="col-net">Net</th>
                <?php if ($cashbackReady): ?>
                  <th class="col-money col-cashback">Cashback<span class="small-note">not in WPS</span></th>
                  <th class="col-net col-cashback">Net after<span class="small-note">cashback</span></th>
                <?php endif; ?>
              </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $r): $eid = $r['id']; ?>
              <tr data-scheduled-days="<?= !empty($r['has_schedule']) ? (int)$r['scheduled_days'] : 0 ?>">
                <td class="col-sticky-code text-muted"><?= htmlspecialchars($r['code']) ?></td>
                <td class="col-sticky-name">
                  <div class="emp-name" title="<?= htmlspecialchars($r['name']) ?>"><?= htmlspecialchars($r['name']) ?></div>
                  <div class="emp-sub">
                    Daily <?= number_format($r['daily_rate'], 2) ?>
                    <?php if (!empty($r['has_schedule'])): ?> · Sched <?= (int)$r['scheduled_days'] ?>d<?php endif; ?>
                    · OT <?= number_format($r['ot_hours'], 2) ?>h
                  </div>
                </td>
                <td class="col-pay"><span class="badge text-bg-light border"><?= htmlspecialchars(hr_payroll_payment_type_label($r['payment_type'])) ?></span></td>
                <td class="col-money"><input name="base[<?= $eid ?>]" value="<?= number_format($r['base'], 2, '.', '') ?>" class="form-control form-control-sm"></td>
                <td class="col-money"><input name="allow[<?= $eid ?>]" value="<?= number_format($r['allow'], 2, '.', '') ?>" class="form-control form-control-sm"></td>
                <td class="col-ot">
                  <div class="d-flex gap-1">
                    <input value="<?= number_format($r['ot_hours'], 2, '.', '') ?>" class="form-control form-control-sm" disabled title="OT hours (approved)" style="max-width:58px">
                    <input name="ot_amt[<?= $eid ?>]" value="<?= number_format($r['ot_amount'], 2, '.', '') ?>" class="form-control form-control-sm" title="OT amount">
                  </div>
                </td>
                <td class="col-money"><input name="bonus_plus[<?= $eid ?>]" value="<?= number_format($r['bonus_plus'], 2, '.', '') ?>" class="form-control form-control-sm"><?php if ($r['bonus_profile'] > 0 || $r['bonus_changed']): ?><div class="small <?= $r['bonus_changed'] ? 'text-warning' : 'text-muted' ?>" data-profile-bonus="<?= number_format($r['bonus_profile'], 2, '.', '') ?>">+ <?= number_format($r['bonus_profile'], 2) ?> profile bonus<?= $r['bonus_changed'] ? ' (changed — save to keep)' : '' ?></div><?php endif; ?></td>
                <td class="col-apply">
                  <div class="balance-pill <?= $r['adv_open'] > 0 ? '' : 'empty' ?>">Bal <?= number_format($r['adv_open'], 2) ?></div>
                  <input name="adv_apply[<?= $eid ?>]" value="<?= number_format($r['adv_apply'], 2, '.', '') ?>" class="form-control form-control-sm mt-1" min="0" max="<?= number_format($r['adv_open'], 2, '.', '') ?>" placeholder="Apply">
                  <?php if ($canEditRun && !empty($openLoansByEmp[$eid])): ?>
                    <button type="button" class="btn btn-link btn-sm p-0 mt-1 small btn-loan-cash"
                            data-bs-toggle="modal" data-bs-target="#payrollLoanCashModal"
                            data-employee-id="<?= $eid ?>"
                            data-adv-open="<?= number_format($r['adv_open'], 2, '.', '') ?>"
                            data-employee-label="<?= htmlspecialchars($r['name'] . ' (' . $r['code'] . ')') ?>"
                            data-loans="<?= htmlspecialchars(json_encode($openLoansByEmp[$eid])) ?>"
                            title="Employee pays cash to HR — reduces the loan, not the salary">+ Cash repayment</button>
                  <?php endif; ?>
                </td>
                <td class="col-apply">
                  <div class="balance-pill <?= $r['ded_open'] > 0 ? '' : 'empty' ?>">Bal <?= number_format($r['ded_open'], 2) ?></div>
                  <input name="ded_apply[<?= $eid ?>]" value="<?= number_format($r['ded_apply'], 2, '.', '') ?>" class="form-control form-control-sm mt-1" min="0" max="<?= number_format($r['ded_open'], 2, '.', '') ?>" placeholder="Apply">
                  <?php if ($r['bill_open'] > 0.005): ?>
                    <div class="small text-muted mt-1" title="Open bill excess from the employee's Bills tab">
                      <?php if ($r['bill_in_apply'] <= 0.005): ?>(bill excess open <?= number_format($r['bill_open'], 2) ?>)
                      <?php else: ?>(incl. bill excess <?= number_format($r['bill_in_apply'], 2) ?><?= $r['bill_in_apply'] + 0.005 < $r['bill_open'] ? ' of ' . number_format($r['bill_open'], 2) . ', rest next month' : '' ?>)<?php endif; ?>
                    </div>
                  <?php endif; ?>
                </td>
                <td class="col-abs">
                  <input name="abs_days[<?= $eid ?>]" type="number" step="0.5" min="0" value="<?= number_format((float)$r['abs_days'], 2, '.', '') ?>" class="form-control form-control-sm js-abs-days" data-att-abs="<?= number_format($r['att_abs'], 2, '.', '') ?>" title="Full absent = 1; attendance half-day = 0.5">
                  <?php $absDiff = abs((float)$r['abs_days'] - $r['att_abs']) > 0.001; ?>
                  <div class="small mt-1 js-abs-att <?= $absDiff ? 'text-danger fw-semibold' : 'text-muted' ?>"<?= $r['att_abs_dates'] !== '' ? ' title="' . htmlspecialchars($r['att_abs_dates']) . '" style="cursor:help;text-decoration:underline dotted"' : '' ?>>Attendance: <?= hr_payroll_abs_fmt($r['att_abs']) ?></div>
                  <input name="abs_reason[<?= $eid ?>]" value="<?= htmlspecialchars($r['abs_reason']) ?>" maxlength="120" class="form-control form-control-sm mt-1 js-abs-reason<?= $absDiff ? '' : ' d-none' ?>" placeholder="Why different?" title="Needed when the absent days differ from attendance" <?= $canEditRun ? '' : 'disabled' ?>>
                </td>
                <td class="col-money text-muted td-absded"><?= number_format($r['abs_ded'], 2) ?></td>
                <td class="col-pct td-dedpct"><span class="badge text-bg-secondary">100%</span></td>
                <td class="col-net td-net"><?= number_format($r['net'], 2) ?></td>
                <?php if ($cashbackReady): ?>
                  <td class="col-money col-cashback"><input name="cashback[<?= $eid ?>]" type="number" step="0.01" min="0" value="<?= number_format($r['cashback'], 2, '.', '') ?>" class="form-control form-control-sm" title="Handed back by the employee. Not deducted from net pay or WPS." <?= $canEditRun ? '' : 'disabled' ?>></td>
                  <td class="col-net col-cashback td-net-after"><?= number_format($r['net'] - $r['cashback'], 2) ?></td>
                <?php endif; ?>
              </tr>
            <?php endforeach; if (!$rows): ?>
              <tr>
                <td colspan="<?= $cashbackReady ? 15 : 13 ?>" class="text-center text-muted py-5">
                  No <?= htmlspecialchars(strtolower(hr_payroll_payment_type_label($payrollType))) ?> employees found for this company and period.
                </td>
              </tr>
            <?php endif; ?>
            </tbody>
            <?php if ($settledOut): /* in tfoot, so the totals script never reads these rows */ ?>
            <tfoot>
              <?php foreach ($settledOut as $so): ?>
              <tr class="table-light text-muted">
                <td class="col-sticky-code"><?= htmlspecialchars($so['code']) ?></td>
                <td class="col-sticky-name"><div class="emp-name" title="<?= htmlspecialchars($so['name']) ?>"><?= htmlspecialchars($so['name']) ?></div></td>
                <td colspan="<?= $cashbackReady ? 13 : 11 ?>">
                  <span class="badge text-bg-success">Final settlement done</span>
                  <span class="small ms-1">completed <?= htmlspecialchars($so['on']) ?> · not paid in this run</span>
                </td>
              </tr>
              <?php endforeach; ?>
            </tfoot>
            <?php endif; ?>
          </table>
        </div>

        <div class="card-footer footer-actions d-flex flex-wrap gap-2 align-items-center py-3">
          <?php if ($canEditRun): ?>
            <?php if ($canOverrideValidation): ?>
              <div class="form-check me-2">
                <input class="form-check-input" type="checkbox" id="validationOverrideChk" value="1">
                <label class="form-check-label" for="validationOverrideChk">
                  Override Validation
                  <span class="small text-muted d-block">Authorized users only — requires reason &amp; confirmation</span>
                </label>
              </div>
            <?php endif; ?>
            <button type="submit" class="btn btn-outline-secondary" data-payroll-action="draft">Save Draft</button>
            <button type="submit" name="post_run" value="1" class="btn btn-success ms-auto" data-payroll-action="post" <?= !$rows ? 'disabled' : '' ?>>
              Post Run
            </button>
          <?php else: ?>
            <a class="btn btn-secondary" href="payroll_runs.php">Back</a>
          <?php endif; ?>
        </div>
      </div>
    </form>

    <?php if ($canEditRun && $canOverrideValidation): ?>
    <div class="modal fade" id="payrollOverrideModal" tabindex="-1" aria-labelledby="payrollOverrideModalLabel" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title" id="payrollOverrideModalLabel">Confirm Validation Override</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body">
            <div class="alert alert-warning mb-3">
              You are about to save or post this payroll <strong>despite failing</strong> the take-home / WPS validation rules.
              This action is audited (user, company, period, failed rules, and reason).
            </div>
            <label for="payrollOverrideReasonInput" class="form-label">Override reason <span class="text-danger">*</span></label>
            <textarea class="form-control" id="payrollOverrideReasonInput" rows="3" maxlength="2000" required
              placeholder="Explain why this payroll must proceed despite validation failures"></textarea>
            <div class="form-text">Minimum 5 characters. This reason is stored on the payroll run and in audit history.</div>
            <div class="text-danger small mt-2 d-none" id="payrollOverrideReasonError">Please enter a reason (at least 5 characters).</div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="button" class="btn btn-danger" id="payrollOverrideConfirmBtn">Confirm Override &amp; Continue</button>
          </div>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <?php if ($canEditRun && $openLoansByEmp): ?>
    <div class="modal fade" id="payrollLoanCashModal" tabindex="-1" aria-labelledby="payrollLoanCashModalLabel" aria-hidden="true">
      <div class="modal-dialog">
        <form method="post" action="loan_settle_cash.php" class="modal-content" id="payrollLoanCashForm">
          <?php csrf_field(); ?>
          <input type="hidden" name="type" value="loan">
          <input type="hidden" name="employee_id" id="plcEmployeeId" value="">
          <input type="hidden" name="return" value="payroll_run_build.php?id=<?= (int)$run_id ?>&cash=1">
          <div class="modal-header">
            <h5 class="modal-title" id="payrollLoanCashModalLabel">Record cash repayment</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body">
            <div class="alert alert-light border small mb-3">
              The employee pays this <strong>directly to HR</strong>. It reduces the loan only —
              salary, deductions and net pay on this run do <strong>not</strong> change, so WPS stays within 15%.
            </div>
            <div class="alert alert-warning small py-2 mb-3">
              <strong>Save Draft first</strong> if you changed other rows — unsaved changes in the table will be lost.
            </div>
            <div class="mb-2 small text-muted" id="plcEmployeeLabel"></div>
            <div class="border rounded p-2 mb-3 small bg-light">
              <div class="d-flex justify-content-between"><span>Earnings this run</span><span id="plcEarn">—</span></div>
              <div class="d-flex justify-content-between"><span>15% WPS limit</span><span id="plcLimit">—</span></div>
              <div class="d-flex justify-content-between"><span>Absence + other deductions</span><span id="plcOther">—</span></div>
              <div class="d-flex justify-content-between fw-semibold border-top mt-1 pt-1"><span>Max loan deduction via payroll</span><span id="plcRoom">—</span></div>
            </div>
            <div class="mb-2">
              <label class="form-label" for="plcAgreed">Agreed repayment this month (AED)</label>
              <input type="number" step="0.01" min="0" class="form-control" id="plcAgreed" placeholder="e.g. 500">
            </div>
            <div class="alert alert-success small py-2 mb-3 d-none" id="plcSplit"></div>
            <div class="mb-3">
              <label class="form-label" for="plcLoan">Loan</label>
              <select class="form-select" name="id" id="plcLoan" required></select>
            </div>
            <div class="mb-3">
              <label class="form-label" for="plcAmount">Amount received (AED)</label>
              <input type="number" step="0.01" min="0.01" class="form-control" name="amount" id="plcAmount" required>
              <div class="form-text">Cannot exceed the loan's outstanding balance.</div>
            </div>
            <div class="mb-3">
              <label class="form-label" for="plcDate">Payment date</label>
              <input type="date" class="form-control" name="settle_date" id="plcDate" value="<?= date('Y-m-d') ?>" required>
            </div>
            <div class="mb-0">
              <label class="form-label" for="plcNotes">Notes (optional)</label>
              <input type="text" class="form-control" name="notes" id="plcNotes" placeholder="e.g. Cash received by HR">
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-success">Save cash repayment</button>
          </div>
        </form>
      </div>
    </div>
    <script>
    (function () {
      var modal = document.getElementById('payrollLoanCashModal');
      if (!modal) return;
      var sel = document.getElementById('plcLoan');
      var amt = document.getElementById('plcAmount');
      function syncMax() {
        var opt = sel.options[sel.selectedIndex];
        amt.max = opt ? opt.getAttribute('data-remaining') : '';
      }
      sel.addEventListener('change', syncMax);
      modal.addEventListener('show.bs.modal', function (event) {
        var btn = event.relatedTarget;
        if (!btn) return;
        var loans = [];
        try { loans = JSON.parse(btn.getAttribute('data-loans') || '[]'); } catch (e) {}
        document.getElementById('plcEmployeeId').value = btn.getAttribute('data-employee-id') || '';
        document.getElementById('plcEmployeeLabel').textContent = btn.getAttribute('data-employee-label') || '';
        sel.innerHTML = '';
        loans.forEach(function (l) {
          var o = document.createElement('option');
          o.value = l.id;
          o.setAttribute('data-remaining', Number(l.remaining).toFixed(2));
          o.textContent = 'Loan #' + l.id + ' · ' + l.date + ' · balance AED ' + Number(l.remaining).toFixed(2) + (l.desc ? ' · ' + l.desc : '');
          sel.appendChild(o);
        });
        amt.value = '';
        syncMax();
        currentRow = btn.closest('tr');
        currentEid = btn.getAttribute('data-employee-id') || '';
        advOpen = parseFloat(btn.getAttribute('data-adv-open') || '0') || 0;
        agreed.value = '';
        var a = window.payrollRowAmounts ? window.payrollRowAmounts(currentRow) : null;
        var earn = a ? a.earnings : 0;
        var other = a ? Math.max(0, a.deductions - a.advApply) : 0;
        // Page blocks take-home at or below 85%, so stay just under 15%; whole dirhams keep the cash part round.
        room = Math.max(0, Math.floor(earn * 0.15 - other - 0.01));
        document.getElementById('plcEarn').textContent = earn.toFixed(2);
        document.getElementById('plcLimit').textContent = (earn * 0.15).toFixed(2);
        document.getElementById('plcOther').textContent = other.toFixed(2);
        document.getElementById('plcRoom').textContent = room.toFixed(2);
        splitBox.classList.add('d-none');
        returnInput.value = baseReturn;
      });

      var agreed = document.getElementById('plcAgreed');
      var splitBox = document.getElementById('plcSplit');
      var returnInput = modal.querySelector('input[name="return"]');
      var baseReturn = returnInput.value;
      var currentRow = null, currentEid = '', advOpen = 0, room = 0;
      agreed.addEventListener('input', function () {
        var want = parseFloat(agreed.value || '0') || 0;
        returnInput.value = baseReturn;
        if (!(want > 0)) { splitBox.classList.add('d-none'); return; }
        if (want > advOpen + 0.005) {
          splitBox.className = 'alert alert-danger small py-2 mb-3';
          splitBox.textContent = 'Agreed amount is more than the loan balance (' + advOpen.toFixed(2) + ').';
          return;
        }
        var viaPayroll = Math.min(want, room);
        var cash = Math.round((want - viaPayroll) * 100) / 100;
        splitBox.className = 'alert alert-success small py-2 mb-3';
        splitBox.innerHTML = 'Deduct in payroll (Loan/Adv apply): <strong>' + viaPayroll.toFixed(2) + '</strong><br>'
          + 'Collect in cash: <strong>' + cash.toFixed(2) + '</strong>'
          + (cash > 0.005 ? '' : '<br>No cash needed — the whole amount fits within WPS.');
        amt.value = cash > 0.005 ? cash.toFixed(2) : '';
        if (!document.getElementById('plcNotes').value || /^Agreed /.test(document.getElementById('plcNotes').value)) {
          document.getElementById('plcNotes').value = 'Agreed ' + want.toFixed(2) + ': payroll ' + viaPayroll.toFixed(2) + ' + cash ' + cash.toFixed(2);
        }
        returnInput.value = baseReturn + '&adv_set=' + currentEid + ':' + viaPayroll.toFixed(2);
      });
    })();
    </script>
    <?php endif; ?>

    <div class="small text-muted mt-3">
      Loan/advance and fine balances are remaining amounts available to apply.
      Take-home % = net ÷ earnings (starts at 100%). Red at/below 85% take-home.
      Absence: attendance <strong>absent</strong> = 1 day, <strong>half</strong> = 0.5 day (two half-days = 1 day).
      Uses scheduled workdays when set; otherwise (basic + allowance) ÷ 30 × days.
    </div>
  </div>

<script>
(function () {
  const table = document.getElementById('payrollBuildTable');
  const form = document.getElementById('payrollBuildForm');
  const clientError = document.getElementById('payrollClientError');
  const minTakeHomePct = 85;
  const minPositiveNetRatio = 0.90;
  const payrollType = <?= json_encode($payrollType) ?>;
  const canOverride = <?= $canOverrideValidation ? 'true' : 'false' ?>;
  let pendingSubmitter = null;
  let overrideConfirmed = false;
  let allowNativeSubmit = false;

  function num(v) { v = (v ?? '').toString().trim(); return v === '' ? 0 : (parseFloat(v.replace(/,/g,'')) || 0); }
  function fmt2(n) { return (Math.round(n * 100) / 100).toFixed(2); }

  function rowAmounts(row) {
    const base      = num(row.querySelector('input[name^="base["]')?.value);
    const allow     = num(row.querySelector('input[name^="allow["]')?.value);
    const otAmt     = num(row.querySelector('input[name^="ot_amt["]')?.value);
    const bonusPlus = num(row.querySelector('input[name^="bonus_plus["]')?.value);
    const advApply  = num(row.querySelector('input[name^="adv_apply["]')?.value);
    const dedApply  = num(row.querySelector('input[name^="ded_apply["]')?.value);
    const absDays   = num(row.querySelector('input[name^="abs_days["]')?.value);
    const scheduledDays = num(row.dataset.scheduledDays || '0');
    const daily = scheduledDays > 0 ? ((base + allow) / scheduledDays) : ((base + allow) / 30.0);
    const absDed = absDays * daily;
    const bonusProfile = num(row.querySelector('[data-profile-bonus]')?.dataset.profileBonus);
    const bonus = otAmt + bonusPlus + bonusProfile;
    const earnings = base + allow + bonus;
    const deductions = advApply + dedApply + absDed;
    const net = earnings - deductions;
    const takeHomePct = earnings > 0.005 ? (net / earnings) * 100 : (deductions > 0.005 ? 0 : 100);
    const name = (row.querySelector('.emp-name')?.textContent || 'Employee').trim();
    return { name, earnings, deductions, net, takeHomePct, absDed, advApply };
  }
  window.payrollRowAmounts = rowAmounts;

  function recalcRow(row) {
    if (!row) return;
    const a = rowAmounts(row);
    const absCell = row.querySelector('.td-absded');
    const netCell = row.querySelector('.td-net');
    const pctCell = row.querySelector('.td-dedpct');
    if (absCell) absCell.textContent = fmt2(a.absDed);
    if (netCell) netCell.textContent = fmt2(a.net);
    // Cashback sits outside net: only "Net after cashback" moves.
    const afterCell = row.querySelector('.td-net-after');
    if (afterCell) {
      const after = a.net - num(row.querySelector('input[name^="cashback["]')?.value);
      afterCell.textContent = fmt2(after);
      afterCell.classList.toggle('text-danger', after < -0.005);
    }
    if (pctCell) {
      let cls = 'text-bg-success';
      if (a.takeHomePct <= minTakeHomePct) cls = 'text-bg-danger';
      else if (a.takeHomePct <= 90) cls = 'text-bg-warning text-dark';
      else if (a.takeHomePct < 99.95) cls = 'text-bg-primary';
      else cls = 'text-bg-secondary';
      pctCell.innerHTML = '<span class="badge ' + cls + '" title="Net ' + fmt2(a.net) + ' of earnings ' + fmt2(a.earnings) + ' (deductions ' + fmt2(a.deductions) + ')">' + a.takeHomePct.toFixed(1) + '%</span>';
    }
  }

  function collectClientViolations() {
    const issues = [];
    let total = 0;
    let positive = 0;
    document.querySelectorAll('#payrollBuildTable tbody tr').forEach(function (row) {
      if (!row.querySelector('input[name^="base["]')) return;
      const a = rowAmounts(row);
      total++;
      if (a.net > 0.005) positive++;
      if (a.earnings > 0.005 && a.takeHomePct <= minTakeHomePct + 0.0001) {
        issues.push(a.name + ' take-home is ' + a.takeHomePct.toFixed(1) + '% (must be above 85%).');
      } else if (a.earnings <= 0.005 && a.deductions > 0.005) {
        issues.push(a.name + ': cannot apply deductions when run earnings are zero.');
      }
    });
    if (payrollType === 'wps' && total > 0) {
      const ratio = positive / total;
      if (ratio + 0.00001 < minPositiveNetRatio) {
        issues.push(
          'WPS company rule: only ' + positive + ' of ' + total +
          ' employees (' + (ratio * 100).toFixed(1) + '%) would receive net pay > 0 (minimum 90%).'
        );
      }
    }
    return issues;
  }

  // Not a WPS rule, so Override Validation does not lift it.
  function collectCashbackIssues() {
    const issues = [];
    // Hidden amounts count too, so turning the toggle on later never shows a negative balance.
    const hint = document.getElementById('showCashbackToggle')?.checked ? '' : ' Turn on Show cashback to change it.';
    document.querySelectorAll('#payrollBuildTable tbody tr').forEach(function (row) {
      const input = row.querySelector('input[name^="cashback["]');
      if (!input) return;
      const a = rowAmounts(row);
      const cashback = num(input.value);
      if (cashback < 0) {
        issues.push(a.name + ' cashback cannot be negative.');
      } else if (cashback > 0.005 && cashback > a.net + 0.005) {
        issues.push(a.name + ' cashback (' + fmt2(cashback) + ') is more than net pay (' + fmt2(a.net) + ').' + hint);
      }
    });
    return issues;
  }

  function showClientError(html) {
    if (!clientError) {
      alert(html.replace(/<[^>]+>/g, ' '));
      return;
    }
    clientError.innerHTML = html;
    clientError.classList.remove('d-none');
    clientError.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }

  function hideClientError() {
    if (!clientError) return;
    clientError.classList.add('d-none');
    clientError.innerHTML = '';
  }

  function blockForValidation(actionLabel) {
    const issues = collectClientViolations();
    if (!issues.length) return false;
    const overrideChk = document.getElementById('validationOverrideChk');
    const wantsOverride = canOverride && !!(overrideChk && overrideChk.checked);
    if (wantsOverride) return false;

    let html = '<strong>' + actionLabel + ' blocked by payroll validation.</strong>';
    html += '<ul class="mb-2 mt-2">';
    issues.slice(0, 8).forEach(function (msg) {
      html += '<li>' + msg + '</li>';
    });
    if (issues.length > 8) {
      html += '<li>…and ' + (issues.length - 8) + ' more.</li>';
    }
    html += '</ul>';
    if (canOverride) {
      html += 'To continue anyway, check <strong>Override Validation</strong>, enter a reason in the confirmation dialog, then try again.';
    } else {
      html += 'Reduce deductions so take-home stays above 85%, or ask an authorized Owner/Admin to use Override Validation.';
    }
    showClientError(html);
    if (canOverride && overrideChk) {
      overrideChk.focus();
      overrideChk.closest('.form-check')?.classList.add('border', 'border-danger', 'rounded', 'p-2');
    }
    return true;
  }

  table?.addEventListener('input', function (e) {
    const t = e.target;
    if (!(t instanceof HTMLInputElement)) return;
    hideClientError();
    recalcRow(t.closest('tr'));
    // Absent days different from attendance: show the reason box and the attendance figure in red.
    if (t.classList.contains('js-abs-days')) {
      const cell = t.closest('td');
      const diff = Math.abs(num(t.value) - num(t.dataset.attAbs)) > 0.001;
      cell?.querySelector('.js-abs-reason')?.classList.toggle('d-none', !diff);
      const att = cell?.querySelector('.js-abs-att');
      if (att) { att.classList.toggle('text-danger', diff); att.classList.toggle('fw-semibold', diff); att.classList.toggle('text-muted', !diff); }
    }
  });

  document.querySelectorAll('#payrollBuildTable tbody tr').forEach(recalcRow);

  document.getElementById('showCashbackToggle')?.addEventListener('change', function () {
    hideClientError();
    table?.classList.toggle('show-cashback', this.checked);
    document.querySelector('.col-cashback-note')?.classList.toggle('d-none', !this.checked);
  });

  const advPrefill = <?= json_encode($advPrefill) ?>;
  if (advPrefill) {
    const inp = document.querySelector('input[name="adv_apply[' + advPrefill.eid + ']"]');
    if (inp) {
      inp.value = fmt2(advPrefill.amount);
      inp.classList.add('border-warning', 'border-2');
      recalcRow(inp.closest('tr'));
      inp.scrollIntoView({ behavior: 'smooth', block: 'center' });
      const note = document.createElement('div');
      note.className = 'alert alert-warning';
      note.innerHTML = 'Loan/Adv apply for <strong>' + rowAmounts(inp.closest('tr')).name.replace(/[<>&]/g, '') + '</strong> set to <strong>'
        + fmt2(advPrefill.amount) + '</strong> (the WPS part). Click <strong>Save Draft</strong> to keep it.';
      form?.parentNode.insertBefore(note, form);
    }
  }

  const serverErr = document.getElementById('payrollServerError');
  if (serverErr) {
    serverErr.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }

  function isPostAction(submitter) {
    return !!(submitter && submitter.getAttribute('name') === 'post_run');
  }

  function submitFormNow(submitter) {
    if (!form) return;
    allowNativeSubmit = true;
    if (typeof form.requestSubmit === 'function') {
      form.requestSubmit(submitter || undefined);
      return;
    }
    if (submitter && submitter.name === 'post_run') {
      let hidden = form.querySelector('input[name="post_run"][data-temp="1"]');
      if (!hidden) {
        hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = 'post_run';
        hidden.value = '1';
        hidden.dataset.temp = '1';
        form.appendChild(hidden);
      }
    }
    form.submit();
  }

  form?.addEventListener('submit', function (e) {
    const submitter = e.submitter || pendingSubmitter;
    const actionLabel = isPostAction(submitter) ? 'Post' : 'Save draft';
    const overrideChk = document.getElementById('validationOverrideChk');
    const wantsOverride = canOverride && !!(overrideChk && overrideChk.checked);

    if (allowNativeSubmit) {
      allowNativeSubmit = false;
      return;
    }

    const cashbackIssues = collectCashbackIssues();
    if (cashbackIssues.length) {
      e.preventDefault();
      showClientError('<strong>' + actionLabel + ' blocked.</strong><ul class="mb-0 mt-2"><li>'
        + cashbackIssues.slice(0, 8).map(function (m) { return m.replace(/[<>&]/g, ''); }).join('</li><li>')
        + '</li></ul>');
      return;
    }

    // Block immediately with a clear message (before post confirm / reload).
    if (!wantsOverride && blockForValidation(actionLabel)) {
      e.preventDefault();
      delete form.dataset.postConfirmed;
      overrideConfirmed = false;
      return;
    }

    if (wantsOverride && !overrideConfirmed) {
      e.preventDefault();
      hideClientError();
      pendingSubmitter = submitter;
      const reasonErr = document.getElementById('payrollOverrideReasonError');
      if (reasonErr) reasonErr.classList.add('d-none');
      const modalEl = document.getElementById('payrollOverrideModal');
      if (modalEl && window.bootstrap && bootstrap.Modal) {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
      } else {
        const reason = window.prompt('Override reason (required):', '');
        if (!reason || reason.trim().length < 5) {
          showClientError('<strong>Override reason is required</strong> (minimum 5 characters).');
          return;
        }
        document.getElementById('validationOverrideFlag').value = '1';
        document.getElementById('validationOverrideReason').value = reason.trim();
        overrideConfirmed = true;
        if (isPostAction(submitter)) {
          if (!confirm('Post and lock this payroll run with Validation Override? You will not be able to edit afterwards.')) {
            overrideConfirmed = false;
            return;
          }
        }
        submitFormNow(submitter);
      }
      return;
    }

    if (!wantsOverride) {
      document.getElementById('validationOverrideFlag').value = '0';
      document.getElementById('validationOverrideReason').value = '';
    }

    if (isPostAction(submitter) && !form.dataset.postConfirmed) {
      e.preventDefault();
      if (!confirm('Post and lock this payroll run? You will not be able to edit afterwards.')) {
        overrideConfirmed = false;
        return;
      }
      form.dataset.postConfirmed = '1';
      submitFormNow(submitter);
    }
  });

  document.getElementById('payrollOverrideConfirmBtn')?.addEventListener('click', function () {
    const input = document.getElementById('payrollOverrideReasonInput');
    const reason = (input?.value || '').trim();
    const reasonErr = document.getElementById('payrollOverrideReasonError');
    if (reason.length < 5) {
      reasonErr?.classList.remove('d-none');
      input?.focus();
      return;
    }
    reasonErr?.classList.add('d-none');
    document.getElementById('validationOverrideFlag').value = '1';
    document.getElementById('validationOverrideReason').value = reason;
    overrideConfirmed = true;
    const modalEl = document.getElementById('payrollOverrideModal');
    if (modalEl && window.bootstrap && bootstrap.Modal) {
      bootstrap.Modal.getOrCreateInstance(modalEl).hide();
    }
    const submitter = pendingSubmitter;
    if (isPostAction(submitter)) {
      if (!confirm('Post and lock this payroll run with Validation Override? You will not be able to edit afterwards.')) {
        overrideConfirmed = false;
        return;
      }
    }
    submitFormNow(submitter);
  });

  document.getElementById('validationOverrideChk')?.addEventListener('change', function () {
    hideClientError();
    this.closest('.form-check')?.classList.remove('border', 'border-danger', 'rounded', 'p-2');
  });
})();
</script>

<?php require_once __DIR__ . '/includes/hr_layout_footer.php'; ?>

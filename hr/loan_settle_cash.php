<?php
/**
 * Record cash settlement against a loan/advance or fine (shared HR, all companies).
 * Stays under hr/ — redirects back to employee profile or loans list.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/includes/hr_loans.php';
require_role(['Owner', 'Admin', 'HR'], $conn);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('POST required');
}
csrf_verify();

$type = $_POST['type'] ?? 'loan'; // loan | deduction
$id = (int)($_POST['id'] ?? 0);
$amount = (float)($_POST['amount'] ?? 0);
$settleDate = $_POST['settle_date'] ?? date('Y-m-d');
$notes = trim($_POST['notes'] ?? '');
$employeeId = (int)($_POST['employee_id'] ?? 0);
$return = trim($_POST['return'] ?? '');
// How it was paid: from salary, or directly by cash, bank transfer or cheque.
// From salary is kept as method 'payroll'; a direct payment as 'cash', its note starting with the form when not cash.
$modes = ['salary' => 'From salary'] + hr_settle_modes();
$paidBy = (string)($_POST['paid_by'] ?? 'cash');
if (!isset($modes[$paidBy])) {
    $paidBy = 'cash';
}
$fromSalary = $paidBy === 'salary';
$method = $fromSalary ? 'payroll' : 'cash';
if ($fromSalary) {
    $note = $notes !== '' ? $notes : 'Taken from salary (recorded by HR)';
} elseif ($paidBy === 'cash') {
    $note = $notes !== '' ? $notes : 'Cash settlement';
} else {
    $note = mb_substr($modes[$paidBy] . ($notes !== '' ? ' · ' . $notes : ''), 0, 255);
}

$uid = $_SESSION['user']['id'] ?? null;

$msg = '';
$err = '';
try {
    $conn->beginTransaction();
    if ($type === 'deduction') {
        hr_deduction_record_settlement($conn, $id, $amount, $method, $settleDate, $uid ? (int)$uid : null, null, null, $note);
        $msg = ($fromSalary ? 'Payment from salary' : $modes[$paidBy] . ' payment') . ' recorded for the deduction.';
    } else {
        $settlementId = hr_loan_record_settlement($conn, $id, $amount, $method, $settleDate, $uid ? (int)$uid : null, null, null, $note);
        $msg = ($fromSalary ? 'Repayment from salary' : $modes[$paidBy] . ' repayment') . ' recorded. Outstanding balance reduced.';
        // The single-repayment receipt is for money the employee handed over, not for salary.
        if ($settlementId > 0 && !$fromSalary) {
            $_SESSION['loan_cash_receipt_id'] = $settlementId;
            // The Loan Tracker reads how a staff loan repayment was paid from here.
            if ($paidBy !== 'cash') {
                try {
                    if ($conn->query("SHOW TABLES LIKE 'lt_repayment_files'")->fetchColumn()) {
                        $conn->prepare("INSERT INTO lt_repayment_files (settlement_id, paid_by, created_by) VALUES (?,?,?)")
                            ->execute([$settlementId, $paidBy, $uid ? (int)$uid : null]);
                    }
                } catch (Throwable $ignored) {
                    // The repayment itself stands; the note already says how it was paid.
                }
            }
        }
    }
    $conn->commit();
    $_SESSION['cash_advance_msg'] = $msg;
    $_SESSION['deduction_msg'] = $msg;
    $_SESSION['ok'] = $msg;
} catch (Throwable $e) {
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }
    $err = $e->getMessage();
    $_SESSION['cash_advance_err'] = $err;
    $_SESSION['deduction_msg'] = $err;
    $_SESSION['err'] = $err;
}

// Allow return to cash_advances list (with optional query) or employee profile.
if ($return !== '') {
    $safeReturn = $return;
    if (str_starts_with($return, 'employee_view') || str_starts_with($return, 'cash_advances') || str_starts_with($return, 'payroll_run_build')) {
        header('Location: ' . $safeReturn);
        exit;
    }
}
if ($employeeId > 0 && $err === '') {
    $hash = ($type === 'deduction') ? '#tab-deduct' : '#tab-cashadv';
    header('Location: employee_view.php?id=' . $employeeId . $hash);
    exit;
}
header('Location: cash_advances.php');
exit;

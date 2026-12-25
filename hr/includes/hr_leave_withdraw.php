<?php
/**
 * "Leave not taken": an approved leave the employee did not take is cancelled and the days go back to the balance.
 * Attendance and payroll read approved leave only, so a cancelled one stops counting there too.
 */
require_once __DIR__ . '/hr_comp_off.php';

/**
 * Cancels one approved leave request of an employee and puts its days back on the leave balance.
 * Call inside a transaction. Throws when the request is not an approved leave of this employee.
 *
 * @return array<string,mixed> the request as it was (with type_name, full_name, employee_code)
 */
function hr_leave_withdraw(PDO $conn, int $requestId, int $employeeId, ?int $userId): array
{
    $q = $conn->prepare("
        SELECT lr.*, e.full_name, e.employee_code, lt.name AS type_name
        FROM leave_requests lr
        JOIN employees e ON e.id = lr.employee_id
        JOIN leave_types lt ON lt.id = lr.leave_type_id
        WHERE lr.id = ? AND lr.employee_id = ? FOR UPDATE
    ");
    $q->execute([$requestId, $employeeId]);
    $req = $q->fetch(PDO::FETCH_ASSOC);
    if (!$req) {
        throw new Exception('Request not found.');
    }
    if ($req['status'] !== 'approved') {
        throw new Exception('Only an approved leave can be marked as not taken.');
    }

    $days = round((float)$req['days'], 2);
    $typeId = (int)$req['leave_type_id'];
    $conn->prepare("UPDATE leave_requests SET status = 'cancelled', approver_id = ?, decided_at = NOW() WHERE id = ? AND status = 'approved'")
        ->execute([$userId, $requestId]);

    if ($days > 0) {
        if ($typeId === hr_comp_off_type_id($conn)) {
            // Comp off was taken from the oldest years first: give it back the same way, oldest first.
            $st = $conn->prepare("SELECT year, taken FROM leave_balances WHERE employee_id = ? AND leave_type_id = ? AND taken > 0 ORDER BY year");
            $st->execute([$employeeId, $typeId]);
            $upd = $conn->prepare("UPDATE leave_balances SET taken = taken - ?, closing = (opening + accrued + carried) - taken
                                   WHERE employee_id = ? AND leave_type_id = ? AND year = ?");
            $left = $days;
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) {
                if ($left <= 0) {
                    break;
                }
                $give = min($left, (float)$b['taken']);
                $upd->execute([$give, $employeeId, $typeId, (int)$b['year']]);
                $left = round($left - $give, 2);
            }
        } else {
            // Taken off the year the leave starts, when it was approved.
            $conn->prepare("UPDATE leave_balances SET taken = GREATEST(0, taken - ?), closing = (opening + accrued + carried) - taken
                            WHERE employee_id = ? AND leave_type_id = ? AND year = ?")
                ->execute([$days, $employeeId, $typeId, (int)date('Y', strtotime((string)$req['date_from']))]);
        }
    }
    return $req;
}

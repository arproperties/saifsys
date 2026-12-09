<?php
/**
 * Early check-out: the part of a bill that is for nights after the guest left and is still unpaid.
 *
 * The booking page used to ask for it as "Overdue". It is not a late payment: the office has to
 * decide whether those nights are cancelled (credit note) or kept as a charge. Until then the
 * amount is shown on its own and left out of "Due now".
 *
 * Nothing here changes the rule for money already received: paid nights are not refunded.
 */

require_once __DIR__ . '/ars_booking_balance.php';

function ars_early_unused_ensure_schema(PDO $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $columns = [
        'early_unused_decision' => 'VARCHAR(20) NULL DEFAULT NULL',
        'early_unused_amount' => 'DECIMAL(12,2) NULL DEFAULT NULL',
        'early_unused_decided_by' => 'INT NULL DEFAULT NULL',
        'early_unused_decided_at' => 'DATETIME NULL DEFAULT NULL',
    ];
    foreach ($columns as $column => $definition) {
        try {
            $stmt = $conn->query('SHOW COLUMNS FROM `ars_bookings` LIKE ' . $conn->quote($column));
            if (!$stmt || !$stmt->fetch(PDO::FETCH_ASSOC)) {
                $conn->exec("ALTER TABLE `ars_bookings` ADD COLUMN `$column` $definition");
            }
        } catch (Throwable $e) {
            error_log("ARS early check-out schema failed for ars_bookings.$column: " . $e->getMessage());
        }
    }
}

function ars_early_unused_days(string $from, string $to): int
{
    return (int)round((strtotime($to) - strtotime($from)) / 86400);
}

/**
 * What is unpaid for nights after an early check-out.
 *
 * Per invoice: its total spread evenly over its nights, the share of the nights after the guest
 * left, and never more than what is still open on it. The sum never exceeds the booking's open
 * balance, so a credit note already raised for those nights brings it down.
 *
 * "pending" is what still waits for a decision; it is 0 once the office decided.
 *
 * @return array{applies:bool,left_on:?string,amount:float,pending:float,decision:?string,
 *               decided_amount:float,decided_at:?string,decided_by:?string,parts:list<array>}
 */
function ars_early_unused(PDO $conn, int $companyId, array $booking): array
{
    $none = ['applies' => false, 'left_on' => null, 'amount' => 0.0, 'pending' => 0.0, 'decision' => null,
        'decided_amount' => 0.0, 'decided_at' => null, 'decided_by' => null, 'parts' => []];
    $bookingId = (int)($booking['id'] ?? 0);
    $left = substr((string)($booking['actual_check_out'] ?? ''), 0, 10);
    $checkIn = substr((string)($booking['check_in'] ?? ''), 0, 10);
    $checkOut = substr((string)($booking['check_out'] ?? ''), 0, 10);
    if ($bookingId <= 0 || empty($booking['is_early_checkout']) || $left === '' || $checkOut === '' || $left >= $checkOut
        || in_array((string)($booking['status'] ?? ''), ['cancelled', 'expired'], true)) {
        return $none;
    }
    ars_early_unused_ensure_schema($conn);
    if (function_exists('ars_ensure_extension_log_table')) {
        ars_ensure_extension_log_table($conn);
    }
    $out = $none;
    $out['applies'] = true;
    $out['left_on'] = $left;
    try {
        $st = $conn->prepare("
            SELECT b.early_unused_decision, b.early_unused_amount, b.early_unused_decided_at,
                   COALESCE(NULLIF(u.fullname, ''), u.username) AS decided_by
            FROM ars_bookings b
            LEFT JOIN user u ON u.id = b.early_unused_decided_by
            WHERE b.id = ? AND b.company_id = ?
        ");
        $st->execute([$bookingId, $companyId]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $decision = (string)($row['early_unused_decision'] ?? '');
        if (in_array($decision, ['keep', 'cancelled'], true)) {
            $out['decision'] = $decision;
            $out['decided_amount'] = round((float)($row['early_unused_amount'] ?? 0), 2);
            $out['decided_at'] = $row['early_unused_decided_at'] ?? null;
            $out['decided_by'] = $row['decided_by'] ?? null;
        }

        $st = $conn->prepare("
            SELECT d.id, d.document_type, d.document_number, d.status, d.total_amount, d.balance_due,
                   l.id AS log_id, l.extended_from, l.extended_to, e.prior_check_out, e.new_check_out
            FROM ars_financial_documents d
            LEFT JOIN ars_booking_extension_log l ON l.document_id = d.id AND l.booking_id = d.booking_id
            LEFT JOIN ars_extension_documents e ON e.document_id = d.id
            WHERE d.booking_id = ? AND d.company_id = ? AND d.status NOT IN ('draft', 'voided', 'reversed')
            ORDER BY d.id
        ");
        $st->execute([$bookingId, $companyId]);
        $docs = $st->fetchAll(PDO::FETCH_ASSOC);

        $st = $conn->prepare('SELECT MIN(extended_from) FROM ars_booking_extension_log WHERE booking_id = ? AND company_id = ?');
        $st->execute([$bookingId, $companyId]);
        $originalEnd = substr((string)($st->fetchColumn() ?: $checkOut), 0, 10);
    } catch (Throwable $e) {
        error_log('ARS early check-out unused: ' . $e->getMessage());
        return $out;
    }

    $parts = [];
    foreach ($docs as $d) {
        $type = (string)$d['document_type'];
        if ($type === 'extension_invoice') {
            $from = substr((string)($d['extended_from'] ?: $d['prior_check_out']), 0, 10);
            $to = substr((string)($d['extended_to'] ?: $d['new_check_out']), 0, 10);
        } elseif ($type === 'original_invoice') {
            $from = $checkIn;
            $to = $originalEnd;
        } else {
            continue;
        }
        $balance = round((float)$d['balance_due'], 2);
        if ($from === '' || $to === '' || $to <= $from || $to <= $left || $balance < 0.01) {
            continue;
        }
        $nights = ars_early_unused_days($from, $to);
        $unusedNights = ars_early_unused_days(max($from, $left), $to);
        $amount = min($balance, round((float)$d['total_amount'] * $unusedNights / $nights, 2));
        if ($amount < 0.01) {
            continue;
        }
        $parts[] = [
            'document_id' => (int)$d['id'],
            'document_number' => (string)$d['document_number'],
            'type' => $type,
            'log_id' => $d['log_id'] !== null ? (int)$d['log_id'] : null,
            'from' => $from,
            'to' => $to,
            'nights' => $nights,
            'unused_nights' => $unusedNights,
            'amount' => $amount,
        ];
    }

    // Never more than the booking still owes: the latest periods keep their share first.
    $room = max(0.0, (float)ars_booking_docs_rollup($docs)['open_balance']);
    $total = 0.0;
    for ($i = count($parts) - 1; $i >= 0; $i--) {
        $parts[$i]['amount'] = round(min($parts[$i]['amount'], $room), 2);
        $room = round($room - $parts[$i]['amount'], 2);
        $total += $parts[$i]['amount'];
    }
    $out['parts'] = array_values(array_filter($parts, static fn(array $p): bool => $p['amount'] >= 0.01));
    $out['amount'] = round($total, 2);
    $out['pending'] = $out['decision'] === null ? $out['amount'] : 0.0;
    return $out;
}

/**
 * The monthly plan with the unused amount taken out: the last unpaid months it covers are marked
 * "after_checkout" and no longer count as due or overdue.
 */
function ars_early_unused_plan(array $schedule, float $unused): array
{
    $left = round($unused, 2);
    for ($i = count($schedule['instalments']) - 1; $i >= 0 && $left > 0.009; $i--) {
        $inst = $schedule['instalments'][$i];
        $unpaid = round((float)($inst['unpaid'] ?? 0), 2);
        if (($inst['state'] ?? '') === 'paid' || $unpaid < 0.01) {
            continue;
        }
        if ($unpaid > $left + 0.009) {
            break;
        }
        $schedule['instalments'][$i]['state'] = 'after_checkout';
        $left = round($left - $unpaid, 2);
    }
    $dueNow = 0.0;
    $overdue = 0.0;
    $nextDate = null;
    $nextAmount = 0.0;
    foreach ($schedule['instalments'] as $inst) {
        if ($inst['state'] === 'overdue') {
            $overdue += $inst['unpaid'];
            $dueNow += $inst['unpaid'];
        } elseif ($inst['state'] === 'due') {
            $dueNow += $inst['unpaid'];
        } elseif ($inst['state'] === 'upcoming' && $nextDate === null) {
            $nextDate = $inst['due_date'];
            $nextAmount = $inst['unpaid'];
        }
    }
    $schedule['due_now'] = round($dueNow, 2);
    $schedule['overdue'] = round($overdue, 2);
    $schedule['next_due_date'] = $nextDate;
    $schedule['next_due_amount'] = round($nextAmount, 2);
    return $schedule;
}

/**
 * After the unused nights are cancelled the bill is smaller, so the monthly plan has to shrink
 * with it. A month the office fixed by hand keeps its amount otherwise, and the plan would add up
 * to more than the bill and show a month as overdue that nobody owes. From the last month back,
 * the cancelled amount is taken off the fixed months: one it covers whole goes back to being
 * worked out (and so drops off the plan), one it covers in part is lowered.
 *
 * @return int how many fixed months were changed
 */
function ars_early_unused_trim_plan(PDO $conn, int $companyId, array $booking, float $credited, int $userId): int
{
    require_once __DIR__ . '/ars_payment_plan.php';
    $bookingId = (int)$booking['id'];
    $plan = ars_payment_plan_get($conn, $companyId, $bookingId);
    $overrides = $plan ? ars_payment_plan_overrides($conn, $companyId, $bookingId) : [];
    $monthly = round((float)($plan['monthly_amount'] ?? 0), 2);
    if (!$overrides || $monthly <= 0) {
        return 0;
    }
    $dates = ars_payment_plan_due_dates((string)($booking['check_in'] ?? ''), (string)($booking['check_out'] ?? ''));
    $left = round($credited, 2);
    $changed = 0;
    for ($i = max(count($dates) - 1, max(array_keys($overrides))); $i >= 0 && $left > 0.009; $i--) {
        $ov = $overrides[$i] ?? null;
        if ($ov === null || $ov['amount'] === null) {
            // A month that is worked out shrinks by itself
            $left = round($left - $monthly, 2);
            continue;
        }
        $amount = round((float)$ov['amount'], 2);
        if ($amount <= $left + 0.009) {
            ars_payment_plan_instalment_save($conn, $companyId, $bookingId, $i, null, null, null, $userId);
            $left = round($left - $amount, 2);
        } else {
            ars_payment_plan_instalment_save($conn, $companyId, $bookingId, $i, $ov['due_date'], round($amount - $left, 2), $ov['status'], $userId);
            $left = 0.0;
        }
        $changed++;
    }
    return $changed;
}

function ars_early_unused_set_decision(PDO $conn, int $companyId, int $bookingId, ?string $decision, float $amount, ?int $userId): void
{
    ars_early_unused_ensure_schema($conn);
    $conn->prepare("
        UPDATE ars_bookings
        SET early_unused_decision = ?, early_unused_amount = ?, early_unused_decided_by = ?, early_unused_decided_at = ?
        WHERE id = ? AND company_id = ?
    ")->execute([
        $decision,
        $decision === null ? null : round($amount, 2),
        $decision === null ? null : $userId,
        $decision === null ? null : date('Y-m-d H:i:s'),
        $bookingId, $companyId,
    ]);
}

/**
 * Cancel the unused amount with credit notes, one per bill it sits on. The caller owns the
 * transaction. An extension period's price comes down the way the Extend tab corrects a paid
 * period (credit note keyed "extfix:", mirror charge row, the period's amount); the original
 * stay's the way "update original stay" corrects it. The credit note is not tied to the invoice
 * while that is still owed, or the credit would count twice.
 *
 * @return array{success:bool,error?:string,amount?:float,documents?:list<string>}
 */
function ars_early_unused_cancel(PDO $conn, int $companyId, array $booking, array $unused, ?int $userId): array
{
    require_once __DIR__ . '/ars_accounting.php';
    require_once __DIR__ . '/ars_financial_adapter.php';
    require_once __DIR__ . '/ars_financial_adapter_phase2d.php';
    $bookingId = (int)$booking['id'];
    if (!ars_financial_adapter_enabled($conn, $companyId)) {
        return ['success' => false, 'error' => 'Financial adapter is disabled, so the credit note cannot be posted.'];
    }
    $leftLabel = date('d M Y', strtotime((string)$unused['left_on']));
    // The adapter takes the figure the booking's VAT mode works from: net when VAT is added on top.
    $exclusive = strtolower((string)($booking['vat_mode'] ?? 'exclusive')) === 'exclusive' && (float)($booking['vat_rate'] ?? 5) > 0;
    $docNumbers = [];
    $credited = 0.0;
    foreach ($unused['parts'] as $part) {
        $credit = $exclusive ? round($part['amount'] / (1 + (float)$booking['vat_rate'] / 100), 2) : round($part['amount'], 2);
        if ($credit < 0.01) {
            continue;
        }
        $split = ars_adapter_vat_split($credit, $booking);
        $why = 'unused nights after early check-out on ' . $leftLabel;
        $entry = null;
        if ($part['type'] === 'extension_invoice' && $part['log_id']) {
            $st = $conn->prepare('SELECT * FROM ars_booking_extension_log WHERE id = ? AND booking_id = ? AND company_id = ? FOR UPDATE');
            $st->execute([$part['log_id'], $bookingId, $companyId]);
            $entry = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($entry && $entry['amount'] === null) {
                $entry = null;
            }
        }
        if ($entry) {
            $old = round((float)$entry['amount'], 2);
            $new = round($old - $credit, 2);
            if ($new < 0.01) {
                return ['success' => false, 'error' => 'The period ' . date('d M Y', strtotime($part['from'])) . ' to ' . date('d M Y', strtotime($part['to']))
                    . ' is entirely after the check-out. Delete it on the Extend tab instead.'];
            }
            $desc = 'Extension ' . date('d M Y', strtotime($part['from'])) . ' to ' . date('d M Y', strtotime($part['to']))
                . ' (' . $part['document_number'] . ') price corrected: AED ' . number_format($old, 2) . ' → AED ' . number_format($new, 2) . ' — ' . $why;
            $key = 'extfix:' . (int)$entry['id'] . ':' . $old . ':' . $new . ':' . md5((string)microtime(true));
        } elseif ($part['type'] === 'original_invoice') {
            $invoiced = ars_original_stay_invoiced($conn, $companyId, $booking);
            $old = $invoiced ? round((float)$invoiced['amount'], 2) : 0.0;
            $new = round($old - $credit, 2);
            if (!$invoiced || $new < 0.01) {
                return ['success' => false, 'error' => 'The whole original stay is unused. Void or cancel the booking instead.'];
            }
            $desc = 'Original stay price corrected to AED ' . number_format($new, 2) . ' — ' . $why;
            $key = 'cn:' . $bookingId . ':orig:' . md5($new . ':' . microtime(true));
        } else {
            $desc = 'Credit for ' . $why . ' (' . $part['document_number'] . ')';
            $key = 'cn:' . $bookingId . ':early:' . $part['document_id'] . ':' . md5((string)microtime(true));
        }
        $r = ars_adapter_create_credit_note($conn, $booking, [
            'user_id' => $userId,
            'amount_net' => $credit,
            'description' => $desc,
            'to_guest_credit' => false,
            'parent_document_id' => null,
            'idempotency_key' => $key,
        ]);
        if (empty($r['success'])) {
            return ['success' => false, 'error' => 'Nothing was changed. ' . ($r['error'] ?? 'Credit note failed')];
        }
        if ($entry || $part['type'] === 'original_invoice') {
            // The mirror charge row, so the booking's own total comes down with the credit note.
            $conn->prepare("INSERT INTO ars_booking_charges
                (booking_id, charge_type, description, quantity, unit_price, total, charge_date, financial_document_id)
                VALUES (?, 'other', ?, 1, ?, ?, CURDATE(), ?)")
                ->execute([$bookingId, mb_substr($desc, 0, 255), -$split['net'], -$split['net'], $r['document_id'] ?? null]);
        }
        if ($entry) {
            $nights = max(1, (int)$entry['nights']);
            $conn->prepare('UPDATE ars_booking_extension_log SET rate_per_night = ?, amount = ? WHERE id = ? AND booking_id = ? AND company_id = ?')
                ->execute([round($new / $nights, 2), $new, (int)$entry['id'], $bookingId, $companyId]);
        } elseif ($part['type'] === 'original_invoice') {
            $nights = max(1, $part['nights']);
            $rate = round($new / $nights, 2);
            $conn->prepare('UPDATE ars_bookings SET nightly_rate = ?, rate_override = IF(rate_override IS NULL, NULL, ?), updated_at = NOW() WHERE id = ? AND company_id = ?')
                ->execute([$rate, $rate, $bookingId, $companyId]);
        }
        $docNumbers[] = (string)($r['document_number'] ?? '');
        $credited += $split['total'];
    }
    if (!$docNumbers) {
        return ['success' => false, 'error' => 'Nothing is waiting for a decision on this booking.'];
    }
    ars_early_unused_set_decision($conn, $companyId, $bookingId, 'cancelled', $credited, $userId);
    return ['success' => true, 'amount' => round($credited, 2), 'documents' => array_values(array_filter($docNumbers))];
}

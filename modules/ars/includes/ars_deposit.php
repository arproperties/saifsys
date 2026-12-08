<?php
/**
 * ARS short-term booking security deposit helpers.
 */

declare(strict_types=1);

require_once __DIR__ . '/ars_accounting.php';
require_once __DIR__ . '/ars_guest_notifications.php';

function ars_deposit_ensure_schema(PDO $conn): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    ars_deposit_add_column($conn, 'ars_bookings', 'deposit_payment_method', "VARCHAR(30) DEFAULT NULL");
    ars_deposit_add_column($conn, 'ars_bookings', 'deposit_stripe_payment_id', 'INT(11) DEFAULT NULL');
    ars_deposit_add_column($conn, 'ars_bookings', 'deposit_cash_requested', 'TINYINT(1) NOT NULL DEFAULT 0');
    ars_deposit_add_column($conn, 'ars_bookings', 'deposit_forfeited_amount', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00');
    ars_deposit_add_column($conn, 'ars_bookings', 'deposit_settlement_journal_id', 'INT NULL DEFAULT NULL');
    // A deposit carried over between back-to-back bookings of one stay: where it came from / went to
    ars_deposit_add_column($conn, 'ars_bookings', 'deposit_carried_from_booking_id', 'INT NULL DEFAULT NULL');
    ars_deposit_add_column($conn, 'ars_bookings', 'deposit_carried_to_booking_id', 'INT NULL DEFAULT NULL');
    // A deposit recorded twice in one stay and marked as the duplicate: the booking that keeps the real one, and what was removed
    ars_deposit_add_column($conn, 'ars_bookings', 'deposit_duplicate_of_booking_id', 'INT NULL DEFAULT NULL');
    ars_deposit_add_column($conn, 'ars_bookings', 'deposit_duplicate_note', 'VARCHAR(500) NULL DEFAULT NULL');

    try {
        $conn->exec("
            ALTER TABLE ars_bookings
            MODIFY deposit_status ENUM('none','pending','received','partially_refunded','refunded','forfeited')
            NOT NULL DEFAULT 'none'
        ");
    } catch (Throwable $e) {
        error_log('ARS deposit_status enum: ' . $e->getMessage());
    }

    try {
        $conn->exec("
            ALTER TABLE ars_booking_payments
            MODIFY payment_type ENUM('manual','full','deposit','balance','partial','security_deposit')
            NOT NULL DEFAULT 'manual'
        ");
    } catch (Throwable $e) {
        error_log('ARS security_deposit payment_type enum: ' . $e->getMessage());
    }
}

function ars_deposit_add_column(PDO $conn, string $table, string $column, string $definition): void {
    try {
        $stmt = $conn->query("SHOW COLUMNS FROM `$table` LIKE " . $conn->quote($column));
        if (!$stmt || !$stmt->fetch(PDO::FETCH_ASSOC)) {
            $conn->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
        }
    } catch (Throwable $e) {
        error_log("ARS deposit schema failed for $table.$column: " . $e->getMessage());
    }
}

/** SQL fragment: exclude security-deposit Stripe rows from room balance totals. */
function ars_payment_room_balance_sql_filter(string $alias = 'p'): string {
    $col = $alias !== '' ? "{$alias}.payment_type" : 'payment_type';
    return " AND COALESCE({$col}, 'manual') != 'security_deposit' ";
}

/**
 * Remaining held liability (not yet refunded or forfeited).
 *
 * @param array<string,mixed> $booking
 */
function ars_deposit_held_remaining(array $booking): float {
    $amount = round((float)($booking['deposit_amount'] ?? 0), 2);
    $refunded = round((float)($booking['deposit_refunded_amount'] ?? 0), 2);
    $forfeited = round((float)($booking['deposit_forfeited_amount'] ?? 0), 2);
    return round(max($amount - $refunded - $forfeited, 0), 2);
}

/**
 * Status after settlement amounts are updated.
 */
function ars_deposit_status_after_settlement(float $depositAmount, float $refunded, float $forfeited): string {
    $remaining = round(max($depositAmount - $refunded - $forfeited, 0), 2);
    if ($remaining > 0.009) {
        return 'partially_refunded';
    }
    if ($forfeited > 0.009 && $refunded <= 0.009) {
        return 'forfeited';
    }
    return 'refunded';
}

/**
 * Allowed deduction types for BR-ARS-OPS-002 (no VAT).
 *
 * @return list<string>
 */
function ars_deposit_deduction_types(): array {
    return ['damage', 'lost_item', 'other'];
}

/**
 * Normalize and validate deduction rows from operator input.
 *
 * @param mixed $raw
 * @return array{ok:bool,deductions:list<array{type:string,amount:float,note:string}>,error:?string,total:float}
 */
function ars_deposit_normalize_deductions($raw): array {
    if ($raw === null || $raw === '' || $raw === []) {
        return ['ok' => true, 'deductions' => [], 'error' => null, 'total' => 0.0];
    }
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'deductions' => [], 'error' => 'Invalid deductions payload.', 'total' => 0.0];
        }
        $raw = $decoded;
    }
    if (!is_array($raw)) {
        return ['ok' => false, 'deductions' => [], 'error' => 'Invalid deductions payload.', 'total' => 0.0];
    }

    $allowed = ars_deposit_deduction_types();
    $out = [];
    $total = 0.0;
    foreach ($raw as $row) {
        if (!is_array($row)) {
            continue;
        }
        $type = strtolower(trim((string)($row['type'] ?? '')));
        $amount = round((float)($row['amount'] ?? 0), 2);
        $note = trim((string)($row['note'] ?? ''));
        if ($amount <= 0) {
            continue;
        }
        if (!in_array($type, $allowed, true)) {
            return ['ok' => false, 'deductions' => [], 'error' => 'Invalid deduction type: ' . $type, 'total' => 0.0];
        }
        if ($note === '') {
            return ['ok' => false, 'deductions' => [], 'error' => 'Each deduction requires a note.', 'total' => 0.0];
        }
        $out[] = ['type' => $type, 'amount' => $amount, 'note' => $note];
        $total += $amount;
    }
    return ['ok' => true, 'deductions' => $out, 'error' => null, 'total' => round($total, 2)];
}

function ars_booking_security_deposit_payload(array $booking, array $settings = []): array {
    $amount = round((float)($booking['deposit_amount'] ?? 0), 2);
    $status = (string)($booking['deposit_status'] ?? 'none');
    $refunded = round((float)($booking['deposit_refunded_amount'] ?? 0), 2);
    $forfeited = round((float)($booking['deposit_forfeited_amount'] ?? 0), 2);
    $refundable = ars_deposit_held_remaining($booking);
    $currency = (string)($settings['currency'] ?? 'AED');
    $stripeOn = !empty($settings['stripe_enabled']);

    $canPayOnline = $stripeOn
        && $amount > 0
        && $status === 'pending'
        && empty($booking['deposit_cash_requested']);

    $canChooseCash = $amount > 0 && $status === 'pending' && empty($booking['deposit_cash_requested']);

    return [
        'amount' => number_format($amount, 2, '.', ''),
        'status' => $status,
        'payment_method' => $booking['deposit_payment_method'] !== null
            ? (string)$booking['deposit_payment_method']
            : null,
        'cash_requested' => !empty($booking['deposit_cash_requested']),
        'received_date' => $booking['deposit_received_date'] !== null
            ? (string)$booking['deposit_received_date']
            : null,
        'refunded_amount' => number_format($refunded, 2, '.', ''),
        'forfeited_amount' => number_format($forfeited, 2, '.', ''),
        'refundable_amount' => number_format($refundable, 2, '.', ''),
        'held_remaining' => number_format($refundable, 2, '.', ''),
        'refunded_date' => $booking['deposit_refunded_date'] !== null
            ? (string)$booking['deposit_refunded_date']
            : null,
        'currency' => $currency,
        'can_pay_online' => $canPayOnline,
        'can_choose_cash' => $canChooseCash,
        'is_due' => $amount > 0 && $status === 'pending',
        'is_received' => in_array($status, ['received', 'partially_refunded'], true),
        'is_fully_refunded' => $status === 'refunded',
        'is_forfeited' => $status === 'forfeited',
    ];
}

/**
 * Mark security deposit as received (cash, card at desk, or Stripe).
 *
 * @param array<string,mixed> $booking
 */
function ars_booking_mark_deposit_received(
    PDO $conn,
    array $booking,
    float $amount,
    string $method,
    ?int $userId = null,
    ?int $stripePaymentId = null,
    ?string $receiptAccountCode = null
): void {
    ars_deposit_ensure_schema($conn);
    ars_ensure_receipt_account_columns($conn);

    $bookingId = (int)$booking['id'];
    $expected = round((float)($booking['deposit_amount'] ?? 0), 2);
    if ($expected <= 0) {
        throw new RuntimeException('No security deposit is set on this booking.');
    }
    if ((string)($booking['deposit_status'] ?? 'none') !== 'pending') {
        throw new RuntimeException('Security deposit is not awaiting payment.');
    }

    $amount = round($amount, 2);
    if ($amount <= 0 || $amount > $expected + 0.01) {
        throw new RuntimeException('Invalid deposit amount.');
    }

    $journalResult = ars_post_deposit_received($conn, $booking, $amount, $method, $userId, $receiptAccountCode);
    if (empty($journalResult['success'])) {
        throw new RuntimeException($journalResult['error'] ?? 'Deposit journal failed.');
    }

    $conn->prepare("
        UPDATE ars_bookings SET
            deposit_status = 'received',
            deposit_received_date = CURDATE(),
            deposit_payment_method = ?,
            deposit_stripe_payment_id = ?,
            deposit_cash_requested = 0,
            updated_at = NOW()
        WHERE id = ?
    ")->execute([
        $method,
        $stripePaymentId > 0 ? $stripePaymentId : null,
        $bookingId,
    ]);

    ars_guest_notification_create($conn, [
        'company_id' => (int)$booking['company_id'],
        'guest_id' => (int)$booking['guest_id'],
        'booking_id' => $bookingId,
        'event_type' => 'deposit_received',
        'title' => 'Security deposit received',
        'message' => 'We recorded your security deposit of '
            . number_format($amount, 2) . ' for booking '
            . (string)($booking['booking_number'] ?? ('#' . $bookingId)) . '.',
        'cta_route' => '/guest/bookings/' . $bookingId,
    ]);
}

/**
 * @param array<string,mixed> $booking
 */
function ars_booking_request_deposit_cash(PDO $conn, array $booking): void {
    ars_deposit_ensure_schema($conn);
    $amount = (float)($booking['deposit_amount'] ?? 0);
    if ($amount <= 0) {
        throw new RuntimeException('No security deposit is required for this booking.');
    }
    if ((string)($booking['deposit_status'] ?? 'none') !== 'pending') {
        throw new RuntimeException('Security deposit is not due.');
    }

    $conn->prepare("
        UPDATE ars_bookings SET deposit_cash_requested = 1, deposit_payment_method = 'cash', updated_at = NOW()
        WHERE id = ?
    ")->execute([(int)$booking['id']]);

    try {
        ars_guest_notification_create($conn, [
            'company_id' => (int)$booking['company_id'],
            'guest_id' => (int)$booking['guest_id'],
            'booking_id' => (int)$booking['id'],
            'event_type' => 'deposit_cash_selected',
            'title' => 'Cash deposit noted',
            'message' => 'You chose to pay the security deposit in cash. Our team will confirm when received.',
            'cta_route' => '/guest/bookings/' . (int)$booking['id'],
        ]);
    } catch (Throwable $e) {
        error_log('ARS deposit cash notification failed: ' . $e->getMessage());
    }
}

/**
 * @param array<string,mixed> $booking
 */
function ars_booking_set_security_deposit_amount(PDO $conn, array $booking, float $amount): void {
    ars_deposit_ensure_schema($conn);
    $bookingId = (int)$booking['id'];
    $status = (string)($booking['deposit_status'] ?? 'none');

    if ($amount > 0 && !in_array($status, ['none', 'pending'], true)) {
        throw new RuntimeException('Cannot change deposit amount after it has been received.');
    }

    if ($amount <= 0) {
        if (!in_array($status, ['none', 'pending'], true)) {
            throw new RuntimeException('Cannot remove deposit after it has been received.');
        }
        $conn->prepare("
            UPDATE ars_bookings SET
                deposit_amount = 0,
                deposit_status = 'none',
                deposit_cash_requested = 0,
                deposit_payment_method = NULL,
                deposit_carried_from_booking_id = NULL,
                updated_at = NOW()
            WHERE id = ?
        ")->execute([$bookingId]);
        // A removed deposit is no longer "carried over" from the earlier booking of the stay
        $conn->prepare("UPDATE ars_bookings SET deposit_carried_to_booking_id = NULL WHERE deposit_carried_to_booking_id = ? AND company_id = ?")
            ->execute([$bookingId, (int)($booking['company_id'] ?? 0)]);
        return;
    }

    $conn->prepare("
        UPDATE ars_bookings SET
            deposit_amount = ?,
            deposit_status = 'pending',
            deposit_cash_requested = 0,
            deposit_payment_method = NULL,
            deposit_duplicate_of_booking_id = NULL,
            deposit_duplicate_note = NULL,
            updated_at = NOW()
        WHERE id = ?
    ")->execute([round($amount, 2), $bookingId]);

    $stmt = $conn->prepare('SELECT * FROM ars_bookings WHERE id = ? LIMIT 1');
    $stmt->execute([$bookingId]);
    $fresh = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($fresh) {
        ars_guest_notification_create($conn, [
            'company_id' => (int)$fresh['company_id'],
            'guest_id' => (int)$fresh['guest_id'],
            'booking_id' => $bookingId,
            'event_type' => 'deposit_required',
            'title' => 'Security deposit required',
            'message' => 'A security deposit of AED ' . number_format($amount, 2)
                . ' is required for booking ' . (string)($fresh['booking_number'] ?? '') . '.',
            'cta_route' => '/guest/bookings/' . $bookingId,
        ]);
    }
}

/* ---------- carry a deposit over to the next booking of the same stay ---------- */

/** A stay that continues in a new booking may start up to this many days after the earlier one ended. */
const ARS_DEPOSIT_CARRY_GAP_DAYS = 3;

/**
 * The booking this one continues: same guest, same unit, ended on this check-in or up
 * to ARS_DEPOSIT_CARRY_GAP_DAYS before it. Null when this booking starts a stay.
 *
 * @param array<string,mixed> $booking
 * @return array<string,mixed>|null
 */
function ars_deposit_previous_booking(PDO $conn, array $booking): ?array {
    $checkIn = (string)($booking['check_in'] ?? '');
    if ($checkIn === '' || (int)($booking['guest_id'] ?? 0) <= 0 || (int)($booking['unit_id'] ?? 0) <= 0) {
        return null;
    }
    $from = date('Y-m-d', strtotime($checkIn . ' -' . ARS_DEPOSIT_CARRY_GAP_DAYS . ' days'));
    $st = $conn->prepare("
        SELECT * FROM ars_bookings
        WHERE company_id = ? AND guest_id = ? AND unit_id = ? AND id <> ?
          AND status NOT IN ('cancelled','expired')
          AND check_in < ?
          AND (check_out BETWEEN ? AND ? OR actual_check_out BETWEEN ? AND ?)
        ORDER BY check_in DESC, id DESC
        LIMIT 1
    ");
    $st->execute([
        (int)$booking['company_id'], (int)$booking['guest_id'], (int)$booking['unit_id'], (int)$booking['id'],
        $checkIn, $from, $checkIn, $from, $checkIn,
    ]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * A deposit that can move as it is: asked for and not received yet, or received and
 * still held in full. Returns what stands in the way, or null when it can.
 *
 * @param array<string,mixed> $b
 */
function ars_deposit_carry_state_block(array $b): ?string {
    $status = (string)($b['deposit_status'] ?? 'none');
    if (round((float)($b['deposit_amount'] ?? 0), 2) <= 0 || $status === 'none') {
        return 'There is no deposit on ' . ($b['booking_number'] ?? 'that booking') . '.';
    }
    if (!in_array($status, ['pending', 'received'], true)) {
        return 'The deposit on ' . ($b['booking_number'] ?? 'that booking') . ' is already ' . str_replace('_', ' ', $status) . '.';
    }
    if ((float)($b['deposit_refunded_amount'] ?? 0) > 0.009 || (float)($b['deposit_forfeited_amount'] ?? 0) > 0.009) {
        return 'Part of the deposit on ' . ($b['booking_number'] ?? 'that booking') . ' is already refunded or deducted.';
    }
    if ($status === 'received' && !empty($b['deposit_stripe_payment_id'])) {
        return 'The deposit on ' . ($b['booking_number'] ?? 'that booking') . ' was paid online (Stripe) and stays with that booking.';
    }
    return null;
}

/**
 * The nearest earlier booking of the same stay whose deposit can be carried to this
 * booking, or null. Follows the chain back, so a deposit on the first of three
 * back-to-back bookings is found from the third.
 *
 * @param array<string,mixed> $booking
 * @return array<string,mixed>|null
 */
function ars_deposit_carry_source(PDO $conn, array $booking): ?array {
    if (!in_array((string)($booking['deposit_status'] ?? 'none'), ['none', 'pending'], true)
        || in_array((string)($booking['status'] ?? ''), ['cancelled', 'expired'], true)) {
        return null;
    }
    $cur = $booking;
    $seen = [(int)$booking['id'] => true];
    for ($i = 0; $i < 12; $i++) {
        $prev = ars_deposit_previous_booking($conn, $cur);
        if (!$prev || isset($seen[(int)$prev['id']])) {
            return null;
        }
        if (ars_deposit_carry_state_block($prev) === null) {
            return $prev;
        }
        $seen[(int)$prev['id']] = true;
        $cur = $prev;
    }
    return null;
}

/**
 * Live deposit ledger rows (received / refund / forfeit) of a booking; empty before the
 * ledger existed. A cancelled receipt (status 'reversed', e.g. a duplicate) is history:
 * it stays on its booking and does not stand in the way of a later deposit.
 */
function ars_deposit_ledger_rows(PDO $conn, int $companyId, int $bookingId): array {
    try {
        $chk = $conn->query("SHOW TABLES LIKE 'ars_security_deposits'");
        if (!$chk || !$chk->fetchColumn()) {
            return [];
        }
        $st = $conn->prepare("SELECT * FROM ars_security_deposits WHERE company_id = ? AND booking_id = ? AND status <> 'reversed' ORDER BY id");
        $st->execute([$companyId, $bookingId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Move a deposit as it stands from one booking to another: the amount, its state,
 * the received date and method, and the link to its receipt journal. No money is
 * posted: the amount stays on the security deposit account, only the booking that
 * holds it changes. Runs inside the caller's transaction.
 *
 * @param array<string,mixed> $from
 * @param array<string,mixed> $to
 */
function ars_deposit_move(PDO $conn, array $from, array $to, string $note): void {
    $companyId = (int)$from['company_id'];
    $fromId = (int)$from['id'];
    $toId = (int)$to['id'];
    if ((string)$from['deposit_status'] === 'received') {
        // The receipt entry follows the deposit; its key is rewritten so the earlier
        // booking can take a new deposit later and this one cannot be received twice
        $conn->prepare("
            UPDATE ars_security_deposits
            SET booking_id = ?,
                idempotency_key = CASE WHEN idempotency_key = ? THEN ? ELSE idempotency_key END,
                notes = CONCAT_WS('\n', NULLIF(notes, ''), ?)
            WHERE company_id = ? AND booking_id = ? AND status <> 'reversed'
        ")->execute([$toId, 'deposit:received:' . $fromId, 'deposit:received:' . $toId, $note, $companyId, $fromId]);
    }
    $conn->prepare("
        UPDATE ars_bookings SET
            deposit_amount = ?, deposit_status = ?, deposit_received_date = ?, deposit_payment_method = ?,
            deposit_journal_id = ?, deposit_cash_requested = ?, deposit_refunded_amount = 0, deposit_forfeited_amount = 0,
            deposit_duplicate_of_booking_id = NULL, deposit_duplicate_note = NULL,
            updated_at = NOW()
        WHERE id = ? AND company_id = ?
    ")->execute([
        round((float)$from['deposit_amount'], 2), (string)$from['deposit_status'], $from['deposit_received_date'] ?: null,
        $from['deposit_payment_method'] ?: null, !empty($from['deposit_journal_id']) ? (int)$from['deposit_journal_id'] : null,
        (int)($from['deposit_cash_requested'] ?? 0), $toId, $companyId,
    ]);
    $conn->prepare("
        UPDATE ars_bookings SET
            deposit_amount = 0, deposit_status = 'none', deposit_received_date = NULL, deposit_payment_method = NULL,
            deposit_journal_id = NULL, deposit_cash_requested = 0, updated_at = NOW()
        WHERE id = ? AND company_id = ?
    ")->execute([$fromId, $companyId]);
}

/** Both bookings of a carry-over, locked and read again inside the transaction. */
function ars_deposit_lock_pair(PDO $conn, int $companyId, int $idA, int $idB): array {
    $out = [];
    $st = $conn->prepare("SELECT * FROM ars_bookings WHERE id = ? AND company_id = ? FOR UPDATE");
    foreach ([min($idA, $idB), max($idA, $idB)] as $id) {
        $st->execute([$id, $companyId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('Booking not found.');
        }
        $out[$id] = $row;
    }
    return [$out[$idA], $out[$idB]];
}

/**
 * Carry the deposit of an earlier booking of the same stay over to this booking.
 * Returns ['amount', 'status', 'from_number', 'to_number'].
 *
 * @param array<string,mixed> $booking the booking that takes the deposit
 */
function ars_deposit_carry_over(PDO $conn, array $booking, int $fromBookingId, ?int $userId): array {
    ars_deposit_ensure_schema($conn);
    $companyId = (int)$booking['company_id'];
    $toId = (int)$booking['id'];
    $ownTxn = !$conn->inTransaction();
    if ($ownTxn) {
        $conn->beginTransaction();
    }
    try {
        [$to, $from] = ars_deposit_lock_pair($conn, $companyId, $toId, $fromBookingId);
        $source = ars_deposit_carry_source($conn, $to);
        if (!$source || (int)$source['id'] !== (int)$from['id']) {
            throw new RuntimeException(
                !in_array((string)$to['deposit_status'], ['none', 'pending'], true)
                    ? 'This booking already has its own deposit ' . str_replace('_', ' ', (string)$to['deposit_status']) . '.'
                    : (($why = ars_deposit_carry_state_block($from)) !== null
                        ? $why . ' It cannot be carried over.'
                        : 'That booking is not the earlier part of this stay (same guest, same unit, back to back).')
            );
        }
        if (ars_deposit_ledger_rows($conn, $companyId, $toId)) {
            throw new RuntimeException('This booking already has deposit entries of its own, so a deposit cannot be carried onto it.');
        }
        foreach (ars_deposit_ledger_rows($conn, $companyId, (int)$from['id']) as $row) {
            if ($row['event_type'] !== 'received' || $row['status'] !== 'posted') {
                throw new RuntimeException('The deposit on ' . $from['booking_number'] . ' has refund or correction entries, so it cannot be carried over.');
            }
        }
        $amount = round((float)$from['deposit_amount'], 2);
        $status = (string)$from['deposit_status'];
        ars_deposit_move($conn, $from, $to, 'Carried over from ' . $from['booking_number'] . ' to ' . $to['booking_number'] . ' on ' . date('Y-m-d H:i'));
        $conn->prepare("UPDATE ars_bookings SET deposit_carried_from_booking_id = ? WHERE id = ? AND company_id = ?")->execute([(int)$from['id'], $toId, $companyId]);
        $conn->prepare("UPDATE ars_bookings SET deposit_carried_to_booking_id = ? WHERE id = ? AND company_id = ?")->execute([$toId, (int)$from['id'], $companyId]);
        if ($ownTxn) {
            $conn->commit();
        }
        return ['amount' => $amount, 'status' => $status, 'from_number' => (string)$from['booking_number'], 'to_number' => (string)$to['booking_number']];
    } catch (Throwable $e) {
        if ($ownTxn && $conn->inTransaction()) {
            $conn->rollBack();
        }
        throw $e;
    }
}

/**
 * The booking a carried-over deposit can go back to, or null: this booking still
 * holds it untouched and the earlier booking has no deposit of its own again.
 *
 * @param array<string,mixed> $booking
 * @return array<string,mixed>|null
 */
function ars_deposit_carry_undo_target(PDO $conn, array $booking): ?array {
    $fromId = (int)($booking['deposit_carried_from_booking_id'] ?? 0);
    if ($fromId <= 0 || ars_deposit_carry_state_block($booking) !== null) {
        return null;
    }
    $st = $conn->prepare("SELECT * FROM ars_bookings WHERE id = ? AND company_id = ?");
    $st->execute([$fromId, (int)$booking['company_id']]);
    $prev = $st->fetch(PDO::FETCH_ASSOC);
    if (!$prev || (string)$prev['deposit_status'] !== 'none' || (int)($prev['deposit_carried_to_booking_id'] ?? 0) !== (int)$booking['id']) {
        return null;
    }
    return $prev;
}

/**
 * Put a carried-over deposit back on the booking it came from.
 * Returns ['amount', 'status', 'from_number', 'to_number'] (from = this booking).
 *
 * @param array<string,mixed> $booking the booking that holds the carried deposit
 */
function ars_deposit_carry_undo(PDO $conn, array $booking, ?int $userId): array {
    ars_deposit_ensure_schema($conn);
    $companyId = (int)$booking['company_id'];
    $id = (int)$booking['id'];
    $prevId = (int)($booking['deposit_carried_from_booking_id'] ?? 0);
    if ($prevId <= 0) {
        throw new RuntimeException('The deposit on this booking was not carried over.');
    }
    $ownTxn = !$conn->inTransaction();
    if ($ownTxn) {
        $conn->beginTransaction();
    }
    try {
        [$cur, $prev] = ars_deposit_lock_pair($conn, $companyId, $id, $prevId);
        $target = ars_deposit_carry_undo_target($conn, $cur);
        if (!$target) {
            throw new RuntimeException(($why = ars_deposit_carry_state_block($cur)) !== null
                ? $why . ' The carry-over can no longer be undone.'
                : 'The carry-over can no longer be undone: ' . $prev['booking_number'] . ' has a deposit of its own again.');
        }
        foreach (ars_deposit_ledger_rows($conn, $companyId, $id) as $row) {
            if ($row['event_type'] !== 'received' || $row['status'] !== 'posted') {
                throw new RuntimeException('The deposit has refund or correction entries, so the carry-over cannot be undone.');
            }
        }
        if (ars_deposit_ledger_rows($conn, $companyId, $prevId)) {
            throw new RuntimeException($prev['booking_number'] . ' has deposit entries of its own again, so the carry-over cannot be undone.');
        }
        $amount = round((float)$cur['deposit_amount'], 2);
        $status = (string)$cur['deposit_status'];
        ars_deposit_move($conn, $cur, $prev, 'Carry-over undone: back from ' . $cur['booking_number'] . ' to ' . $prev['booking_number'] . ' on ' . date('Y-m-d H:i'));
        $conn->prepare("UPDATE ars_bookings SET deposit_carried_from_booking_id = NULL WHERE id = ? AND company_id = ?")->execute([$id, $companyId]);
        $conn->prepare("UPDATE ars_bookings SET deposit_carried_to_booking_id = NULL WHERE id = ? AND company_id = ?")->execute([$prevId, $companyId]);
        if ($ownTxn) {
            $conn->commit();
        }
        return ['amount' => $amount, 'status' => $status, 'from_number' => (string)$cur['booking_number'], 'to_number' => (string)$prev['booking_number']];
    } catch (Throwable $e) {
        if ($ownTxn && $conn->inTransaction()) {
            $conn->rollBack();
        }
        throw $e;
    }
}

/* ---------- a deposit recorded twice in one stay: mark one as the duplicate ---------- */

/**
 * The other bookings of the same stay: same guest and unit, back to back with this
 * one (each starts when the one before ended, or up to ARS_DEPOSIT_CARRY_GAP_DAYS later).
 *
 * @param array<string,mixed> $booking
 * @return list<array<string,mixed>>
 */
function ars_deposit_stay_bookings(PDO $conn, array $booking): array {
    if ((int)($booking['guest_id'] ?? 0) <= 0 || (int)($booking['unit_id'] ?? 0) <= 0) {
        return [];
    }
    $st = $conn->prepare("
        SELECT * FROM ars_bookings
        WHERE company_id = ? AND guest_id = ? AND unit_id = ? AND status NOT IN ('cancelled','expired')
        ORDER BY check_in, id
    ");
    $st->execute([(int)$booking['company_id'], (int)$booking['guest_id'], (int)$booking['unit_id']]);
    $all = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $follows = static function (array $prev, array $next): bool {
        $start = strtotime((string)$next['check_in']);
        foreach ([$prev['check_out'] ?? null, $prev['actual_check_out'] ?? null] as $end) {
            if ($end && $start >= strtotime((string)$end) && $start <= strtotime((string)$end . ' +' . ARS_DEPOSIT_CARRY_GAP_DAYS . ' days')) {
                return true;
            }
        }
        return false;
    };
    // Split the guest's bookings in this unit into stays; keep the one this booking is in
    $stays = [];
    foreach ($all as $row) {
        $last = $stays ? end($stays) : null;
        if ($last && $follows(end($last), $row)) {
            $stays[count($stays) - 1][] = $row;
        } else {
            $stays[] = [$row];
        }
    }
    foreach ($stays as $stay) {
        if (in_array((int)$booking['id'], array_map('intval', array_column($stay, 'id')), true)) {
            return array_values(array_filter($stay, static fn($r) => (int)$r['id'] !== (int)$booking['id']));
        }
    }
    return [];
}

/**
 * Other bookings of this stay that also have a deposit, when this booking has one:
 * the same deposit may have been recorded twice.
 *
 * @param array<string,mixed> $booking
 * @return list<array<string,mixed>>
 */
function ars_deposit_duplicate_candidates(PDO $conn, array $booking): array {
    $has = static fn(array $b): bool => (string)($b['deposit_status'] ?? 'none') !== 'none' && (float)($b['deposit_amount'] ?? 0) > 0.009;
    if (!$has($booking)) {
        return [];
    }
    return array_values(array_filter(ars_deposit_stay_bookings($conn, $booking), $has));
}

/** A received deposit is cancelled by a reversal entry: Owner / Admin only. */
function ars_deposit_can_reverse_receipt(PDO $conn): bool {
    return function_exists('has_role') && (has_role('Owner', $conn) || has_role('Admin', $conn));
}

/**
 * Mark the deposit of $dup as a duplicate of the one on booking $keepId (same stay).
 * A pending deposit is removed. A received one is cancelled: its receipt journal is
 * reversed, so the money is no longer shown as held. Returns
 * ['amount', 'status', 'dup_number', 'keep_number', 'journal_number', 'reversal_number'].
 *
 * @param array<string,mixed> $dup the booking whose deposit is the duplicate
 */
function ars_deposit_mark_duplicate(PDO $conn, array $dup, int $keepId, string $reason, ?int $userId): array {
    ars_deposit_ensure_schema($conn);
    $companyId = (int)$dup['company_id'];
    $dupId = (int)$dup['id'];
    $reason = trim($reason);
    if ($keepId <= 0 || $keepId === $dupId) {
        throw new RuntimeException('Choose the booking whose deposit is kept.');
    }
    $ownTxn = !$conn->inTransaction();
    if ($ownTxn) {
        $conn->beginTransaction();
    }
    try {
        [$dup, $keep] = ars_deposit_lock_pair($conn, $companyId, $dupId, $keepId);
        if (!in_array($keepId, array_map('intval', array_column(ars_deposit_duplicate_candidates($conn, $dup), 'id')), true)) {
            throw new RuntimeException((string)($dup['deposit_status'] ?? 'none') === 'none'
                ? 'There is no deposit on ' . $dup['booking_number'] . '.'
                : $keep['booking_number'] . ' is not another booking of the same stay with a deposit of its own.');
        }
        if (($why = ars_deposit_carry_state_block($dup)) !== null) {
            throw new RuntimeException($why . ' It cannot be marked as a duplicate.');
        }
        $amount = round((float)$dup['deposit_amount'], 2);
        $status = (string)$dup['deposit_status'];
        $journalNo = null;
        $reversalNo = null;
        if ($status === 'received') {
            if (!ars_deposit_can_reverse_receipt($conn)) {
                throw new RuntimeException('This deposit is recorded as received. Only Owner or Admin can cancel a received deposit.');
            }
            if ($reason === '') {
                throw new RuntimeException('Enter the reason: cancelling a received deposit posts a reversal in the accounts.');
            }
            $rows = ars_deposit_ledger_rows($conn, $companyId, $dupId);
            foreach ($rows as $row) {
                if ($row['event_type'] !== 'received' || $row['status'] !== 'posted') {
                    throw new RuntimeException('The deposit on ' . $dup['booking_number'] . ' has refund or correction entries. It cannot be marked as a duplicate.');
                }
            }
            if (count($rows) > 1) {
                throw new RuntimeException('The deposit on ' . $dup['booking_number'] . ' has more than one receipt entry. Ask Accounts to correct it.');
            }
            $journalId = $rows ? (int)$rows[0]['journal_id'] : (int)($dup['deposit_journal_id'] ?? 0);
            if ($journalId <= 0) {
                throw new RuntimeException('No receipt journal was found for the deposit on ' . $dup['booking_number'] . '. Ask Accounts to correct it.');
            }
            require_once __DIR__ . '/ars_accounting.php';
            $rev = reverse_journal($journalId, 'Duplicate deposit receipt (' . $dup['booking_number'] . '; kept on ' . $keep['booking_number'] . '): ' . $reason, $userId);
            if (empty($rev['success']) || empty($rev['reversal_journal_id'])) {
                throw new RuntimeException('The receipt journal could not be reversed: ' . ($rev['error'] ?? 'unknown'));
            }
            $jn = $conn->prepare("SELECT id, journal_number FROM re_journal_headers WHERE id IN (?, ?)");
            $jn->execute([$journalId, (int)$rev['reversal_journal_id']]);
            foreach ($jn->fetchAll(PDO::FETCH_ASSOC) ?: [] as $j) {
                if ((int)$j['id'] === $journalId) {
                    $journalNo = (string)$j['journal_number'];
                } else {
                    $reversalNo = (string)$j['journal_number'];
                }
            }
            if ($rows) {
                // The key is released so the booking can take a real deposit later
                $conn->prepare("
                    UPDATE ars_security_deposits
                    SET status = 'reversed', idempotency_key = CONCAT(COALESCE(idempotency_key, 'deposit'), ':reversed:', id),
                        notes = CONCAT_WS('\n', NULLIF(notes, ''), ?)
                    WHERE id = ? AND company_id = ?
                ")->execute(['Marked as duplicate of the deposit on ' . $keep['booking_number'] . ' on ' . date('Y-m-d H:i') . ': ' . $reason, (int)$rows[0]['id'], $companyId]);
            }
        }
        $note = 'AED ' . number_format($amount, 2) . ' ('
            . ($status === 'received'
                ? 'received' . (!empty($dup['deposit_received_date']) ? ' ' . date('d M Y', strtotime((string)$dup['deposit_received_date'])) : '')
                    . (!empty($dup['deposit_payment_method']) ? ', ' . str_replace('_', ' ', (string)$dup['deposit_payment_method']) : '')
                : 'pending')
            . '), ' . ($status === 'received' ? 'cancelled' : 'removed') . ' on ' . date('d M Y')
            . ($reversalNo ? '. Receipt ' . $journalNo . ' reversed by ' . $reversalNo : '')
            . ($reason !== '' ? '. Reason: ' . $reason : '');
        $conn->prepare("
            UPDATE ars_bookings SET
                deposit_amount = 0, deposit_status = 'none', deposit_received_date = NULL, deposit_payment_method = NULL,
                deposit_journal_id = NULL, deposit_cash_requested = 0, deposit_carried_from_booking_id = NULL,
                deposit_duplicate_of_booking_id = ?, deposit_duplicate_note = ?, updated_at = NOW()
            WHERE id = ? AND company_id = ?
        ")->execute([$keepId, mb_substr($note, 0, 500), $dupId, $companyId]);
        $conn->prepare("UPDATE ars_bookings SET deposit_carried_to_booking_id = NULL WHERE deposit_carried_to_booking_id = ? AND company_id = ?")
            ->execute([$dupId, $companyId]);
        if ($ownTxn) {
            $conn->commit();
        }
        return ['amount' => $amount, 'status' => $status, 'dup_number' => (string)$dup['booking_number'], 'keep_number' => (string)$keep['booking_number'],
            'journal_number' => $journalNo, 'reversal_number' => $reversalNo];
    } catch (Throwable $e) {
        if ($ownTxn && $conn->inTransaction()) {
            $conn->rollBack();
        }
        throw $e;
    }
}

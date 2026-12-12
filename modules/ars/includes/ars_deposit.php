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
    // A deposit paid in parts (e.g. 500 cash + 1,500 cheque): the total received while it is still pending
    ars_deposit_add_column($conn, 'ars_bookings', 'deposit_received_amount', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00');
    // A deposit taken in USD or EUR: the currency, the amount in it and the rate (AED for 1).
    // deposit_amount and every posting stay in AED.
    ars_deposit_add_column($conn, 'ars_bookings', 'deposit_currency', "VARCHAR(3) NOT NULL DEFAULT 'AED'");
    ars_deposit_add_column($conn, 'ars_bookings', 'deposit_currency_amount', 'DECIMAL(12,2) NULL DEFAULT NULL');
    ars_deposit_add_column($conn, 'ars_bookings', 'deposit_fx_rate', 'DECIMAL(14,6) NULL DEFAULT NULL');
    // Each receipt's own details, on its ledger row
    try {
        $chk = $conn->query("SHOW TABLES LIKE 'ars_security_deposits'");
        if ($chk && $chk->fetchColumn()) {
            ars_deposit_add_column($conn, 'ars_security_deposits', 'payment_method', 'VARCHAR(30) NULL DEFAULT NULL');
            ars_deposit_add_column($conn, 'ars_security_deposits', 'cheque_no', 'VARCHAR(40) NULL DEFAULT NULL');
            ars_deposit_add_column($conn, 'ars_security_deposits', 'cheque_bank', 'VARCHAR(80) NULL DEFAULT NULL');
            ars_deposit_add_column($conn, 'ars_security_deposits', 'received_date', 'DATE NULL DEFAULT NULL');
        }
    } catch (Throwable $e) {
        error_log('ARS deposit receipt columns: ' . $e->getMessage());
    }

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
 * What the guest has paid of the deposit so far. A deposit stays 'pending' until it
 * is paid in full; part payments are kept in deposit_received_amount meanwhile.
 *
 * @param array<string,mixed> $booking
 */
function ars_deposit_received_so_far(array $booking): float {
    $status = (string)($booking['deposit_status'] ?? 'none');
    if ($status === 'pending') {
        return round((float)($booking['deposit_received_amount'] ?? 0), 2);
    }
    return $status === 'none' ? 0.0 : round((float)($booking['deposit_amount'] ?? 0), 2);
}

/** What is still to be paid of a pending deposit. */
function ars_deposit_still_due(array $booking): float {
    if ((string)($booking['deposit_status'] ?? 'none') !== 'pending') {
        return 0.0;
    }
    return round(max((float)($booking['deposit_amount'] ?? 0) - ars_deposit_received_so_far($booking), 0), 2);
}

/** Pending, but part of it is already paid. */
function ars_deposit_is_part_received(array $booking): bool {
    return (string)($booking['deposit_status'] ?? 'none') === 'pending' && ars_deposit_received_so_far($booking) > 0.009;
}

/** Ways a deposit can be received at the desk or online. */
function ars_deposit_methods(): array {
    return ['cash' => 'Cash', 'bank_transfer' => 'Bank Transfer', 'card' => 'Card', 'cheque' => 'Cheque', 'online' => 'Online'];
}

/**
 * Currencies a deposit can be taken in: code => [label, usual rate (AED for 1) or null].
 * The accounts stay in AED: a USD / EUR deposit is kept with its rate and posted in AED.
 */
function ars_deposit_currencies(): array {
    return [
        'AED' => ['label' => 'AED', 'rate' => 1.0],
        'USD' => ['label' => 'USD ($)', 'rate' => 3.6725],
        'EUR' => ['label' => 'EUR (€)', 'rate' => null],
    ];
}

/** The currency the deposit was taken in ('AED' unless a USD / EUR deposit with its rate). */
function ars_deposit_currency(array $booking): string {
    $cur = strtoupper(trim((string)($booking['deposit_currency'] ?? 'AED')));
    if ($cur === 'AED' || !isset(ars_deposit_currencies()[$cur]) || (float)($booking['deposit_fx_rate'] ?? 0) <= 0) {
        return 'AED';
    }
    return $cur;
}

/** AED for 1 unit of the deposit's currency (1 for an AED deposit). */
function ars_deposit_fx_rate(array $booking): float {
    return ars_deposit_currency($booking) === 'AED' ? 1.0 : (float)$booking['deposit_fx_rate'];
}

/**
 * An AED amount of this deposit in the deposit's own currency, e.g. "USD 500.00".
 * Empty for an AED deposit.
 */
function ars_deposit_in_currency(array $booking, float $aed): string {
    $cur = ars_deposit_currency($booking);
    if ($cur === 'AED') {
        return '';
    }
    // The whole deposit: exactly what was typed, not the AED value divided back
    $whole = abs(round($aed, 2) - round((float)($booking['deposit_amount'] ?? 0), 2)) <= 0.009 && (float)($booking['deposit_currency_amount'] ?? 0) > 0;
    $value = $whole ? (float)$booking['deposit_currency_amount'] : $aed / ars_deposit_fx_rate($booking);
    return $cur . ' ' . number_format($value, 2);
}

/** The rate last used for a currency in this company (to suggest it again), or the usual one. */
function ars_deposit_last_rate(PDO $conn, int $companyId, string $currency): ?float {
    $usual = ars_deposit_currencies()[$currency]['rate'] ?? null;
    try {
        $st = $conn->prepare("SELECT deposit_fx_rate FROM ars_bookings WHERE company_id = ? AND deposit_currency = ? AND deposit_fx_rate > 0 ORDER BY updated_at DESC, id DESC LIMIT 1");
        $st->execute([$companyId, $currency]);
        $rate = (float)$st->fetchColumn();
        return $rate > 0 ? $rate : $usual;
    } catch (Throwable $e) {
        return $usual;
    }
}

/**
 * The receipts of a booking's deposit (one per payment), oldest first, with the
 * journal number. Empty before the deposit ledger existed.
 *
 * @return list<array<string,mixed>>
 */
function ars_deposit_receipts(PDO $conn, int $companyId, int $bookingId): array {
    $rows = array_values(array_filter(
        ars_deposit_ledger_rows($conn, $companyId, $bookingId),
        static fn($r) => $r['event_type'] === 'received' && $r['status'] === 'posted'
    ));
    $ids = array_filter(array_map(static fn($r) => (int)($r['journal_id'] ?? 0), $rows));
    $numbers = [];
    if ($ids) {
        $st = $conn->prepare("SELECT id, journal_number FROM re_journal_headers WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
        $st->execute(array_values($ids));
        $numbers = $st->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
    }
    foreach ($rows as &$r) {
        $r['journal_number'] = $numbers[(int)($r['journal_id'] ?? 0)] ?? null;
    }
    unset($r);
    return $rows;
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

    // Once part of it is paid at the desk, the rest is collected there too.
    $partReceived = ars_deposit_is_part_received($booking);
    $canPayOnline = $stripeOn
        && $amount > 0
        && $status === 'pending'
        && !$partReceived
        && empty($booking['deposit_cash_requested']);

    $canChooseCash = $amount > 0 && $status === 'pending' && !$partReceived && empty($booking['deposit_cash_requested']);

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
        'received_amount' => number_format(ars_deposit_received_so_far($booking), 2, '.', ''),
        'still_due' => number_format(ars_deposit_still_due($booking), 2, '.', ''),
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
 * Record a payment towards the security deposit (cash, card, bank, cheque at the
 * desk, or Stripe). The deposit may be paid in parts: each payment posts its own
 * receipt journal (Dr cash/bank, Cr guest deposits held) and the deposit turns
 * 'received' once the full amount is in. Returns ['received_total', 'still_due',
 * 'complete', 'replay'].
 *
 * $details: date (Y-m-d, received on), cheque_no, cheque_bank, notes, and token
 * (one per payment form, so a double click posts once).
 *
 * @param array<string,mixed> $booking
 * @param array<string,mixed> $details
 * @return array{received_total:float, still_due:float, complete:bool, replay:bool}
 */
function ars_booking_mark_deposit_received(
    PDO $conn,
    array $booking,
    float $amount,
    string $method,
    ?int $userId = null,
    ?int $stripePaymentId = null,
    ?string $receiptAccountCode = null,
    array $details = []
): array {
    ars_deposit_ensure_schema($conn);
    ars_ensure_receipt_account_columns($conn);

    $bookingId = (int)$booking['id'];
    if (!array_key_exists($method, ars_deposit_methods())) {
        throw new RuntimeException('Choose how the deposit was paid.');
    }
    $date = (string)($details['date'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) {
        $date = date('Y-m-d');
    }
    $chequeNo = $method === 'cheque' ? mb_substr(trim((string)($details['cheque_no'] ?? '')), 0, 40) : '';
    $chequeBank = $method === 'cheque' ? mb_substr(trim((string)($details['cheque_bank'] ?? '')), 0, 80) : '';
    $notes = mb_substr(trim((string)($details['notes'] ?? '')), 0, 500);
    if ($method === 'cheque' && $chequeNo === '') {
        throw new RuntimeException('Enter the cheque number.');
    }
    $token = preg_replace('/[^A-Za-z0-9]/', '', (string)($details['token'] ?? ''));

    $ownTxn = !$conn->inTransaction();
    if ($ownTxn) {
        $conn->beginTransaction();
    }
    try {
        // Read again under a lock: two payments saved at once must not both fit the same "still due".
        $st = $conn->prepare('SELECT * FROM ars_bookings WHERE id = ? FOR UPDATE');
        $st->execute([$bookingId]);
        $booking = $st->fetch(PDO::FETCH_ASSOC) ?: $booking;

        $expected = round((float)($booking['deposit_amount'] ?? 0), 2);
        if ($expected <= 0) {
            throw new RuntimeException('No security deposit is set on this booking.');
        }
        if ((string)($booking['deposit_status'] ?? 'none') !== 'pending') {
            throw new RuntimeException('Security deposit is not awaiting payment.');
        }
        $already = ars_deposit_received_so_far($booking);
        $due = ars_deposit_still_due($booking);
        $amount = round($amount, 2);
        if ($amount <= 0 || $amount > $due + 0.009) {
            throw new RuntimeException('Enter an amount between 0.01 and AED ' . number_format($due, 2) . ' (still due).');
        }
        $complete = $amount >= $due - 0.009;
        // Paid in parts needs the deposit ledger, which keeps one entry per payment.
        if (!$complete || $already > 0.009) {
            require_once __DIR__ . '/ars_financial_adapter.php';
            if (!ars_financial_adapter_enabled($conn, (int)$booking['company_id'])) {
                throw new RuntimeException('This deposit can only be received in full (AED ' . number_format($due, 2) . ').');
            }
        }

        $memo = trim(($method === 'cheque' ? 'Cheque #' . $chequeNo . ($chequeBank !== '' ? ' ' . $chequeBank : '') : '')
            . ($notes !== '' ? ($method === 'cheque' ? ' - ' : '') . $notes : ''));
        // A USD / EUR deposit: the journal is in AED, its line says what was taken
        if (($fxText = ars_deposit_in_currency($booking, $amount)) !== '') {
            $memo = trim($fxText . ' @ ' . rtrim(rtrim(number_format(ars_deposit_fx_rate($booking), 6, '.', ''), '0'), '.') . ($memo !== '' ? ' - ' . $memo : ''));
        }
        $journalResult = ars_post_deposit_received($conn, $booking, $amount, $method, $userId, $receiptAccountCode, [
            // The first full payment keeps the old key; a part payment gets one of its own.
            'idempotency_key' => ($token !== '' && !($complete && $already <= 0.009))
                ? 'deposit:received:' . $bookingId . ':' . $token
                : null,
            'memo' => $memo,
        ]);
        if (empty($journalResult['success'])) {
            throw new RuntimeException($journalResult['error'] ?? 'Deposit journal failed.');
        }
        $replay = ($journalResult['code'] ?? null) === 'idempotent_replay';

        if (!$replay) {
            if (!empty($journalResult['deposit_id'])) {
                $conn->prepare("
                    UPDATE ars_security_deposits
                    SET payment_method = ?, cheque_no = ?, cheque_bank = ?, received_date = ?,
                        notes = CONCAT_WS('\n', NULLIF(notes, ''), NULLIF(?, ''))
                    WHERE id = ?
                ")->execute([$method, $chequeNo ?: null, $chequeBank ?: null, $date, $notes, (int)$journalResult['deposit_id']]);
            }
            $total = round($already + $amount, 2);
            // The method on the booking: the one used, or all of them when paid in parts ("cash, cheque").
            $methods = array_filter(array_map('trim', explode(',', (string)($already > 0.009 ? ($booking['deposit_payment_method'] ?? '') : ''))));
            $methods[] = $method;
            $methodText = mb_substr(implode(', ', array_values(array_unique($methods))), 0, 30);
            if ($complete) {
                $conn->prepare("
                    UPDATE ars_bookings SET
                        deposit_status = 'received',
                        deposit_received_amount = ?,
                        deposit_received_date = ?,
                        deposit_payment_method = ?,
                        deposit_stripe_payment_id = ?,
                        deposit_cash_requested = 0,
                        updated_at = NOW()
                    WHERE id = ?
                ")->execute([$total, $date, $methodText, $stripePaymentId > 0 ? $stripePaymentId : null, $bookingId]);
            } else {
                $conn->prepare("
                    UPDATE ars_bookings SET
                        deposit_received_amount = ?,
                        deposit_payment_method = ?,
                        deposit_cash_requested = 0,
                        updated_at = NOW()
                    WHERE id = ?
                ")->execute([$total, $methodText, $bookingId]);
            }
        }
        if ($ownTxn) {
            $conn->commit();
        }
    } catch (Throwable $e) {
        if ($ownTxn && $conn->inTransaction()) {
            $conn->rollBack();
        }
        throw $e;
    }

    $total = $replay ? $already : round($already + $amount, 2);
    $stillDue = round(max($expected - $total, 0), 2);
    if (!$replay) {
        ars_guest_notification_create($conn, [
            'company_id' => (int)$booking['company_id'],
            'guest_id' => (int)$booking['guest_id'],
            'booking_id' => $bookingId,
            'event_type' => 'deposit_received',
            'title' => 'Security deposit received',
            'message' => 'We recorded ' . ($complete ? 'your security deposit of ' : 'a payment of ')
                . number_format($amount, 2) . ($complete ? '' : ' towards your security deposit (' . number_format($stillDue, 2) . ' still due)')
                . ' for booking ' . (string)($booking['booking_number'] ?? ('#' . $bookingId)) . '.',
            'cta_route' => '/guest/bookings/' . $bookingId,
        ]);
    }
    return ['received_total' => $total, 'still_due' => $stillDue, 'complete' => $stillDue <= 0.009, 'replay' => $replay];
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
 * Set the deposit asked for. $amount is in $currency; for USD / EUR, $rate is the AED
 * value of 1 (the usual rate when left out). deposit_amount is always kept in AED.
 *
 * @param array<string,mixed> $booking
 */
function ars_booking_set_security_deposit_amount(PDO $conn, array $booking, float $amount, string $currency = 'AED', ?float $rate = null): void {
    ars_deposit_ensure_schema($conn);
    $bookingId = (int)$booking['id'];
    $status = (string)($booking['deposit_status'] ?? 'none');

    $currency = strtoupper(trim($currency)) ?: 'AED';
    $currencies = ars_deposit_currencies();
    if (!isset($currencies[$currency])) {
        throw new RuntimeException('Choose AED, USD or EUR for the deposit.');
    }
    $fxAmount = null;
    $fxRate = null;
    if ($currency !== 'AED' && $amount > 0) {
        $fxRate = round((float)($rate ?? $currencies[$currency]['rate'] ?? 0), 6);
        if ($fxRate <= 0) {
            throw new RuntimeException('Enter the exchange rate: how many AED for 1 ' . $currency . '.');
        }
        $fxAmount = round($amount, 2);
        $amount = round($fxAmount * $fxRate, 2);
    } else {
        $currency = 'AED';
    }
    $fxCols = [$currency, $fxAmount, $fxRate];

    if ($amount > 0 && !in_array($status, ['none', 'pending'], true)) {
        throw new RuntimeException('Cannot change deposit amount after it has been received.');
    }
    // Part of it is paid: the amount can grow, or come down to what was paid, but not below.
    $paid = ars_deposit_received_so_far($booking);
    if ($status === 'pending' && $paid > 0.009) {
        if (round($amount, 2) < $paid - 0.009) {
            throw new RuntimeException('AED ' . number_format($paid, 2) . ' of this deposit is already received. The amount cannot be less than that.');
        }
        $full = abs(round($amount, 2) - $paid) <= 0.009;
        $conn->prepare("
            UPDATE ars_bookings SET
                deposit_amount = ?,
                deposit_currency = ?, deposit_currency_amount = ?, deposit_fx_rate = ?,
                deposit_status = ?,
                deposit_received_date = IF(? = 'received', COALESCE(deposit_received_date, CURDATE()), deposit_received_date),
                updated_at = NOW()
            WHERE id = ?
        ")->execute(array_merge([round($amount, 2)], $fxCols, [$full ? 'received' : 'pending', $full ? 'received' : 'pending', $bookingId]));
        return;
    }

    if ($amount <= 0) {
        if (!in_array($status, ['none', 'pending'], true)) {
            throw new RuntimeException('Cannot remove deposit after it has been received.');
        }
        $conn->prepare("
            UPDATE ars_bookings SET
                deposit_amount = 0,
                deposit_currency = 'AED', deposit_currency_amount = NULL, deposit_fx_rate = NULL,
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
            deposit_currency = ?, deposit_currency_amount = ?, deposit_fx_rate = ?,
            deposit_status = 'pending',
            deposit_cash_requested = 0,
            deposit_payment_method = NULL,
            deposit_duplicate_of_booking_id = NULL,
            deposit_duplicate_note = NULL,
            updated_at = NOW()
        WHERE id = ?
    ")->execute(array_merge([round($amount, 2)], $fxCols, [$bookingId]));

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
            'message' => 'A security deposit of ' . ($fxAmount !== null ? $currency . ' ' . number_format($fxAmount, 2) : 'AED ' . number_format($amount, 2))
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
        || ars_deposit_is_part_received($booking)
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
    if (ars_deposit_received_so_far($from) > 0.009) {
        // The receipt entries (one per payment) follow the deposit; the key is rewritten so the earlier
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
            deposit_amount = ?, deposit_received_amount = ?, deposit_status = ?, deposit_received_date = ?, deposit_payment_method = ?,
            deposit_journal_id = ?, deposit_cash_requested = ?, deposit_refunded_amount = 0, deposit_forfeited_amount = 0,
            deposit_duplicate_of_booking_id = NULL, deposit_duplicate_note = NULL,
            deposit_currency = ?, deposit_currency_amount = ?, deposit_fx_rate = ?,
            updated_at = NOW()
        WHERE id = ? AND company_id = ?
    ")->execute([
        round((float)$from['deposit_amount'], 2), round((float)($from['deposit_received_amount'] ?? 0), 2),
        (string)$from['deposit_status'], $from['deposit_received_date'] ?: null,
        $from['deposit_payment_method'] ?: null, !empty($from['deposit_journal_id']) ? (int)$from['deposit_journal_id'] : null,
        (int)($from['deposit_cash_requested'] ?? 0),
        // taken in USD / EUR: the currency and its rate follow the deposit
        ars_deposit_currency($from), ars_deposit_currency($from) !== 'AED' ? $from['deposit_currency_amount'] : null,
        ars_deposit_currency($from) !== 'AED' ? $from['deposit_fx_rate'] : null,
        $toId, $companyId,
    ]);
    $conn->prepare("
        UPDATE ars_bookings SET
            deposit_amount = 0, deposit_received_amount = 0, deposit_status = 'none', deposit_received_date = NULL, deposit_payment_method = NULL,
            deposit_currency = 'AED', deposit_currency_amount = NULL, deposit_fx_rate = NULL,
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
        if (ars_deposit_is_part_received($dup)) {
            throw new RuntimeException('Part of the deposit on ' . $dup['booking_number'] . ' (AED ' . number_format(ars_deposit_received_so_far($dup), 2)
                . ') is already received. It cannot be marked as a duplicate. Ask Accounts to correct it.');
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
                deposit_amount = 0, deposit_received_amount = 0, deposit_status = 'none', deposit_received_date = NULL, deposit_payment_method = NULL,
                deposit_currency = 'AED', deposit_currency_amount = NULL, deposit_fx_rate = NULL,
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

<?php
/**
 * Jarvis API v1 — an ARS stay renewed or ended from Reem's ARS renewals, step by step.
 *
 * Loaded only by ../act.php, after the action key has been checked and the acting user
 * found; opened directly it does nothing. $conn, $in (the JSON body), $action, $actorId,
 * $actorName and the jarvis_api_* helpers come from there. Reem calls each action only after
 * a person approved it on a card. Every action is on the booking's activity, "through Reem".
 *
 *   quote       what extending the stay to new_check_out would cost: nights, rate and amount, as
 *               the Extend tab would price them, and whether the unit is free. Saves nothing.
 *               Body: booking_id, new_check_out, and optionally rate_per_night or amount (the
 *               agreed total for the period; wins over the rate). No price = the stay's nightly rate.
 *   extend      the guest paid: the period goes on the booking's Extend tab and is billed (the
 *               extension invoice), and the check-out moves to new_check_out — the Extend tab's own
 *               code (save, then bill). The amount must be the one the person approved
 *               (expected_amount), so a changed price is never billed. Body: as for quote, plus
 *               expected_amount, payment_reference, note. The payment itself is entered on the
 *               booking by the staff, as for any invoice.
 *   moving_out  the guest confirmed they leave on the stay's check-out date: noted on the booking.
 *               A different date is refused: changing the stay's dates is for the staff in saifsys.
 *               Body: booking_id, date, note.
 *   overstay    the guest is still in after the check-out date: noted on the booking for follow-up.
 *               Body: booking_id, note.
 *
 * Nothing here changes the contract, the guest, payments or deposits.
 */

declare(strict_types=1);

if (!defined('JARVIS_ACT')) {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 4);
require_once $root . '/modules/ars/includes/ars_helpers.php';
require_once $root . '/modules/ars/includes/ars_availability.php';
require_once $root . '/modules/ars/includes/ars_activity.php';

function jarvis_rn_fail(string $code, string $message, int $status = 400, array $extra = []): void
{
    jarvis_api_error($code, $message, $status, $extra);
}

function jarvis_rn_date($v, string $name): string
{
    $v = trim((string)$v);
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v) {
        jarvis_rn_fail('bad_date', "$name must be YYYY-MM-DD.");
    }
    return $v;
}

/** The booking, in the ARS company, with its guest and unit. */
function jarvis_rn_booking(PDO $conn, int $id): array
{
    $cid = (int)($conn->query("SELECT id FROM companies WHERE code = 'ARS' AND is_active = 1 LIMIT 1")->fetchColumn() ?: 0);
    if ($cid === 0) {
        jarvis_rn_fail('no_ars_company', 'No active company with code ARS.', 500);
    }
    $s = $conn->prepare("SELECT b.*, u.unit_number, TRIM(CONCAT(COALESCE(g.first_name, ''), ' ', COALESCE(g.last_name, ''))) AS guest_name
        FROM ars_bookings b LEFT JOIN re_units u ON u.id = b.unit_id LEFT JOIN ars_guests g ON g.id = b.guest_id
        WHERE b.id = ? AND b.company_id = ?");
    $s->execute([$id, $cid]);
    $b = $s->fetch(PDO::FETCH_ASSOC);
    if (!$b) {
        jarvis_rn_fail('no_booking', "No ARS booking with id $id.", 404);
    }
    return $b;
}

/** A note on the booking's activity, as the person acting, through Reem. */
function jarvis_rn_activity(PDO $conn, array $b, string $type, string $title, ?string $note, int $actorId, array $meta = []): void
{
    ars_booking_activity_log($conn, [
        'company_id' => (int)$b['company_id'],
        'booking_id' => (int)$b['id'],
        'booking_number' => $b['booking_number'],
        'event_category' => 'operational',
        'event_type' => $type,
        'title' => $title . ' (through Reem)',
        'description' => $note !== null && $note !== '' ? $note : null,
        'source' => 'user',
        'created_by' => $actorId,
        'meta' => $meta,
    ]);
}

/** The extension the body asks for, priced the Extend tab's way: [entry, booking]. */
function jarvis_rn_extension(PDO $conn, array $in): array
{
    $b = jarvis_rn_booking($conn, (int)($in['booking_id'] ?? 0));
    if ($b['status'] !== 'checked_in') {
        jarvis_rn_fail('not_in_house', 'Only a stay with the guest checked in can be extended here (this one is ' . $b['status'] . ').', 409);
    }
    $to = jarvis_rn_date($in['new_check_out'] ?? '', 'new_check_out');
    $from = (string)$b['check_out'];
    if ($to <= $from) {
        jarvis_rn_fail('not_later', "new_check_out must be after the stay's check-out ($from).");
    }
    $rate = $in['rate_per_night'] ?? null;
    $amount = $in['amount'] ?? null;
    if (($rate === null || $rate === '') && ($amount === null || $amount === '')) {
        $rate = (float)($b['rate_override'] ?? 0) > 0 ? (float)$b['rate_override'] : (float)($b['nightly_rate'] ?? 0); // the stay's own rate
    }
    $e = ars_extension_entry_from_post([
        'extended_from' => $from, 'extended_to' => $to,
        'rate_per_night' => $rate === null ? '' : (string)$rate, 'amount' => $amount === null ? '' : (string)$amount,
        'note' => mb_substr(trim((string)($in['note'] ?? '')), 0, 200),
    ]);
    if ($e['error'] !== null) {
        jarvis_rn_fail('bad_extension', $e['error']);
    }
    if ((float)($e['amount'] ?? 0) <= 0) {
        jarvis_rn_fail('no_price', 'The extension needs a price: give rate_per_night or amount (the stay has no nightly rate).');
    }
    return [$e, $b];
}

$body = function (array $e, array $b, array $avail): array {
    return [
        'booking_id' => (int)$b['id'], 'booking_number' => $b['booking_number'], 'unit' => $b['unit_number'], 'guest' => $b['guest_name'],
        'from' => $e['from'], 'to' => $e['to'], 'nights' => $e['nights'], 'rate_per_night' => $e['rate'], 'amount' => $e['amount'],
        'vat_mode' => $b['vat_mode'] ?? null,
        'unit_free' => !empty($avail['available']),
        'conflicts' => array_values(array_map(static fn($c) => $c['label'] ?? 'conflict', $avail['conflicts'] ?? [])),
    ];
};

if ($action === 'quote') {
    [$e, $b] = jarvis_rn_extension($conn, $in);
    $avail = ars_check_availability($conn, (int)$b['unit_id'], $e['from'], $e['to'], (int)$b['id']);
    jarvis_api_send(['ok' => true, 'quote' => $body($e, $b, $avail)]);
}

if ($action === 'extend') {
    require_once $root . '/modules/ars/includes/ars_accounting.php';
    require_once $root . '/modules/ars/includes/ars_financial_adapter.php';
    require_once $root . '/modules/ars/includes/ars_pricing.php';
    [$e, $b] = jarvis_rn_extension($conn, $in);
    $cid = (int)$b['company_id'];
    $expected = round((float)($in['expected_amount'] ?? -1), 2);
    if (abs($expected - (float)$e['amount']) > 0.004) {
        jarvis_rn_fail('amount_changed', 'The extension is AED ' . number_format((float)$e['amount'], 2) . ', not the AED '
            . number_format($expected, 2) . ' that was approved. Quote it again and approve the new amount.', 409, ['amount' => $e['amount']]);
    }
    $avail = ars_check_availability($conn, (int)$b['unit_id'], $e['from'], $e['to'], (int)$b['id']);
    if (empty($avail['available'])) {
        jarvis_rn_fail('unit_not_free', 'The unit is not free for those nights: ' . implode(', ', $body($e, $b, $avail)['conflicts']) . '.', 409);
    }
    if (!ars_financial_adapter_enabled($conn, $cid)) {
        jarvis_rn_fail('billing_off', 'The ARS financial adapter is off, so this extension cannot be invoiced.', 409);
    }
    $ref = mb_substr(trim((string)($in['payment_reference'] ?? '')), 0, 100);
    $note = trim(($e['note'] ?? '') . ($ref !== '' ? ' · payment ref ' . $ref : '') . ' · through Reem');

    // The Extend tab's own steps: record the period, bill it, then move the check-out to the log.
    ars_ensure_extension_log_table($conn);
    $conn->prepare("INSERT INTO ars_booking_extension_log (booking_id, company_id, extended_from, extended_to, nights, rate_per_night, amount, note, created_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([(int)$b['id'], $cid, $e['from'], $e['to'], $e['nights'], $e['rate'], $e['amount'], mb_substr(ltrim($note, ' ·'), 0, 255), $actorId]);
    $entryId = (int)$conn->lastInsertId();
    $r = ars_adapter_create_extension_invoice($conn, $b, [
        'user_id' => $actorId,
        'rate' => round((float)$e['rate'], 2),
        'amount' => round((float)$e['amount'], 2),
        'prior_check_out' => $e['from'],
        'new_check_out' => $e['to'],
        'update_booking_dates' => false,
        'idempotency_key' => 'invoice:extension:' . (int)$b['id'] . ':log' . $entryId,
    ]);
    if (empty($r['success'])) {
        // Not billed: the period is taken off again, so nothing is half done.
        $conn->prepare('DELETE FROM ars_booking_extension_log WHERE id = ? AND document_id IS NULL')->execute([$entryId]);
        jarvis_rn_fail('invoice_failed', 'The extension invoice could not be made: ' . ($r['error'] ?? 'unknown error') . '. Nothing was changed.', 500);
    }
    $conn->prepare('UPDATE ars_booking_extension_log SET document_id = ? WHERE id = ?')->execute([(int)($r['document_id'] ?? 0) ?: null, $entryId]);
    try {
        ars_recalc_booking_totals($conn, (int)$b['id']);
    } catch (Throwable $ignored) {
    }
    $sync = ars_sync_checkout_to_extension_log($conn, $b, $cid, $actorId);
    jarvis_rn_activity($conn, $b, 'stay_extended', 'Stay extended to ' . $e['to'] . ' (' . $e['nights'] . ' nights, AED ' . number_format((float)$e['amount'], 2) . ')',
        $ref !== '' ? 'Payment reference ' . $ref : null, $actorId, ['entry_id' => $entryId, 'document_id' => $r['document_id'] ?? null]);
    jarvis_api_send(['ok' => true, 'extended' => $body($e, $b, $avail) + [
        'invoice_number' => $r['document_number'] ?? null,
        'check_out' => $sync['check_out'] ?? $e['to'],
        'warning' => $sync['warning'] ?? null,
    ]]);
}

if ($action === 'moving_out') {
    $b = jarvis_rn_booking($conn, (int)($in['booking_id'] ?? 0));
    $date = jarvis_rn_date($in['date'] ?? '', 'date');
    if (!in_array($b['status'], ['confirmed', 'checked_in'], true)) {
        jarvis_rn_fail('not_active', 'This stay is ' . $b['status'] . ', not a current one.', 409);
    }
    if ($date !== (string)$b['check_out']) {
        jarvis_rn_fail('different_date', 'The guest leaves on ' . $date . ' but the stay ends on ' . $b['check_out']
            . '. Changing the stay\'s dates is done by the staff on the booking in saifsys.', 409, ['check_out' => $b['check_out']]);
    }
    jarvis_rn_activity($conn, $b, 'moving_out_confirmed', 'Guest confirmed moving out on ' . $date, trim((string)($in['note'] ?? '')) ?: null, $actorId);
    jarvis_api_send(['ok' => true, 'booking_id' => (int)$b['id'], 'check_out' => $b['check_out'], 'unit' => $b['unit_number']]);
}

if ($action === 'overstay') {
    $b = jarvis_rn_booking($conn, (int)($in['booking_id'] ?? 0));
    $today = (new DateTime('now', new DateTimeZone('Asia/Dubai')))->format('Y-m-d');
    if ($b['status'] !== 'checked_in' || (string)$b['check_out'] >= $today) {
        jarvis_rn_fail('not_overstaying', 'Only a guest still checked in after the check-out date is an overstay (check-out '
            . $b['check_out'] . ', ' . $b['status'] . ').', 409);
    }
    $days = (int)round((strtotime($today) - strtotime((string)$b['check_out'])) / 86400);
    jarvis_rn_activity($conn, $b, 'overstay', 'Overstay: still in the unit ' . $days . ' day(s) after check-out ' . $b['check_out'],
        trim((string)($in['note'] ?? '')) ?: null, $actorId, ['days' => $days]);
    jarvis_api_send(['ok' => true, 'booking_id' => (int)$b['id'], 'check_out' => $b['check_out'], 'days_over' => $days]);
}

jarvis_rn_fail('not_found', 'Unknown ARS renewal action.', 404);

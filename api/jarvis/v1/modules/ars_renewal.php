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
 *               agreed total for the period; wins over the rate), and vat_mode for this extension
 *               only (inclusive: the amount includes VAT; exclusive: VAT on top; none) — else the
 *               booking's own. No price = the stay's nightly rate. Answers net, vat and total: what
 *               the invoice will say, the total being what the guest pays.
 *   extend      the guest paid: the period goes on the booking's Extend tab and is billed (the
 *               extension invoice), and the check-out moves to new_check_out — the Extend tab's own
 *               code (save, then bill). The total must be the one the person approved
 *               (expected_total, VAT included; older callers: expected_amount before VAT), so a
 *               changed price is never billed. Body: as for quote (vat_mode too), plus
 *               expected_total, payment_reference, note, and request_id (Reem's number for the
 *               approval: the same number never bills twice). The payment itself is entered on the
 *               booking by the staff, as for any invoice. One extension at a time per booking (the
 *               booking is locked), all in one transaction, and nights already on the Extend tab
 *               are refused.
 *   moving_out  the guest confirmed they leave on the stay's check-out date: noted on the booking.
 *               A different date is refused: changing the stay's dates is for the staff in saifsys.
 *               Body: booking_id, date, note.
 *   overstay    the guest is still in after the check-out date: noted on the booking for follow-up.
 *               Body: booking_id, note.
 *
 * Only for a saifsys user who is Owner, Admin, or in ARS Core or ARS Operations (every action, the
 * quote included); anyone else is refused with not_allowed (403).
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
    // The answer ends the request (exit), which skips any finally: undo a transaction still open first.
    $conn = $GLOBALS['conn'] ?? null;
    if ($conn instanceof PDO && $conn->inTransaction()) {
        $conn->rollBack();
    }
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

/** One line in saifsys's audit log, as the Extend tab writes it ($arsAudit in ajax_booking_actions.php). Never throws. */
function jarvis_rn_audit(PDO $conn, array $b, int $actorId, string $summary, array $newData): void
{
    try {
        require_once dirname(__DIR__, 4) . '/includes/AuditService.php';
        AuditService::logEvent([
            'action' => 'booking_updated',
            'module' => 'ars',
            'company_id' => (int)$b['company_id'],
            'object_type' => 'ars_bookings',
            'object_id' => (string)$b['id'],
            'object_ref' => (string)($b['booking_number'] ?? ('Booking #' . $b['id'])),
            'summary' => $summary,
            'user_id' => $actorId,
            'source' => 'user',
            'success' => true,
            'new_data' => $newData,
        ]);
    } catch (Throwable $ignored) {
    }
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
        // The price the Extend tab opens on: the booking's Rate (monthly / 30, weekly / 7, daily), else its nightly rate.
        require_once dirname(__DIR__, 4) . '/modules/ars/includes/ars_booking_rate.php';
        $rate = abr_next_night_price($b);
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
    // VAT for this extension only, chosen on the card: inclusive (the amount includes VAT), exclusive (VAT on top) or
    // none. Not given: the booking's own setting. The booking itself is not changed. The Extend tab, and every later
    // edit of the period, reads the row's amount the booking's way, so a different choice is turned into the booking's
    // terms here: the row then says exactly what the invoice says (e.g. 1,000 + VAT on an inclusive booking is saved
    // as 1,050 incl. VAT). VAT or no VAT cannot be switched that way: refused.
    $vatMode = strtolower(trim((string)($in['vat_mode'] ?? '')));
    if ($vatMode !== '') {
        if (!in_array($vatMode, ['inclusive', 'exclusive', 'none'], true)) {
            jarvis_rn_fail('bad_vat_mode', 'vat_mode must be inclusive, exclusive or none.');
        }
        $own = strtolower((string)($b['vat_mode'] ?? '')) ?: 'exclusive';
        if ((float)($b['vat_rate'] ?? 5) <= 0) {
            $own = 'none';
        }
        if (($own === 'none') !== ($vatMode === 'none')) {
            jarvis_rn_fail('vat_mode_not_possible', $own === 'none'
                ? 'This booking is billed without VAT, so its extension cannot add VAT. Change the booking\'s VAT in saifsys first, or choose No VAT.'
                : 'This booking is billed with VAT, so its extension cannot be without VAT. Choose VAT included or VAT on top.', 409);
        }
        if ($vatMode !== $own) {
            require_once dirname(__DIR__, 4) . '/modules/ars/includes/ars_financial_adapter_phase2d.php';
            $want = ars_adapter_vat_split((float)$e['amount'], ['vat_mode' => $vatMode] + $b); // what the guest is to pay
            if ($own === 'inclusive') {
                $amount = $want['total'];
            } else { // the price before VAT that comes to the same total, cent for cent
                $amount = $want['net'];
                foreach ([0, 0.01, -0.01] as $step) {
                    if (abs(ars_adapter_vat_split($want['net'] + $step, $b)['total'] - $want['total']) < 0.001) {
                        $amount = round($want['net'] + $step, 2);
                        break;
                    }
                }
            }
            $e['amount'] = $amount;
            $e['rate'] = $e['nights'] > 0 ? round($amount / $e['nights'], 2) : $e['rate'];
        }
        $b['vat_choice'] = $vatMode; // shown on the quote; the invoice and the row follow the booking's own VAT mode
    }
    return [$e, $b];
}

/** What this extension's invoice comes to, worked out as the invoice will be: [vat_mode, vat_rate, net, vat, total]. */
function jarvis_rn_vat(array $e, array $b): array
{
    require_once dirname(__DIR__, 4) . '/modules/ars/includes/ars_financial_adapter_phase2d.php';
    $mode = strtolower((string)($b['vat_mode'] ?? 'exclusive'));
    $split = ars_adapter_vat_split((float)$e['amount'], $b);
    return [
        'vat_mode' => (string)($b['vat_choice'] ?? $mode),
        'vat_rate' => $mode === 'none' ? 0.0 : (float)($b['vat_rate'] ?? 5),
        'net' => (float)$split['net'],
        'vat' => (float)$split['vat'],
        'total' => (float)$split['total'],
    ];
}

/**
 * May this saifsys user work ARS renewals? Owner, Admin, or a role with the ARS Core or ARS Operations department —
 * the same lookups saifsys's own permission code makes (get_user_roles_from_db, has_department_access), read for
 * the acting user rather than a session.
 */
function jarvis_rn_actor_allowed(PDO $conn, int $userId): bool
{
    if ($userId <= 0) {
        return false;
    }
    $roles = $conn->prepare('SELECT r.name FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?');
    $roles->execute([$userId]);
    if (array_intersect(['Owner', 'Admin'], $roles->fetchAll(PDO::FETCH_COLUMN) ?: [])) {
        return true;
    }
    $dept = $conn->prepare("SELECT COUNT(*) FROM user_roles ur JOIN role_departments rd ON rd.role_id = ur.role_id
        WHERE ur.user_id = ? AND rd.module = 'ars' AND rd.department IN ('ars_core', 'ars_operations')");
    $dept->execute([$userId]);
    return (int)$dept->fetchColumn() > 0;
}

// Every action here, the price check included, is for Owner, Admin, ARS Core or ARS Operations only.
if (!jarvis_rn_actor_allowed($conn, (int)$actorId)) {
    jarvis_rn_fail('not_allowed', ($actorName ?: 'This user') . ' has no ARS rights in saifsys (needs Owner, Admin, ARS Core or ARS Operations). Nothing was changed.', 403);
}

$body = function (array $e, array $b, array $avail): array {
    $v = jarvis_rn_vat($e, $b);
    return [
        'booking_id' => (int)$b['id'], 'booking_number' => $b['booking_number'], 'unit' => $b['unit_number'], 'guest' => $b['guest_name'],
        'from' => $e['from'], 'to' => $e['to'], 'nights' => $e['nights'], 'rate_per_night' => $e['rate'], 'amount' => $e['amount'],
        // What the invoice will say: the price without VAT, the VAT, and the total the guest pays.
        'vat_mode' => $v['vat_mode'], 'vat_rate' => $v['vat_rate'], 'net' => $v['net'], 'vat' => $v['vat'], 'total' => $v['total'],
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
    // Table checks first: a CREATE/ALTER inside the transaction below would end it. Both run once per request.
    ars_ensure_extension_log_table($conn);
    $pre = jarvis_rn_booking($conn, (int)($in['booking_id'] ?? 0));
    ars_check_availability($conn, (int)$pre['unit_id'], (string)$pre['check_out'], (string)$pre['check_out'], (int)$pre['id']);

    // One extension at a time per booking: the booking row is locked, so a second identical request (a retry, two
    // people approving at once) waits, then sees the moved check-out and is refused. Recording the period, billing
    // it and moving the check-out happen in one transaction: all of it, or none of it.
    $conn->beginTransaction();
    $done = false;
    try {
        $conn->prepare('SELECT id FROM ars_bookings WHERE id = ? FOR UPDATE')->execute([(int)$pre['id']]);
        // Reem's own number for this approval: the same number always makes the same invoice, so a retry cannot bill twice.
        $requestId = preg_replace('/[^A-Za-z0-9:_-]/', '', mb_substr((string)($in['request_id'] ?? ''), 0, 80));
        // Already done (the answer was lost on the way back, and Reem asks again): answer with what was done then,
        // so Reem can finish the case. Nothing is recorded or billed again.
        if ($requestId !== '') {
            $prev = ars_adapter_find_by_idempotency($conn, (int)$pre['company_id'], 'invoice:extension:' . (int)$pre['id'] . ':reem:' . $requestId);
            if ($prev !== null) {
                $conn->rollBack();
                $done = true;
                $now = jarvis_rn_booking($conn, (int)$pre['id']);
                jarvis_api_send(['ok' => true, 'extended' => [
                    'already_done' => true,
                    'invoice_number' => $prev['document_number'] ?? null,
                    'total' => isset($prev['total_amount']) ? (float)$prev['total_amount'] : null,
                    'check_out' => (string)$now['check_out'],
                    'warning' => null,
                ]]);
            }
        }
        [$e, $b] = jarvis_rn_extension($conn, $in); // read again under the lock
        $cid = (int)$b['company_id'];
        // The person approved what the guest pays (expected_total, VAT included). Older callers send the amount
        // before VAT (expected_amount); either way, a figure other than the one approved is never billed.
        $v = jarvis_rn_vat($e, $b);
        if (isset($in['expected_total'])) {
            $expected = round((float)$in['expected_total'], 2);
            if (abs($expected - $v['total']) > 0.004) {
                jarvis_rn_fail('amount_changed', 'The extension comes to AED ' . number_format($v['total'], 2) . ' (VAT ' . $v['vat_mode'] . '), not the AED '
                    . number_format($expected, 2) . ' that was approved. Quote it again and approve the new amount.', 409, ['total' => $v['total'], 'amount' => $e['amount']]);
            }
        } else {
            $expected = round((float)($in['expected_amount'] ?? -1), 2);
            if (abs($expected - (float)$e['amount']) > 0.004) {
                jarvis_rn_fail('amount_changed', 'The extension is AED ' . number_format((float)$e['amount'], 2) . ', not the AED '
                    . number_format($expected, 2) . ' that was approved. Quote it again and approve the new amount.', 409, ['amount' => $e['amount']]);
            }
        }
        // Nights already on the Extend tab are never logged or billed again, even when the check-out was not moved.
        $over = $conn->prepare('SELECT extended_from, extended_to FROM ars_booking_extension_log
            WHERE booking_id = ? AND company_id = ? AND extended_from < ? AND extended_to > ? ORDER BY extended_from LIMIT 1');
        $over->execute([(int)$b['id'], $cid, $e['to'], $e['from']]);
        if ($o = $over->fetch(PDO::FETCH_ASSOC)) {
            jarvis_rn_fail('already_extended', 'The nights ' . $o['extended_from'] . ' to ' . $o['extended_to']
                . ' are already on this booking\'s Extend tab. Nothing was changed.', 409);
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

        // Leading " · " cut as whole characters (/u): a byte-wise ltrim() would split £ © ° « ± (they share the first
        // byte of "·") and the database would refuse the broken text.
        $note = preg_replace('/^[\s·]+/u', '', $note) ?? $note;

        // The Extend tab's own steps: record the period, bill it, then move the check-out to the log.
        $conn->prepare("INSERT INTO ars_booking_extension_log (booking_id, company_id, extended_from, extended_to, nights, rate_per_night, amount, note, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([(int)$b['id'], $cid, $e['from'], $e['to'], $e['nights'], $e['rate'], $e['amount'], mb_substr($note, 0, 255), $actorId]);
        $entryId = (int)$conn->lastInsertId();
        $r = ars_adapter_create_extension_invoice($conn, $b, [
            'user_id' => $actorId,
            'rate' => round((float)$e['rate'], 2),
            'amount' => round((float)$e['amount'], 2),
            'prior_check_out' => $e['from'],
            'new_check_out' => $e['to'],
            'update_booking_dates' => false,
            'idempotency_key' => 'invoice:extension:' . (int)$b['id'] . ($requestId !== '' ? ':reem:' . $requestId : ':log' . $entryId),
        ]);
        if (empty($r['success'])) {
            jarvis_rn_fail('invoice_failed', 'The extension invoice could not be made: ' . ($r['error'] ?? 'unknown error') . '. Nothing was changed.', 500);
        }
        if (!empty($r['replay'])) {
            // This approval was billed before (same request number): nothing new is recorded.
            if (empty($r['document_number']) && !empty($r['document_id'])) {
                $dn = $conn->prepare('SELECT document_number FROM ars_financial_documents WHERE id = ?');
                $dn->execute([(int)$r['document_id']]);
                $r['document_number'] = $dn->fetchColumn() ?: null;
            }
            jarvis_rn_fail('already_billed', 'This approval was already billed (' . ($r['document_number'] ?? 'invoice') . '). Nothing was changed.', 409,
                ['invoice_number' => $r['document_number'] ?? null]);
        }
        $conn->prepare('UPDATE ars_booking_extension_log SET document_id = ? WHERE id = ?')->execute([(int)($r['document_id'] ?? 0) ?: null, $entryId]);
        try {
            ars_recalc_booking_totals($conn, (int)$b['id']);
        } catch (Throwable $ignored) {
        }
        $sync = ars_sync_checkout_to_extension_log($conn, $b, $cid, $actorId);
        $conn->commit();
        $done = true;
    } finally {
        // An error thrown on the way (a refusal goes through jarvis_rn_fail(), which rolls back itself): undo it all.
        if (!$done && $conn->inTransaction()) {
            $conn->rollBack();
        }
    }
    jarvis_rn_activity($conn, $b, 'stay_extended', 'Stay extended to ' . $e['to'] . ' (' . $e['nights'] . ' nights, AED ' . number_format((float)$e['amount'], 2) . ')',
        $ref !== '' ? 'Payment reference ' . $ref : null, $actorId, ['entry_id' => $entryId, 'document_id' => $r['document_id'] ?? null]);
    // The audit log gets the same two lines the Extend tab writes (Recorded, then Billed), as the person who approved
    // it, marked "through Reem". Only after the extension stands; a failed audit write never undoes it.
    jarvis_rn_audit($conn, $b, $actorId, 'Recorded extension ' . $e['from'] . ' to ' . $e['to'] . ' (' . $e['nights'] . ' nights, AED '
        . number_format((float)$e['amount'], 2) . ') on booking ' . $b['booking_number'] . ' (through Reem)',
        ['extended_from' => $e['from'], 'extended_to' => $e['to'], 'nights' => $e['nights'], 'rate_per_night' => $e['rate'], 'amount' => $e['amount'],
            'payment_reference' => $ref !== '' ? $ref : null]);
    jarvis_rn_audit($conn, $b, $actorId, 'Billed extension ' . $e['from'] . ' to ' . $e['to'] . ' at AED ' . number_format((float)$e['rate'], 2)
        . '/night on booking ' . $b['booking_number'] . ' (through Reem)',
        ['entry_id' => $entryId, 'document_id' => $r['document_id'] ?? null, 'invoice_number' => $r['document_number'] ?? null,
            'rate_per_night' => $e['rate'], 'vat_mode' => $b['vat_mode'] ?? null]);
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

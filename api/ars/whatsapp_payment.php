<?php
/**
 * ARS payment from a "PAYMENT RECEIVED:" WhatsApp message. Not called directly: whatsapp.php (the one door,
 * one key) hands it the message in $text, the files in $files and the Idempotency-Key in $requestId.
 *
 *   PAYMENT RECEIVED:
 *   Booking No.: ARS-26-00294      (optional; without it the booking is found as below)
 *   Guest Name: ...                Unit No.: JVC-303
 *   Amount (AED): 2600             Payment Method: Bank transfer
 *   Payment Date: 24 Dec 2026      Reference: TRX 884512
 *   Received by / into: Emirates NBD Main      Notes: Full payment
 *
 * Nothing goes in the books. The payment is FILED AS WAITING in ars_wa_payments, the same list Reem's
 * WhatsApp agent uses (ARS -> WhatsApp payments); an admin opens the receipt there and taps Confirm
 * (recorded exactly as the booking page records a payment, under that admin) or Reject. The receipts
 * sent with the message are kept on the booking under Payment Receipts.
 *
 * Which booking: the Booking No. when the message has one; otherwise the guest's booking (name, or phone)
 * in that unit whose stay is within 90 days before / 60 days after the payment date. Exactly one has to
 * fit (when several do, the one that still owes at least this amount); otherwise nothing is filed and the
 * reply says why.
 *
 * Answers (all with "type": "payment"):
 *   {"ok": true, "payment": {"id": 7, "status": "waiting", "booking_number": "...", "amount": 2600.0, ...}}
 *   {"ok": true, "payment": null, "duplicate_of": "waiting #7"}      already filed or recorded: nothing new
 *   {"ok": false, "error": "...", "reasons": [...]}  (422)           not filed, and why
 */

declare(strict_types=1);

if (!defined('WA_ARS_ROUTED')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../modules/ars/includes/ars_helpers.php';
require_once __DIR__ . '/../../modules/ars/includes/ars_permissions.php';
require_once __DIR__ . '/../../modules/ars/includes/ars_whatsapp_booking.php';
require_once __DIR__ . '/../../modules/ars/includes/ars_wa_observer.php';

/** "Key: value" lines of the message, by what the key says. */
function wa_pay_parse(string $text): array
{
    $f = ['name' => '', 'phone' => '', 'unit' => '', 'amount' => '', 'method' => '', 'date' => '', 'reference' => '', 'into' => '', 'notes' => '', 'booking' => ''];
    foreach (preg_split('/\R/u', $text) as $line) {
        if (!preg_match('/^\s*([A-Za-z][A-Za-z0-9 .\/()#&-]*?)\s*:\s*(.*?)\s*$/u', $line, $m)) {
            continue;
        }
        $k = trim(preg_replace('/[^a-z]+/', ' ', strtolower($m[1])));
        $v = trim($m[2]);
        if ($v === '') {
            continue;
        }
        if (str_starts_with($k, 'booking')) $f['booking'] = $v;
        elseif (str_starts_with($k, 'guest name') || $k === 'name' || $k === 'guest') $f['name'] = $v;
        elseif (str_contains($k, 'phone')) $f['phone'] = $v;
        elseif (str_starts_with($k, 'unit')) $f['unit'] = $v;
        elseif (str_starts_with($k, 'amount')) $f['amount'] = $v;
        elseif (str_contains($k, 'method') || $k === 'paid by' || $k === 'mode') $f['method'] = $v;
        elseif (str_contains($k, 'date')) $f['date'] = $v;
        elseif (str_starts_with($k, 'ref')) $f['reference'] = $v;
        elseif (str_starts_with($k, 'received')) $f['into'] = $v;
        elseif (str_starts_with($k, 'note')) $f['notes'] = $v;
    }
    return $f;
}

function wa_pay_method(string $v): string
{
    $v = strtolower($v);
    if (preg_match('/cheque|check/', $v)) return 'cheque';
    if (preg_match('/bank|transfer|wire|iban|neft|swift/', $v)) return 'bank_transfer';
    if (preg_match('/cash/', $v)) return 'cash';
    if (preg_match('/card|visa|master|pos\b|tap/', $v)) return 'card';
    if (preg_match('/online|link|stripe|gateway/', $v)) return 'online';
    return '';
}

function wa_pay_date(string $v): ?string
{
    $v = trim($v);
    if (preg_match('#^(\d{1,2})\s*[/.-]\s*(\d{1,2})\s*[/.-]\s*(\d{2,4})$#', $v, $m)) {
        $y = (int)$m[3] < 100 ? 2000 + (int)$m[3] : (int)$m[3];
        return checkdate((int)$m[2], (int)$m[1], $y) ? sprintf('%04d-%02d-%02d', $y, $m[2], $m[1]) : null;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
        return $v === date('Y-m-d', strtotime($v) ?: 0) ? $v : null;
    }
    $t = strtotime($v);
    return $t ? date('Y-m-d', $t) : null;
}

/** Names compare as sets of words, titles dropped: "Mr. THAER FARHAN" fits "Thaer Mahmoud Farhan" (all of the shorter in the longer). */
function wa_pay_words(string $n): array
{
    $w = preg_split('/[^a-z]+/', strtolower($n), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return array_values(array_diff($w, ['mr', 'mrs', 'ms', 'miss', 'dr']));
}

function wa_pay_same_name(string $a, string $b): bool
{
    $x = wa_pay_words($a);
    $y = wa_pay_words($b);
    if (!$x || !$y) {
        return false;
    }
    [$short, $long] = count($x) <= count($y) ? [$x, $y] : [$y, $x];
    return count(array_diff($short, $long)) === 0 && (count($short) >= 2 || count($x) === count($y));
}

$cid = getArsCompanyId($conn);
$f = wa_pay_parse($text);
$why = [];

// Only the FIRST number of the line ("2600 (balance 400)" is 2600, not 2600400).
$amount = ($f['amount'] !== '' && preg_match('/\d[\d,]*(?:\.\d+)?/', $f['amount'], $am)) ? round((float)str_replace(',', '', $am[0]), 2) : 0.0;
if ($amount <= 0) {
    $why[] = 'The amount is missing or not more than zero.';
}
$method = wa_pay_method($f['method']);
if ($method === '') {
    $why[] = $f['method'] === '' ? 'Payment method is missing.' : 'Payment method "' . $f['method'] . '" is not one of bank transfer, cash, card, online, cheque.';
}
$today = date('Y-m-d');
$date = $f['date'] === '' ? $today : wa_pay_date($f['date']);
if ($date === null) {
    $why[] = 'The payment date "' . $f['date'] . '" is not a date.';
} elseif ($date > $today) {
    $why[] = 'The payment date is in the future.';
}
if ($f['unit'] === '') {
    $why[] = 'Unit number is missing.';
}
if ($f['booking'] === '' && $f['name'] === '' && $f['phone'] === '') {
    $why[] = 'Give the Booking No. or the guest name.';
}
if ($why) {
    wa_ars_refuse($why);
}

// Which booking.
$b = null;
$pendingReq = null;   // set when the guest's booking is still a request waiting on the page
if ($f['booking'] !== '') {
    $s = $conn->prepare("SELECT b.*, g.first_name, g.last_name, g.phone AS guest_phone, u.unit_number FROM ars_bookings b
        JOIN ars_guests g ON g.id = b.guest_id LEFT JOIN re_units u ON u.id = b.unit_id
        WHERE b.company_id = ? AND b.booking_number = ? AND b.status NOT IN ('cancelled', 'expired')");
    $s->execute([$cid, trim($f['booking'])]);
    $b = $s->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$b) {
        wa_ars_refuse(['No open booking with the number "' . $f['booking'] . '".']);
    }
    // The unit in the message has to be the unit of that booking.
    $unitOk = array_map(fn($u) => (int)$u['id'], ars_wa_booking_find_units($conn, $cid, $f['unit']));
    if (!in_array((int)$b['unit_id'], $unitOk, true)) {
        wa_ars_refuse(['Unit "' . $f['unit'] . '" is not the unit of booking ' . $b['booking_number'] . ' (' . $b['unit_number'] . ').']);
    }
} else {
    $units = ars_wa_booking_find_units($conn, $cid, $f['unit']);
    if (!$units) {
        wa_ars_refuse(['No short-term unit with the number "' . $f['unit'] . '".']);
    }
    $unitIds = array_map(fn($u) => (int)$u['id'], $units);
    $sql = "SELECT b.*, g.first_name, g.last_name, g.phone AS guest_phone, u.unit_number FROM ars_bookings b
        JOIN ars_guests g ON g.id = b.guest_id LEFT JOIN re_units u ON u.id = b.unit_id
        WHERE b.company_id = ? AND b.status NOT IN ('cancelled', 'expired')
          AND b.check_in <= DATE_ADD(?, INTERVAL 90 DAY) AND b.check_out >= DATE_SUB(?, INTERVAL 60 DAY)";
    $params = [$cid, $date, $date];
    if ($unitIds) {
        $sql .= ' AND b.unit_id IN (' . implode(',', array_fill(0, count($unitIds), '?')) . ')';
        $params = array_merge($params, $unitIds);
    }
    $s = $conn->prepare($sql . ' ORDER BY b.check_in DESC LIMIT 200');
    $s->execute($params);
    $cands = array_values(array_filter($s->fetchAll(PDO::FETCH_ASSOC), function ($r) use ($f) {
        $name = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));
        return ($f['name'] !== '' && wa_pay_same_name($f['name'], $name))
            || ($f['phone'] !== '' && ars_wa_same_phone((string)$r['guest_phone'], preg_replace('/\D+/', '', $f['phone'])));
    }));
    if (count($cands) > 1) {   // the one that still owes at least this amount
        $owing = array_values(array_filter($cands, fn($r) => ars_wa_balance($conn, $r)['balance'] - $amount > -0.004));
        if ($owing) {
            $cands = $owing;
        }
    }
    {
        // The booking message may have come just before and an admin has not confirmed it yet: the payment waits for it.
        // Looked at even when an older booking of the same guest fits, so the two are never mixed up.
        ars_wa_observer_ensure($conn);
        $rq = $conn->prepare("SELECT * FROM ars_wa_booking_requests WHERE company_id = ? AND status IN ('waiting', 'confirming')" . ($unitIds ? ' AND unit_id IN (' . implode(',', array_fill(0, count($unitIds), '?')) . ')' : '') . ' ORDER BY id DESC LIMIT 50');
        $rq->execute(array_merge([$cid], $unitIds ?: []));
        $reqs = array_values(array_filter($rq->fetchAll(PDO::FETCH_ASSOC), fn($r) => ($f['name'] !== '' && wa_pay_same_name($f['name'], (string)$r['guest_name']))
            || ($f['phone'] !== '' && $r['guest_phone'] && ars_wa_same_phone((string)$r['guest_phone'], preg_replace('/\D+/', '', $f['phone'])))));
        if ($reqs && $cands) {
            wa_ars_refuse(['This guest has a booking (' . implode(', ', array_map(fn($r) => $r['booking_number'] . ' ' . $r['check_in'] . ' to ' . $r['check_out'], array_slice($cands, 0, 3))) . ') and a booking request still waiting for an admin. Put the Booking No. in the message, or confirm the booking request first.']);
        }
        if (count($reqs) > 1 && !$cands) {
            wa_ars_refuse(['More than one booking request is waiting for this guest. Confirm them first, or put the Booking No. in the message.']);
        }
        if (count($reqs) === 1 && !$cands) {
            $pendingReq = $reqs[0];
            $b = ['id' => 0, 'booking_number' => null, 'guest_id' => 0, 'guest_phone' => (string)$pendingReq['guest_phone'],
                'first_name' => (string)$pendingReq['guest_name'], 'last_name' => '', 'unit_number' => (string)$pendingReq['unit_label'], 'company_id' => $cid];
        }
    }
    if (!$pendingReq && count($cands) === 0) {
        wa_ars_refuse(['No open booking found for "' . ($f['name'] ?: $f['phone']) . '"' . ($f['unit'] !== '' ? ' in unit ' . $f['unit'] : '') . ' around ' . $date . '. Put the Booking No. in the message.']);
    }
    if (!$pendingReq && count($cands) > 1) {
        wa_ars_refuse(['More than one booking fits (' . implode(', ', array_map(fn($r) => $r['booking_number'] . ' ' . $r['check_in'] . ' to ' . $r['check_out'], array_slice($cands, 0, 5))) . '). Put the Booking No. in the message.']);
    }
    if (!$pendingReq) {
        $b = $cands[0];
    }
}

ars_wa_observer_ensure($conn);

// Already filed or recorded: nothing new.
if ($requestId) {
    $d = $conn->prepare('SELECT id, status FROM ars_wa_payments WHERE request_id = ?');
    $d->execute([$requestId]);
    if ($row = $d->fetch(PDO::FETCH_ASSOC)) {
        wa_ars_send(['ok' => true, 'payment' => null, 'duplicate_of' => $row['status'] . ' #' . $row['id']]);
    }
}
$ref = mb_substr($f['reference'], 0, 120);
$keyCol = $pendingReq ? 'booking_request_id' : 'booking_id';
$keyVal = $pendingReq ? (int)$pendingReq['id'] : (int)$b['id'];
$d = $conn->prepare("SELECT id, status FROM ars_wa_payments
    WHERE {$keyCol} = ? AND amount = ? AND status IN ('waiting', 'confirmed')
      AND ((? <> '' AND reference_number = ?) OR (? = '' AND DATE(created_at) = CURDATE())) LIMIT 1");
$d->execute([$keyVal, $amount, $ref, $ref, $ref]);
if ($row = $d->fetch(PDO::FETCH_ASSOC)) {
    wa_ars_send(['ok' => true, 'payment' => null, 'duplicate_of' => $row['status'] . ' #' . $row['id']]);
}
if ($ref !== '' && !$pendingReq) {
    $d = $conn->prepare('SELECT id FROM ars_booking_payments WHERE booking_id = ? AND amount = ? AND reference_number = ? LIMIT 1');
    $d->execute([(int)$b['id'], $amount, $ref]);
    if ($id = $d->fetchColumn()) {
        wa_ars_send(['ok' => true, 'payment' => null, 'duplicate_of' => 'recorded payment #' . $id]);
    }
}

$bal = $pendingReq ? ['balance' => PHP_FLOAT_MAX] : ars_wa_balance($conn, $b);
if ($amount - $bal['balance'] > 0.004) {
    wa_ars_refuse(['AED ' . number_format($amount, 2) . ' is more than the balance of AED ' . number_format($bal['balance'], 2) . ' on ' . $b['booking_number'] . '.']);
}

// The receipts go on the booking now (Payment Receipts); the admin opens the first from the waiting list.
require_once __DIR__ . '/../../modules/ars/includes/ars_booking_attachments.php';
require_once __DIR__ . '/../../modules/ars/includes/ars_activity.php';
$attachmentId = null;
$kept = 0;
$problems = [];
foreach ($files as $file) {
    $file['jarvis'] = true;
    try {
        $up = $pendingReq
            ? ars_wa_observer_stash_file($pendingReq, $file)
            : ars_booking_attachment_upload($conn, $cid, (int)$b['id'], $file, null, 'payment_receipt', null);
    } catch (Throwable $e) {
        $up = ['success' => false, 'error' => 'could not be kept'];
    }
    if (!empty($up['success'])) {
        $kept++;
        $attachmentId = $attachmentId ?: ((int)($up['attachment']['id'] ?? 0) ?: null);
    } else {
        $problems[] = ($file['name'] ?? 'file') . ': ' . ($up['error'] ?? 'not kept');
    }
}

$noteParts = ['Via WA Observer'];
$noteParts[] = 'paid ' . $date . ($f['into'] !== '' ? ' into ' . $f['into'] : '');
if ($f['notes'] !== '') $noteParts[] = $f['notes'];
if ($f['name'] !== '') $noteParts[] = 'name in message: ' . $f['name'];
if ($kept === 0) $noteParts[] = 'no receipt attached';
if ($pendingReq) $noteParts[] = 'for the booking request of ' . $pendingReq['guest_name'] . ' (not confirmed yet)';
$note = mb_substr(implode('. ', $noteParts), 0, 500);
$phone = substr(preg_replace('/\D+/', '', (string)$b['guest_phone']), -20) ?: '0';

$conn->prepare("INSERT INTO ars_wa_payments (company_id, booking_id, booking_number, guest_id, wa_phone, amount, payment_method, reference_number, guest_note, attachment_id, request_id, payment_date, account_hint, booking_request_id, source)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'observer')")->execute([
    $cid, (int)$b['id'], $b['booking_number'], (int)$b['guest_id'], $phone, $amount, $method,
    $ref !== '' ? $ref : null, $note, $attachmentId, $requestId, $date, $f['into'] !== '' ? mb_substr($f['into'], 0, 160) : null,
    $pendingReq ? (int)$pendingReq['id'] : null,
]);
$id = (int)$conn->lastInsertId();
try {
    if (!$pendingReq) ars_booking_activity_log($conn, [
        'company_id' => $cid, 'booking_id' => (int)$b['id'], 'booking_number' => $b['booking_number'],
        'event_category' => 'payment', 'event_type' => 'payment_waiting_check',
        'title' => 'Payment of AED ' . number_format($amount, 2) . ' sent on WhatsApp (WA Observer), waiting for check',
        'new_value' => number_format($amount, 2, '.', ''), 'created_by' => null,
    ]);
} catch (Throwable $ignored) {
}

wa_ars_send(['ok' => true, 'payment' => [
    'id' => $id, 'status' => 'waiting', 'booking_number' => $b['booking_number'],
    'guest' => trim(($b['first_name'] ?? '') . ' ' . ($b['last_name'] ?? '')), 'unit' => $b['unit_number'],
    'amount' => $amount, 'method' => $method, 'payment_date' => $date, 'reference' => $ref ?: null,
    'receipts_kept' => $kept, 'receipt_problems' => $problems,
    'note' => $pendingReq ? 'Waiting for its booking to be confirmed first (ARS → WhatsApp payments → Bookings).' : 'Waiting for an admin to check it in ARS → WhatsApp payments. The balance does not change until then.',
]]);

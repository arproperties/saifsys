<?php
/**
 * ARS booking from a "NEW BOOKING:" WhatsApp message. Not called directly: whatsapp.php (the one door,
 * one key) hands it the message text in $text when the first line says NEW BOOKING.
 *
 * It is read by the same reader as the ARS "New booking from WhatsApp" page (ars_wa_booking_parse), checked
 * the same way (unit, free nights, same Airbnb code) and saved by the same function as the New reservation
 * page (ars_create_booking) at the admin's Confirm. Here nothing is booked: the checks run and the request waits.
 *
 * Answers (all with "type": "booking"):
 *   {"ok": true, "request": {"id": 5, "status": "waiting", ...}}   checked and waiting for an admin's Confirm
 *   {"ok": true, "request": null, "duplicate_of": "..."}            already waiting or booked: nothing new
 *   {"ok": false, "error": "...", "reasons": [...]}  (422)           refused, and why
 *
 * Duplicate = the same unit, the same nights and the same guest (phone or email) already has a booking that
 * is not cancelled or a request waiting, or a booking already carries the same Airbnb code. The booking, once
 * confirmed, has "Booked from WhatsApp (WA Observer)" in its internal notes.
 *
 * "Rate Type: Nightly" with "Rate (AED): 2600 (total)": when the rate line says "total", the amount is
 * taken as the stay's total, not per night.
 */

declare(strict_types=1);

if (!defined('WA_ARS_ROUTED')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../modules/ars/includes/ars_helpers.php';
require_once __DIR__ . '/../../modules/ars/includes/ars_availability.php';
require_once __DIR__ . '/../../modules/ars/includes/ars_permissions.php';
require_once __DIR__ . '/../../modules/ars/includes/ars_whatsapp_booking.php';
require_once __DIR__ . '/../../modules/ars/includes/ars_create_booking.php';
require_once __DIR__ . '/../../modules/ars/includes/ars_wa_observer.php';

$cid = getArsCompanyId($conn);
$parsed = ars_wa_booking_parse($text);
$f = $parsed['fields'];
$why = $parsed['errors'];

// No VAT unless the message says so (the paste page adds 5% by default; this door does not).
// "VAT: inclusive" = the amount already has VAT in it; "VAT: exclusive / 5% / added" = VAT is added on top.
$f['vat_mode'] = 'none';
if (preg_match('/^\s*vat[^:\r\n]*:\s*([^\r\n]*)/im', $text, $vm) && trim($vm[1]) !== '') {
    $v = strtolower(trim($vm[1]));
    if (preg_match('/^(none|no\b|nil|0\b|exempt|n\/a|-)/', $v)) $f['vat_mode'] = 'none';
    elseif (str_contains($v, 'incl')) $f['vat_mode'] = 'inclusive';
    else $f['vat_mode'] = 'exclusive';
}

// "Rate Type: Nightly / Rate (AED): 2600 /- (total)": the amount is the whole stay.
if ($f['pricing_mode'] === 'nightly' && $f['rate_override'] !== null
        && preg_match('/^\s*rate[^:\r\n]*:[^\r\n]*\btotal\b/im', $text)) {
    $f['pricing_mode'] = 'manual_total';
    $f['manual_total_amount'] = $f['rate_override'];
    $f['rate_override'] = null;
}

$unit = null;
if ($f['unit'] === '') {
    $why[] = 'Unit number is missing.';
} else {
    $units = ars_wa_booking_find_units($conn, $cid, $f['unit']);
    if (count($units) === 0) {
        $why[] = 'No short-term unit with the number "' . $f['unit'] . '".';
    } elseif (count($units) > 1) {
        $why[] = 'Unit "' . $f['unit'] . '" is in more than one building.';
    } else {
        $unit = $units[0];
    }
}
if ($f['phone'] === '' && $f['email'] === '') {
    $why[] = 'Guest phone or email is missing.';
}
if ($why) {
    wa_ars_refuse($why);
}

$guest = ars_wa_booking_find_guest($conn, $cid, $f['phone'], $f['email']);

// Already booked: the same unit, nights and guest, or the same Airbnb code. Nothing is created.
if ($guest) {
    $d = $conn->prepare("SELECT booking_number FROM ars_bookings
        WHERE company_id = ? AND unit_id = ? AND guest_id = ? AND check_in = ? AND check_out = ?
          AND status NOT IN ('cancelled', 'expired') LIMIT 1");
    $d->execute([$cid, (int)$unit['id'], (int)$guest['id'], $f['check_in'], $f['check_out']]);
    $dup = $d->fetchColumn();
    if ($dup) {
        wa_ars_send(['ok' => true, 'booking' => null, 'duplicate_of' => (string)$dup]);
    }
}
$conf = ars_wa_booking_conflicts($conn, (int)$unit['id'], $f['check_in'], $f['check_out'], $f['internal_notes']);
if ($conf['same_code']) {
    wa_ars_send(['ok' => true, 'booking' => null, 'duplicate_of' => implode(', ', $conf['same_code'])]);
}
if ($conf['unavailable']) {
    wa_ars_refuse(['Unit ' . $f['unit'] . ' is not free for these nights: ' . implode(', ', $conf['unavailable']) . '.']);
}
if (empty($unit['nightly_rate']) && $f['pricing_mode'] === 'nightly' && $f['rate_override'] === null) {
    wa_ars_refuse(['The unit has no default nightly rate and the message gives none.']);
}

// Not booked yet: the request waits for an admin on ARS → WhatsApp payments (one Confirm makes the booking).
ars_wa_observer_ensure($conn);
$phoneKey = substr(preg_replace('/\D+/', '', $f['phone']), -9);
$dupReq = $conn->prepare("SELECT id FROM ars_wa_booking_requests
    WHERE company_id = ? AND unit_id = ? AND check_in = ? AND check_out = ? AND status IN ('waiting', 'confirming')
      AND ((? <> '' AND REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(guest_phone, ' ', ''), '+', ''), '-', ''), '(', ''), ')', '') LIKE ?) OR (? <> '' AND guest_email = ?)) LIMIT 1");
$dupReq->execute([$cid, (int)$unit['id'], $f['check_in'], $f['check_out'], $phoneKey, '%' . $phoneKey, $f['email'], $f['email']]);
if ($dupId = $dupReq->fetchColumn()) {
    wa_ars_send(['ok' => true, 'request' => null, 'duplicate_of' => 'waiting booking #' . $dupId]);
}
if ($requestId) {
    $dupKey = $conn->prepare('SELECT id, status FROM ars_wa_booking_requests WHERE request_id = ?');
    $dupKey->execute([$requestId]);
    if ($row = $dupKey->fetch(PDO::FETCH_ASSOC)) {
        wa_ars_send(['ok' => true, 'request' => null, 'duplicate_of' => $row['status'] . ' booking #' . $row['id']]);
    }
}

$q = [
    'check_in' => $f['check_in'], 'check_out' => $f['check_out'],
    'num_guests' => $f['guests'], 'booking_source' => $f['booking_source'],
    'pricing_mode' => $f['pricing_mode'], 'vat_mode' => $f['vat_mode'],
    'deposit_amount' => $f['deposit_amount'], 'deposit_currency' => $f['deposit_currency'],
    'special_requests' => $f['special_requests'],
    'internal_notes' => trim($f['internal_notes'] . "\nBooked from WhatsApp (WA Observer)"),
];
if ($f['pricing_mode'] === 'nightly' && $f['rate_override'] !== null) $q['rate_override'] = $f['rate_override'];
if ($f['pricing_mode'] !== 'nightly' && $f['manual_total_amount'] !== null) $q['manual_total_amount'] = $f['manual_total_amount'];
if ($f['deposit_fx_rate'] !== null) $q['deposit_fx_rate'] = $f['deposit_fx_rate'];
if ($f['discount_type'] !== '') { $q['manual_discount_type'] = $f['discount_type']; $q['manual_discount_value'] = $f['discount_value']; }

$amountText = $f['pricing_mode'] !== 'nightly' && $f['manual_total_amount'] !== null
    ? 'AED ' . number_format((float)$f['manual_total_amount'], 2) . ' total'
    : ($f['rate_override'] !== null ? 'AED ' . number_format((float)$f['rate_override'], 2) . ' per night' : 'unit default rate');
$amountText .= ', VAT ' . ($f['vat_mode'] === 'inclusive' ? 'included' : ($f['vat_mode'] === 'exclusive' ? 'added' : 'none'));

$conn->prepare('INSERT INTO ars_wa_booking_requests
    (company_id, unit_id, unit_label, guest_name, guest_phone, guest_email, check_in, check_out, nights, num_guests, amount_text, payload, message_text, request_id)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
    $cid, (int)$unit['id'], mb_substr(trim(($unit['building_name'] ? $unit['building_name'] . ' ' : '') . $unit['unit_number']), 0, 80),
    mb_substr($f['guest_name'], 0, 200), $f['phone'] !== '' ? mb_substr($f['phone'], 0, 40) : null, $f['email'] !== '' ? mb_substr($f['email'], 0, 190) : null,
    $f['check_in'], $f['check_out'], (int)$f['nights'], $f['guests'] ?: null, mb_substr($amountText, 0, 160),
    json_encode($q, JSON_UNESCAPED_UNICODE), mb_substr($text, 0, 4000), $requestId,
]);
$reqId = (int)$conn->lastInsertId();
wa_ars_send(['ok' => true, 'request' => [
    'id'        => $reqId,
    'status'    => 'waiting',
    'unit'      => $f['unit'],
    'guest'     => $f['guest_name'],
    'check_in'  => $f['check_in'],
    'check_out' => $f['check_out'],
    'nights'    => $f['nights'],
    'amount'    => $amountText,
    'warnings'  => $parsed['warnings'],
    'note'      => 'Waiting for an admin to confirm it in ARS → WhatsApp payments. It is not on the calendar until then.',
]]);

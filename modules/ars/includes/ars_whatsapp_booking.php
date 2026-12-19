<?php
/**
 * ARS: read a "NEW BOOKING:" WhatsApp message into the fields of the New reservation form.
 *
 * ars_wa_booking_parse() is pure (no database): text in, fields + problems out.
 * Nothing here saves a booking. The page whatsapp_booking.php shows the result for a person to confirm,
 * then opens the New reservation form already filled in.
 */

/** Label as written in the message -> field. Labels are lower-cased, with "(…)" and punctuation removed. */
function ars_wa_booking_label_map(): array
{
    return [
        'guest name' => 'guest_name', 'guest' => 'guest_name', 'name' => 'guest_name',
        'guest phone' => 'phone', 'phone' => 'phone', 'mobile' => 'phone', 'whatsapp' => 'phone',
        'guest email' => 'email', 'email' => 'email',
        'unit no' => 'unit', 'unit number' => 'unit', 'unit' => 'unit', 'apartment' => 'unit',
        'check in' => 'check_in', 'checkin' => 'check_in', 'arrival' => 'check_in',
        'check out' => 'check_out', 'checkout' => 'check_out', 'departure' => 'check_out',
        'rate type' => 'rate_type',
        'rate' => 'rate', 'price' => 'rate', 'total' => 'total', 'monthly' => 'monthly',
        'no of guests' => 'guests', 'number of guests' => 'guests', 'guests' => 'guests',
        'security deposit' => 'deposit', 'deposit' => 'deposit',
        'source' => 'source',
        'vat' => 'vat',
        'discount' => 'discount', 'promo' => 'promo', 'promo code' => 'promo',
        'notes' => 'notes', 'note' => 'notes', 'remarks' => 'notes',
        'request' => 'request', 'requests' => 'request', 'special request' => 'request',
    ];
}

function ars_wa_booking_months(): array
{
    return ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
            'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
}

/** "16 Dec 2026, 3:00 PM" / "2026-12-16" / "16/12/2026" -> ['date' => 'Y-m-d' | null, 'time' => 'H:i' | null, 'year_missing' => bool] */
function ars_wa_booking_date(string $s): array
{
    $out = ['date' => null, 'time' => null, 'year_missing' => false];
    $s = trim($s);
    if (preg_match('/(\d{1,2}):(\d{2})\s*(am|pm)?/i', $s, $t)) {
        $h = (int)$t[1];
        $ap = strtolower($t[3] ?? '');
        if ($ap === 'pm' && $h < 12) $h += 12;
        if ($ap === 'am' && $h === 12) $h = 0;
        $out['time'] = sprintf('%02d:%02d', $h, (int)$t[2]);
        $s = trim(str_replace($t[0], '', $s));
    }
    $d = $m = $y = null;
    if (preg_match('/(\d{4})-(\d{1,2})-(\d{1,2})/', $s, $x)) {
        [$y, $m, $d] = [(int)$x[1], (int)$x[2], (int)$x[3]];
    } elseif (preg_match('/(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{2,4})/', $s, $x)) {
        [$d, $m, $y] = [(int)$x[1], (int)$x[2], (int)$x[3]];
        if ($y < 100) $y += 2000;
    } elseif (preg_match('/(\d{1,2})(?:st|nd|rd|th)?\s+([A-Za-z]{3,9})\.?,?\s*(\d{4})?/', $s, $x)) {
        $mi = ars_wa_booking_months()[strtolower(substr($x[2], 0, 3))] ?? null;
        if ($mi) {
            [$d, $m] = [(int)$x[1], $mi];
            $y = !empty($x[3]) ? (int)$x[3] : null;
        }
    }
    if ($d && $m && $y === null) {
        $out['year_missing'] = true;
        return $out;
    }
    if ($d && $m && $y && checkdate($m, $d, $y)) {
        $out['date'] = sprintf('%04d-%02d-%02d', $y, $m, $d);
    }
    return $out;
}

/** "5500.75", "AED 5,500.75", "N/A" -> float | null (N/A, none, nil, empty = null) */
function ars_wa_booking_number(string $s): ?float
{
    $s = trim($s);
    if ($s === '' || preg_match('/^(n\/?a|none|nil)\b/i', $s)) {
        return null;
    }
    if (!preg_match('/\d[\d,]*(?:\.\d+)?/', $s, $m)) {
        return null;
    }
    return (float)str_replace(',', '', $m[0]);
}

/**
 * @return array{fields: array, errors: string[], warnings: string[]}
 *   fields: guest_name, phone, email, unit, check_in, check_out, check_in_time, check_out_time, nights,
 *           guests, pricing_mode, rate_override, manual_total_amount, vat_mode, booking_source,
 *           deposit_amount, deposit_currency, deposit_fx_rate, discount_type, discount_value, promo_code,
 *           special_requests, internal_notes
 */
function ars_wa_booking_parse(string $text): array
{
    $errors = [];
    $warnings = [];
    $raw = [];
    $map = ars_wa_booking_label_map();

    foreach (preg_split('/\R/', $text) as $line) {
        $line = trim($line);
        if ($line === '' || !str_contains($line, ':')) continue;
        [$label, $value] = array_map('trim', explode(':', $line, 2));
        $key = strtolower(preg_replace('/\(.*?\)/', '', $label));
        $key = trim(preg_replace('/[^a-z ]+/', ' ', str_replace(['-', '.'], ' ', $key)));
        $key = preg_replace('/\s+/', ' ', $key);
        if ($key === 'new booking') continue;
        if (isset($map[$key])) {
            $raw[$map[$key]] = $value;
        }
    }

    $f = [
        'guest_name' => '', 'phone' => '', 'email' => '', 'unit' => '',
        'check_in' => null, 'check_out' => null, 'check_in_time' => null, 'check_out_time' => null, 'nights' => 0,
        'guests' => 1, 'pricing_mode' => 'nightly', 'rate_override' => null, 'manual_total_amount' => null,
        'vat_mode' => 'exclusive', 'booking_source' => 'direct',
        'deposit_amount' => 0.0, 'deposit_currency' => 'AED', 'deposit_fx_rate' => null,
        'discount_type' => '', 'discount_value' => 0.0, 'promo_code' => '',
        'special_requests' => '', 'internal_notes' => '',
    ];

    $f['guest_name'] = trim(preg_replace('/\s+/', ' ', $raw['guest_name'] ?? ''));
    $f['phone'] = preg_replace('/[^\d+]/', '', $raw['phone'] ?? '');
    $f['email'] = trim($raw['email'] ?? '');
    $f['unit'] = trim(preg_replace('/^(unit|apt|apartment|no)\.?\s*/i', '', $raw['unit'] ?? ''));

    foreach (['guest_name' => 'Guest name', 'phone' => 'Guest phone', 'unit' => 'Unit', 'check_in' => 'Check-in', 'check_out' => 'Check-out'] as $k => $label) {
        if (!isset($raw[$k]) || trim($raw[$k]) === '') $errors[] = "$label is missing.";
    }
    if ($f['email'] !== '' && !filter_var($f['email'], FILTER_VALIDATE_EMAIL)) {
        $warnings[] = 'The email "' . $f['email'] . '" does not look valid; it will be left out.';
        $f['email'] = '';
    }

    foreach (['check_in', 'check_out'] as $k) {
        if (!isset($raw[$k]) || trim($raw[$k]) === '') continue;
        $d = ars_wa_booking_date($raw[$k]);
        if ($d['date'] === null) {
            $errors[] = ($k === 'check_in' ? 'Check-in' : 'Check-out') . ' "' . $raw[$k] . '" is not a date I can read'
                . ($d['year_missing'] ? ' (no year).' : '.');
            continue;
        }
        $f[$k] = $d['date'];
        $f[$k . '_time'] = $d['time'];
    }
    if ($f['check_in'] && $f['check_out']) {
        if ($f['check_out'] <= $f['check_in']) {
            $errors[] = 'Check-out (' . $f['check_out'] . ') is not after check-in (' . $f['check_in'] . '). Check the year.';
        } else {
            $f['nights'] = (int)(new DateTime($f['check_in']))->diff(new DateTime($f['check_out']))->days;
        }
    }

    if (isset($raw['guests'])) {
        $n = (int)ars_wa_booking_number($raw['guests']);
        if ($n >= 1) $f['guests'] = $n; else $warnings[] = 'Number of guests not understood; 1 used.';
    }

    // Price: "Rate Type" says what the rate is; a "Total:" or "Monthly:" line works without it.
    $rt = strtolower(trim($raw['rate_type'] ?? ''));
    $rate = isset($raw['rate']) ? ars_wa_booking_number($raw['rate']) : null;
    if (isset($raw['total'])) { $rt = 'total'; $rate = ars_wa_booking_number($raw['total']); }
    if (isset($raw['monthly'])) { $rt = 'monthly'; $rate = ars_wa_booking_number($raw['monthly']); }
    if (isset($raw['rate']) && preg_match('/per\s+(night|month)/i', $raw['rate'], $pm) && $rt === '') {
        $rt = strtolower($pm[1]) === 'month' ? 'monthly' : 'nightly';
    }
    if ($rt === '' || str_contains($rt, 'night') || str_contains($rt, 'daily')) {
        $f['pricing_mode'] = 'nightly';
        $f['rate_override'] = $rate;
        if ($rate === null) $warnings[] = 'No rate given: the unit\'s default nightly rate will be used.';
    } elseif (str_contains($rt, 'month')) {
        $f['pricing_mode'] = 'monthly_package';
        $f['manual_total_amount'] = $rate;
        if ($rate === null) $errors[] = 'Monthly rate type needs an amount.';
    } elseif (str_contains($rt, 'total') || str_contains($rt, 'manual') || str_contains($rt, 'fixed')) {
        $f['pricing_mode'] = 'manual_total';
        $f['manual_total_amount'] = $rate;
        if ($rate === null) $errors[] = 'Total rate type needs an amount.';
    } else {
        $errors[] = 'Rate type "' . $raw['rate_type'] . '" is not Nightly, Monthly or Total.';
    }

    if (isset($raw['vat'])) {
        $f['vat_mode'] = str_contains(strtolower($raw['vat']), 'incl') ? 'inclusive' : 'exclusive';
    }

    $src = strtolower($raw['source'] ?? '');
    $f['booking_source'] = (str_contains($src, 'airbnb') || str_contains($src, 'air-bnb') || str_contains($src, 'air bnb')) ? 'airbnb' : 'direct';

    if (isset($raw['deposit'])) {
        $amt = ars_wa_booking_number($raw['deposit']);
        if ($amt !== null) {
            $f['deposit_amount'] = $amt;
            if (preg_match('/\b(usd|eur)\b/i', $raw['deposit'], $cm)) {
                $f['deposit_currency'] = strtoupper($cm[1]);
                if (preg_match('/@\s*(\d+(?:\.\d+)?)/', $raw['deposit'], $rm)) {
                    $f['deposit_fx_rate'] = (float)$rm[1];
                } else {
                    $errors[] = 'Deposit in ' . $f['deposit_currency'] . ' needs the rate, e.g. "200 USD @ 3.67".';
                }
            }
            if (preg_match('/\+/', $raw['deposit'])) {
                $warnings[] = 'Deposit looks like several payments; enter the total here and record the parts on the booking.';
            }
        }
    }

    if (isset($raw['discount'])) {
        $v = ars_wa_booking_number($raw['discount']);
        if ($v !== null) {
            $f['discount_type'] = str_contains($raw['discount'], '%') ? 'percentage' : 'fixed';
            $f['discount_value'] = $v;
        }
    }
    $f['promo_code'] = strtoupper(trim($raw['promo'] ?? ''));
    if ($f['promo_code'] !== '') {
        $warnings[] = 'Promo code ' . $f['promo_code'] . ' is not applied automatically; add it on the form.';
    }

    $f['special_requests'] = trim($raw['request'] ?? '');
    $f['internal_notes'] = trim($raw['notes'] ?? '');

    return ['fields' => $f, 'errors' => $errors, 'warnings' => $warnings];
}

/** Split "Roberto" / "John Smith" -> [first, last]. The guest form needs both; a one-word name gets "-". */
function ars_wa_booking_split_name(string $name): array
{
    $parts = preg_split('/\s+/', trim($name), 2);
    return [$parts[0] ?? '', ($parts[1] ?? '') !== '' ? $parts[1] : '-'];
}

/** Same phone = same last 9 digits (as the guest quick-add does). Returns the guest row or null. */
function ars_wa_booking_find_guest(PDO $conn, int $companyId, string $phone, string $email): ?array
{
    $digits = preg_replace('/\D+/', '', $phone);
    $last9 = strlen($digits) >= 7 ? substr($digits, -9) : '';
    if ($last9 === '' && $email === '') return null;
    $st = $conn->prepare('SELECT id, first_name, last_name, phone, email, is_active FROM ars_guests WHERE company_id = ?');
    $st->execute([$companyId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $g) {
        $gd = preg_replace('/\D+/', '', (string)$g['phone']);
        if (($last9 !== '' && strlen($gd) >= 7 && substr($gd, -9) === $last9)
            || ($email !== '' && strcasecmp((string)$g['email'], $email) === 0)) {
            return $g;
        }
    }
    return null;
}

/** Units of this company that match the number: [] none, [row] one, several = ambiguous. */
function ars_wa_booking_find_units(PDO $conn, int $companyId, string $unitNo): array
{
    [$where, $params] = ars_short_term_units_where($companyId, 'u');
    $st = $conn->prepare("SELECT u.id, u.unit_number, u.nightly_rate, b.name AS building_name
        FROM re_units u LEFT JOIN re_buildings b ON b.id = u.building_id
        WHERE {$where} AND u.unit_number = ? ORDER BY b.name");
    $st->execute(array_merge($params, [$unitNo]));
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** Bookings that already hold some of these nights in the unit, or carry the same Airbnb code in their notes. */
function ars_wa_booking_conflicts(PDO $conn, int $unitId, string $in, string $out, string $notes): array
{
    $avail = ars_check_availability($conn, $unitId, $in, $out);
    $labels = $avail['available'] ? [] : array_map(fn($c) => $c['label'], $avail['conflicts']);
    $dup = [];
    if (preg_match('/\b(H[A-Z0-9]{9})\b/', $notes, $m)) {
        $st = $conn->prepare("SELECT id, booking_number FROM ars_bookings WHERE internal_notes LIKE ? LIMIT 3");
        $st->execute(['%' . $m[1] . '%']);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $dup[] = $r['booking_number'] . ' (code ' . $m[1] . ')';
    }
    return ['unavailable' => $labels, 'same_code' => $dup];
}

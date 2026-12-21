<?php
/**
 * ARS: book from a WhatsApp "NEW BOOKING:" message sent by a staff number.
 *
 * The message arrives at assist_rent_wa.php (Reem forwards it). Only the phone numbers saved on the Rent chat leads page
 * ("Booking numbers" tab) may book; a message from any other number is ignored. The text is read by the same reader as the
 * paste page (ars_wa_booking_parse), checked the same way (unit, free nights, same Airbnb code), and saved by the same
 * function as the New reservation page (ars_create_booking). The reply says what was booked, or what is wrong.
 */

require_once __DIR__ . '/ars_helpers.php';
require_once __DIR__ . '/ars_permissions.php';
require_once __DIR__ . '/ars_availability.php';
require_once __DIR__ . '/ars_whatsapp_booking.php';
require_once __DIR__ . '/ars_create_booking.php';

function ars_wa_staff_ensure_table(PDO $conn): void
{
    $conn->exec("CREATE TABLE IF NOT EXISTS ars_wa_booking_staff (
        id INT AUTO_INCREMENT PRIMARY KEY,
        company_id INT NOT NULL,
        phone VARCHAR(30) NOT NULL,
        name VARCHAR(100) NOT NULL DEFAULT '',
        created_by INT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_company_phone (company_id, phone)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** @return list<array{id:int,phone:string,name:string,created_at:string}> */
function ars_wa_staff_list(PDO $conn, int $companyId): array
{
    ars_wa_staff_ensure_table($conn);
    $st = $conn->prepare('SELECT id, phone, name, created_at FROM ars_wa_booking_staff WHERE company_id = ? ORDER BY name, phone');
    $st->execute([$companyId]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** Returns an error text, or '' when saved. */
function ars_wa_staff_add(PDO $conn, int $companyId, string $phone, string $name, ?int $userId): string
{
    ars_wa_staff_ensure_table($conn);
    $digits = preg_replace('/\D+/', '', $phone);
    if (strlen($digits) < 9 || strlen($digits) > 15) {
        return 'Type the phone number with its country code, for example 971501234567.';
    }
    $name = trim(preg_replace('/\s+/', ' ', $name));
    if ($name === '') {
        return 'Type the name of the person.';
    }
    $st = $conn->prepare('INSERT IGNORE INTO ars_wa_booking_staff (company_id, phone, name, created_by) VALUES (?, ?, ?, ?)');
    $st->execute([$companyId, $digits, mb_substr($name, 0, 100), $userId]);
    return $st->rowCount() === 0 ? 'That number is already on the list.' : '';
}

function ars_wa_staff_remove(PDO $conn, int $companyId, int $id): void
{
    ars_wa_staff_ensure_table($conn);
    $conn->prepare('DELETE FROM ars_wa_booking_staff WHERE id = ? AND company_id = ?')->execute([$id, $companyId]);
}

/** The staff row for this WhatsApp number (same last 9 digits), or null when the number may not book. */
function ars_wa_staff_find(PDO $conn, string $phone): ?array
{
    ars_wa_staff_ensure_table($conn);
    $digits = preg_replace('/\D+/', '', $phone);
    if (strlen($digits) < 9) {
        return null;
    }
    $last9 = substr($digits, -9);
    $st = $conn->prepare('SELECT id, company_id, phone, name FROM ars_wa_booking_staff WHERE RIGHT(phone, 9) = ? LIMIT 1');
    $st->execute([$last9]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Does this text start a booking message? */
function ars_wa_booking_is_message(string $text): bool
{
    return (bool)preg_match('/^\s*new\s+booking\b/i', $text);
}

/** "Not booked" reply with the reasons, one per line. */
function ars_wa_booking_refusal(array $why): string
{
    return "Not booked:\n- " . implode("\n- ", array_values(array_unique($why))) . "\nFix it and send the message again.";
}

/**
 * Book it. Returns the text to send back. $staff is the row from ars_wa_staff_find().
 * Nothing is saved unless every check passes.
 */
function ars_wa_booking_book(PDO $conn, array $staff, string $text): string
{
    $companyId = (int)$staff['company_id'];
    $parsed = ars_wa_booking_parse($text);
    $f = $parsed['fields'];
    $why = $parsed['errors'];

    $unit = null;
    if ($f['unit'] === '') {
        $why[] = 'Unit number is missing.';
    } else {
        $units = ars_wa_booking_find_units($conn, $companyId, $f['unit']);
        if (count($units) === 0) {
            $why[] = 'No short-term unit with the number "' . $f['unit'] . '".';
        } elseif (count($units) > 1) {
            $why[] = 'Unit "' . $f['unit'] . '" is in more than one building (' . implode(', ', array_column($units, 'building_name')) . ').';
        } else {
            $unit = $units[0];
        }
    }
    if ($f['phone'] === '' && $f['email'] === '') {
        $why[] = 'Guest phone or email is missing.';
    }
    if ($unit && $f['check_in'] && $f['check_out'] && $f['nights'] > 0) {
        $conf = ars_wa_booking_conflicts($conn, (int)$unit['id'], $f['check_in'], $f['check_out'], $f['internal_notes']);
        if ($conf['unavailable']) {
            $why[] = 'Unit ' . $f['unit'] . ' is not free for these nights: ' . implode(', ', $conf['unavailable']);
        }
        if ($conf['same_code']) {
            $why[] = 'A booking with this Airbnb code already exists: ' . implode(', ', $conf['same_code']);
        }
    }
    if ($unit && empty($unit['nightly_rate']) && $f['pricing_mode'] === 'nightly' && $f['rate_override'] === null) {
        $why[] = 'The unit has no default nightly rate and the message gives none.';
    }
    if ($why) {
        return ars_wa_booking_refusal($why);
    }

    $newGuestId = 0;
    try {
        $guest = ars_wa_booking_find_guest($conn, $companyId, $f['phone'], $f['email']);
        if ($guest) {
            $guestId = (int)$guest['id'];
            if (empty($guest['is_active'])) {
                $conn->prepare('UPDATE ars_guests SET is_active = 1 WHERE id = ? AND company_id = ?')->execute([$guestId, $companyId]);
            }
        } else {
            [$fn, $ln] = ars_wa_booking_split_name($f['guest_name']);
            $conn->prepare('INSERT INTO ars_guests (company_id, first_name, last_name, email, phone) VALUES (?, ?, ?, ?, ?)')
                ->execute([$companyId, mb_substr($fn, 0, 100), mb_substr($ln, 0, 100), $f['email'] !== '' ? $f['email'] : null, $f['phone'] !== '' ? $f['phone'] : null]);
            $guestId = $newGuestId = (int)$conn->lastInsertId();
        }

        $note = trim($f['internal_notes'] . "\nBooked from WhatsApp by " . $staff['name'] . ' (' . $staff['phone'] . ')');
        $in = [
            'unit_id' => (int)$unit['id'], 'guest_id' => $guestId,
            'check_in' => $f['check_in'], 'check_out' => $f['check_out'],
            'num_guests' => $f['guests'], 'booking_source' => $f['booking_source'],
            'pricing_mode' => $f['pricing_mode'], 'vat_mode' => $f['vat_mode'],
            'deposit_amount' => $f['deposit_amount'], 'deposit_currency' => $f['deposit_currency'],
            'special_requests' => $f['special_requests'], 'internal_notes' => $note,
        ];
        if ($f['pricing_mode'] === 'nightly' && $f['rate_override'] !== null) $in['rate_override'] = $f['rate_override'];
        if ($f['pricing_mode'] !== 'nightly' && $f['manual_total_amount'] !== null) $in['manual_total_amount'] = $f['manual_total_amount'];
        if ($f['deposit_fx_rate'] !== null) $in['deposit_fx_rate'] = $f['deposit_fx_rate'];
        if ($f['discount_type'] !== '') { $in['manual_discount_type'] = $f['discount_type']; $in['manual_discount_value'] = $f['discount_value']; }

        $made = ars_create_booking($conn, $companyId, $in, null, getArsSettings($conn, $companyId));
    } catch (Throwable $e) {
        error_log('ARS WhatsApp auto booking: ' . $e->getMessage());
        $made = ['ok' => false, 'error' => 'Something went wrong on the server.', 'booking_id' => null];
    }

    if (empty($made['ok'])) {
        if ($newGuestId > 0) { // do not leave a guest behind for a booking that was not made
            $conn->prepare('DELETE FROM ars_guests WHERE id = ? AND company_id = ?')->execute([$newGuestId, $companyId]);
        }
        return ars_wa_booking_refusal([(string)($made['error'] ?? 'The booking was not created.')]);
    }

    $row = $conn->prepare('SELECT booking_number, total_amount FROM ars_bookings WHERE id = ?');
    $row->execute([(int)$made['booking_id']]);
    $b = $row->fetch(PDO::FETCH_ASSOC) ?: [];
    return 'Booked ' . ($made['booking_number'] ?? $b['booking_number'] ?? ('#' . $made['booking_id']))
        . ': Unit ' . $f['unit'] . ', ' . date('d M Y', strtotime($f['check_in'])) . ' to ' . date('d M Y', strtotime($f['check_out']))
        . ' (' . $f['nights'] . ' nights), ' . $f['guest_name']
        . (isset($b['total_amount']) ? ', total AED ' . number_format((float)$b['total_amount'], 2) : '') . '.';
}

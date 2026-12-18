<?php
/**
 * ARS moves for the staff app (api/mobile/moves): which move-ins and move-outs are coming up,
 * and one move's checklist, photos and videos in the shape the phone needs.
 *
 * The data is the saifsys move inspection itself (ars_move_inspection.php) - nothing is copied.
 * What a staff member ticks or uploads is what the office sees on the booking's move-in / move-out page.
 */

declare(strict_types=1);

/** Ready-for-move-in bookings are listed this many days ahead; finished moves stay listed this many days back. */
const ASM_DAYS_BACK = 2;
const ASM_DAYS_AHEAD = 7;

/**
 * What staff can work on, open ones first:
 *  - move-in:  confirmed bookings arriving from 2 days ago to a week ahead (late ones are marked), plus guests checked in
 *              within the last days
 *  - move-out: guests leaving from 2 days ago to a week ahead, plus guests checked out in the last days
 * A move whose inspection staff already submitted drops to the end of the list.
 *
 * @return list<array<string,mixed>>
 */
function asm_list(PDO $conn, int $companyId): array
{
    ars_move_inspection_ensure_schema($conn);
    $today = date('Y-m-d');
    $back = date('Y-m-d', strtotime('-' . ASM_DAYS_BACK . ' days'));
    $ahead = date('Y-m-d', strtotime('+' . ASM_DAYS_AHEAD . ' days'));
    $stmt = $conn->prepare("
        SELECT b.id, b.guest_id, b.booking_number, b.status, b.check_in, b.check_out,
               g.first_name, g.last_name, u.unit_number, bl.name AS building_name
        FROM ars_bookings b
        LEFT JOIN ars_guests g ON g.id = b.guest_id
        LEFT JOIN re_units u ON u.id = b.unit_id
        LEFT JOIN re_buildings bl ON bl.id = u.building_id
        WHERE b.company_id = :c
          AND (
                (b.status = 'confirmed' AND b.check_in BETWEEN :back0 AND :ahead1)
             OR (b.status = 'checked_in' AND b.check_in >= :back1)
             OR (b.status = 'checked_in' AND b.check_out BETWEEN :back3 AND :ahead2)
             OR (b.status IN ('checked_out', 'completed') AND b.check_out >= :back2)
          )
    ");
    $stmt->execute(['c' => $companyId, 'back0' => $back, 'ahead1' => $ahead, 'back1' => $back, 'back3' => $back, 'ahead2' => $ahead, 'back2' => $back]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
        $types = [];
        if ($b['status'] === 'confirmed' || ($b['status'] === 'checked_in' && $b['check_in'] >= $back)) {
            $types[] = 'in';
        }
        if (in_array($b['status'], ['checked_in', 'checked_out', 'completed'], true) && $b['check_out'] >= $back && $b['check_out'] <= $ahead) {
            $types[] = 'out';
        }
        foreach ($types as $type) {
            $day = (string)($type === 'out' ? $b['check_out'] : $b['check_in']);
            $insp = ars_move_inspection_find($conn, $companyId, (int)$b['id'], $type);
            $progress = $insp ? ars_move_inspection_progress($conn, (int)$insp['id']) : null;
            $out[] = [
                'booking_id' => (int)$b['id'],
                'type' => $type,
                'booking_number' => (string)$b['booking_number'],
                'unit' => (string)$b['unit_number'],
                'building' => (string)$b['building_name'],
                'guest' => trim($b['first_name'] . ' ' . $b['last_name']),
                'date' => $day,
                'late' => $day < $today && !($insp && $insp['status'] === 'completed'),
                'status' => $insp ? (string)$insp['status'] : 'not_started',
                'done' => $progress ? $progress['done'] : 0,
                'total' => $progress ? $progress['total'] : 0,
            ];
        }
    }
    usort($out, static function (array $a, array $b): int {
        $open = static fn(array $m): int => $m['status'] === 'completed' ? 1 : 0;
        return [$open($a), $a['date'], $a['unit']] <=> [$open($b), $b['date'], $b['unit']];
    });
    return $out;
}

/**
 * Every guest who is checked in, for "Move out another unit": the list above only shows guests whose planned check-out is
 * near, so a guest leaving early (or a stay the office has not closed) is not in it. Staff pick the unit here instead.
 * Opening one makes the same move-out inspection as from the list; nothing about the booking changes.
 *
 * @return list<array<string,mixed>>
 */
function asm_pick_out(PDO $conn, int $companyId): array
{
    $stmt = $conn->prepare("
        SELECT b.id, b.booking_number, b.check_out, g.first_name, g.last_name, u.unit_number, bl.name AS building_name
        FROM ars_bookings b
        LEFT JOIN ars_guests g ON g.id = b.guest_id
        LEFT JOIN re_units u ON u.id = b.unit_id
        LEFT JOIN re_buildings bl ON bl.id = u.building_id
        WHERE b.company_id = ? AND b.status = 'checked_in'
        ORDER BY bl.name, u.unit_number, b.id
    ");
    $stmt->execute([$companyId]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
        $out[] = [
            'booking_id' => (int)$b['id'],
            'booking_number' => (string)$b['booking_number'],
            'unit' => (string)$b['unit_number'],
            'building' => (string)$b['building_name'],
            'guest' => trim($b['first_name'] . ' ' . $b['last_name']),
            'check_out' => (string)$b['check_out'],
        ];
    }
    return $out;
}

/** The booking (of this company) with the fields shown on the card, or null. */
function asm_booking(PDO $conn, int $companyId, int $bookingId): ?array
{
    $stmt = $conn->prepare("
        SELECT b.id, b.guest_id, b.booking_number, b.status, b.check_in, b.check_out,
               g.first_name, g.last_name, u.unit_number, bl.name AS building_name
        FROM ars_bookings b
        LEFT JOIN ars_guests g ON g.id = b.guest_id
        LEFT JOIN re_units u ON u.id = b.unit_id
        LEFT JOIN re_buildings bl ON bl.id = u.building_id
        WHERE b.id = ? AND b.company_id = ?
    ");
    $stmt->execute([$bookingId, $companyId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * One move: the inspection (made from the checklist template on first open) with its items,
 * photos and videos. Null when the booking is not this company's.
 *
 * @return array<string,mixed>|null
 */
function asm_detail(PDO $conn, int $companyId, int $bookingId, string $type, ?int $userId, bool $create = true): ?array
{
    $b = asm_booking($conn, $companyId, $bookingId);
    if (!$b) {
        return null;
    }
    $insp = $create
        ? ars_move_inspection_get_or_create($conn, $companyId, $bookingId, $type, $userId)
        : ars_move_inspection_find($conn, $companyId, $bookingId, $type);
    if (!$insp) {
        return null;
    }
    $id = (int)$insp['id'];
    $items = [];
    foreach (ars_move_inspection_items($conn, $id) as $it) {
        $items[] = [
            'id' => (int)$it['id'],
            'section' => (string)($it['section_name'] ?? ''),
            'name' => (string)$it['item_name'],
            'description' => (string)($it['item_description'] ?? ''),
            'required' => (int)$it['is_required'] === 1,
            'done' => (int)$it['is_completed'] === 1,
            'remarks' => (string)($it['remarks'] ?? ''),
            'by' => (string)($it['completed_by_name'] ?? ''),
            'at' => (string)($it['completed_at'] ?? ''),
            'photo_item' => ars_move_inspection_is_photo_item((string)$it['item_name']),
        ];
    }
    $photos = array_map(static fn(array $p): array => [
        'id' => (int)$p['id'], 'name' => (string)$p['original_name'], 'by' => (string)($p['uploaded_by_name'] ?? ''),
        'at' => (string)$p['created_at'],
    ], ars_move_inspection_photos($conn, $id));
    $videos = array_map(static fn(array $v): array => [
        'id' => (int)$v['id'], 'name' => (string)$v['original_name'], 'size' => (int)$v['file_size'],
        'by' => (string)($v['uploaded_by_name'] ?? ''), 'at' => (string)$v['created_at'],
    ], ars_move_inspection_videos($conn, $id));

    return [
        'booking_id' => $bookingId,
        'type' => $type,
        'booking_number' => (string)$b['booking_number'],
        'unit' => (string)$b['unit_number'],
        'building' => (string)$b['building_name'],
        'guest' => trim($b['first_name'] . ' ' . $b['last_name']),
        'date' => (string)($type === 'out' ? $b['check_out'] : $b['check_in']),
        'status' => (string)$insp['status'],
        'completed_by' => (string)($insp['completed_by_name'] ?? ''),
        'completed_at' => (string)($insp['completed_at'] ?? ''),
        'notes' => (string)($insp['notes'] ?? ''),
        'guest_id' => (int)$b['guest_id'],
        'guest_doc' => asm_guest_id($conn, $companyId, (int)$b['guest_id']),
        'items' => $items,
        'photos' => $photos,
        'videos' => $videos,
        'progress' => ars_move_inspection_progress($conn, $id),
        'chunk_size' => ars_move_inspection_video_chunk_size(),
        'checkout' => $type === 'out' ? asm_checkout_info($conn, $companyId, $bookingId, $insp) : null,
        'checkin' => $type === 'in' ? asm_checkin_info($conn, $companyId, $bookingId, $insp) : null,
    ];
}

/**
 * What the app shows after a move-out checklist is submitted: whether the guest can be checked out now, and the keys to
 * count back. Only for a guest who is still checked in; a long stay (or a unit set to use the move-out process) needs
 * the key return, which this records in the same table as the saifsys Move-Out page.
 *
 * @return array<string,mixed>
 */
function asm_checkout_info(PDO $conn, int $companyId, int $bookingId, array $insp): array
{
    require_once __DIR__ . '/ars_move_process.php';
    $b = amp_booking($conn, $companyId, $bookingId);
    $status = (string)($b['status'] ?? '');
    $today = (new DateTime('now', new DateTimeZone('Asia/Dubai')))->format('Y-m-d');
    $keys = [];
    foreach (amp_keys($conn, $companyId, $bookingId) as $k) {
        if ((int)$k['quantity'] > 0) {
            $keys[] = ['id' => (int)$k['id'], 'label' => (string)$k['key_label'], 'quantity' => (int)$k['quantity'],
                       'returned' => $k['returned_qty'] === null ? null : (int)$k['returned_qty'], 'card' => (string)($k['card_numbers'] ?? '')];
        }
    }
    $needsKeys = $b && amp_ready($conn) && amp_process_on($conn, $companyId, $b, 'out');
    return [
        'done' => in_array($status, ['checked_out', 'completed'], true),
        'can' => $status === 'checked_in' && ($insp['status'] ?? '') === 'completed',
        'actual' => (string)($b['actual_check_out'] ?? ''),
        'early' => !empty($b['is_early_checkout']),
        'needs_keys' => $needsKeys,
        'keys' => $needsKeys ? $keys : [],
        'today' => $today,
        'check_in' => (string)($b['check_in'] ?? ''),
    ];
}

/**
 * The guest has left: record the key return (when the stay needs it) and check the guest out on the given day, the same
 * way the booking page does. Money, damages and charges, the inspection report and the deposit are left to the office.
 *
 * @param array<string,mixed> $body  move_out_date (default today), keys {id: returned quantity}, ack_partial
 * @return array{ok:bool,error?:string,result?:array<string,mixed>}
 */
function asm_out_finish(PDO $conn, int $companyId, int $bookingId, ?int $userId, string $staffName, array $body): array
{
    require_once __DIR__ . '/ars_move_process.php';
    require_once __DIR__ . '/ars_checkout.php';
    $b = amp_booking($conn, $companyId, $bookingId);
    if (!$b) {
        return ['ok' => false, 'error' => 'That booking is not there any more.'];
    }
    if ($b['status'] !== 'checked_in') {
        return ['ok' => false, 'error' => 'The guest is ' . str_replace('_', ' ', (string)$b['status']) . ', not checked in.'];
    }
    $insp = ars_move_inspection_find($conn, $companyId, $bookingId, 'out');
    if (!$insp || $insp['status'] !== 'completed') {
        return ['ok' => false, 'error' => 'Submit the move-out checklist first.'];
    }
    $today = (new DateTime('now', new DateTimeZone('Asia/Dubai')))->format('Y-m-d');
    $date = trim((string)($body['move_out_date'] ?? '')) ?: $today;
    $d = DateTime::createFromFormat('Y-m-d', $date);
    if (!$d || $d->format('Y-m-d') !== $date) {
        return ['ok' => false, 'error' => 'Choose a valid check-out date.'];
    }
    if ($date > $today) {
        return ['ok' => false, 'error' => 'The check-out date cannot be in the future. Check the guest out on the day they leave.'];
    }
    if ($date < (string)$b['check_in']) {
        return ['ok' => false, 'error' => 'The check-out date cannot be before check-in (' . $b['check_in'] . ').'];
    }

    if (amp_ready($conn) && amp_process_on($conn, $companyId, $b, 'out')) {
        $rec = amp_record($conn, $companyId, $bookingId, 'out');
        if (!$rec) {
            $st = amp_start($conn, $companyId, $b, 'out', $userId);
            if (!$st['ok']) {
                return ['ok' => false, 'error' => $st['error']];
            }
            $rec = amp_record($conn, $companyId, $bookingId, 'out');
        }
        if ($rec && empty($rec['keys_returned'])) {
            $returned = (array)($body['keys'] ?? []);
            $u = $conn->prepare('UPDATE ars_move_keys SET returned_qty = ? WHERE id = ? AND company_id = ? AND booking_id = ?');
            foreach ($returned as $kid => $v) {
                $v = trim((string)$v);
                if ($v !== '' && (!ctype_digit($v) || (int)$v > 99)) {
                    return ['ok' => false, 'error' => 'Enter a returned quantity from 0 to 99.'];
                }
                $u->execute([$v === '' ? null : (int)$v, (int)$kid, $companyId, $bookingId]);
            }
            $ks = amp_keys_summary(amp_keys($conn, $companyId, $bookingId));
            if ($ks['pending']) {
                return ['ok' => false, 'error' => 'Enter how many of each key and card came back (0 if none).'];
            }
            if ($ks['missing'] && empty($body['ack_partial'])) {
                return ['ok' => false, 'error' => 'Not everything was returned (' . implode(', ', $ks['missing']) . '). Confirm the partial return to continue.', 'partial' => true];
            }
            $conn->prepare('UPDATE ars_move_outs SET keys_returned = 1, keys_returned_at = NOW(), keys_returned_by = ?, keys_partial_ack = ?, move_out_date = ? WHERE id = ? AND company_id = ?')
                ->execute([$userId, $ks['missing'] ? 1 : 0, $date, (int)$rec['id'], $companyId]);
            amp_log($conn, $companyId, $b, 'move_out_keys', 'Keys & access returned (staff app)', $ks['missing'] ? 'Outstanding: ' . implode(', ', $ks['missing']) : '', $userId);
        }
    }

    $audit = static function (string $action, string $summary) use ($companyId, $bookingId, $userId, $b, $staffName): void {
        try {
            require_once dirname(__DIR__, 3) . '/includes/AuditService.php';
            AuditService::logEvent([
                'action' => $action, 'module' => 'ars', 'company_id' => $companyId, 'object_type' => 'ars_bookings',
                'object_id' => (string)$bookingId, 'object_ref' => (string)($b['booking_number'] ?? ('Booking #' . $bookingId)),
                'summary' => $summary . ' (staff app: ' . $staffName . ')', 'user_id' => $userId, 'source' => 'user', 'success' => true,
            ]);
        } catch (Throwable $ignored) {
        }
    };
    $r = ars_booking_check_out($conn, $companyId, $b, $date, $userId, $audit);
    if (empty($r['success'])) {
        return ['ok' => false, 'error' => (string)($r['error'] ?? 'Could not check the guest out.')];
    }
    return ['ok' => true, 'result' => $r];
}

/**
 * The inspection of a move that has been opened, for the actions that change it. Null = not there.
 *
 * @return array<string,mixed>|null
 */
function asm_inspection(PDO $conn, int $companyId, int $bookingId, string $type): ?array
{
    if (!asm_booking($conn, $companyId, $bookingId)) {
        return null;
    }
    return ars_move_inspection_find($conn, $companyId, $bookingId, $type);
}

/* ------------------------------------------------------------------------------------------------
 * Guest ID (details on the guest + photos in the guest's documents, the same place the website uses).
 * ------------------------------------------------------------------------------------------------ */

/** @return array<string,string> */
function asm_id_types(): array
{
    return ['emirates_id' => 'Emirates ID', 'passport' => 'Passport', 'visa' => 'Visa', 'driving_license' => 'Driving license', 'other' => 'Other'];
}

/** The guest's ID details and ID photos on file. */
function asm_guest_id(PDO $conn, int $companyId, int $guestId): array
{
    $st = $conn->prepare('SELECT nationality, id_type, id_number, id_expiry FROM ars_guests WHERE id = ? AND company_id = ?');
    $st->execute([$guestId, $companyId]);
    $g = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $docs = [];
    foreach (ars_guest_attachments_list($conn, $companyId, $guestId) as $d) {
        $docs[] = [
            'id' => (int)$d['id'], 'category' => (string)($d['doc_category'] ?? 'other'),
            'label' => ars_guest_doc_category_label($d['doc_category'] ?? 'other'),
            'name' => (string)$d['original_name'], 'at' => (string)$d['created_at'],
        ];
    }
    return [
        'nationality' => (string)($g['nationality'] ?? ''), 'id_type' => (string)($g['id_type'] ?? ''),
        'id_number' => (string)($g['id_number'] ?? ''), 'id_expiry' => (string)($g['id_expiry'] ?? ''),
        'docs' => $docs, 'types' => asm_id_types(),
    ];
}

/**
 * Check the ID fields as typed. The ID is optional (as on the website): with no ID number nothing is checked and
 * nothing is saved; with a number the type, number format and expiry date must be valid.
 * Returns ['ok'=>bool,'error'=>string,'data'=>array] where data is empty when nothing is to be saved.
 */
function asm_guest_id_check(array $f): array
{
    $type = (string)($f['id_type'] ?? '');
    $no = trim((string)($f['id_number'] ?? ''));
    $exp = trim((string)($f['id_expiry'] ?? ''));
    $nat = trim((string)($f['nationality'] ?? ''));
    if ($no === '') {
        return ['ok' => true, 'error' => '', 'data' => $nat !== '' ? ['nationality' => mb_substr($nat, 0, 100)] : []];
    }
    if (!isset(asm_id_types()[$type])) return ['ok' => false, 'error' => 'Choose the ID type.', 'data' => []];
    if (mb_strlen($no) < 4) return ['ok' => false, 'error' => 'The ID number is too short.', 'data' => []];
    if ($type === 'emirates_id' && strlen(preg_replace('/\D/', '', $no)) !== 15) {
        return ['ok' => false, 'error' => 'An Emirates ID number has 15 digits (784-xxxx-xxxxxxx-x).', 'data' => []];
    }
    if ($exp !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $exp)) return ['ok' => false, 'error' => 'The ID expiry date is not valid.', 'data' => []];
    if ($type === 'emirates_id') {
        $d = preg_replace('/\D/', '', $no);
        $no = substr($d, 0, 3) . '-' . substr($d, 3, 4) . '-' . substr($d, 7, 7) . '-' . substr($d, 14, 1);
    }
    $data = ['id_type' => $type, 'id_number' => mb_substr($no, 0, 100), 'id_expiry' => $exp !== '' ? $exp : null];
    if ($nat !== '') $data['nationality'] = mb_substr($nat, 0, 100);
    return ['ok' => true, 'error' => '', 'data' => $data];
}

/** Save what was typed on the guest. Fields left empty never wipe what is already on file. */
function asm_guest_id_save(PDO $conn, int $companyId, int $guestId, array $f): array
{
    $c = asm_guest_id_check($f);
    if (!$c['ok'] || !$c['data']) return $c;
    $sets = [];
    $vals = [];
    foreach ($c['data'] as $col => $val) {
        $sets[] = $col . ' = ?';
        $vals[] = $val;
    }
    $vals[] = $guestId;
    $vals[] = $companyId;
    $conn->prepare('UPDATE ars_guests SET ' . implode(', ', $sets) . ', updated_at = NOW() WHERE id = ? AND company_id = ?')->execute($vals);
    return ['ok' => true, 'error' => ''];
}

/* ------------------------------------------------------------------------------------------------
 * New booking form (the staff app's one New booking page).
 * Fields as on the NEW BOOKING message: guest, phone, email, unit, check-in / check-out (date and time),
 * rate type (nightly / weekly / monthly) and rate, guests, security deposit, source, notes.
 * The booking is created by ars_create_booking() - the saving part of the New reservation page - so the same
 * rules apply (availability, VAT, deposit, booking number, activity log). It is Pending, as on the website.
 * ---------------------------------------------------------------------------------------------- */

require_once __DIR__ . '/ars_create_booking.php';
require_once __DIR__ . '/ars_guest_attachments.php';

/** Short-term units a booking can be made for, for the form's unit box. */
function asm_units(PDO $conn, int $companyId): array
{
    [$where, $params] = ars_short_term_units_where($companyId, 'u');
    $st = $conn->prepare("
        SELECT u.id, u.unit_number, b.name AS building, u.nightly_rate
        FROM re_units u LEFT JOIN re_buildings b ON b.id = u.building_id
        WHERE {$where} ORDER BY b.name, u.unit_number
    ");
    $st->execute($params);
    return array_map(static fn(array $r): array => [
        'id' => (int)$r['id'], 'unit' => (string)$r['unit_number'], 'building' => (string)$r['building'], 'nightly' => round((float)$r['nightly_rate'], 2),
    ], $st->fetchAll(PDO::FETCH_ASSOC));
}

/** The guest with this phone (same last 9 digits) or email, or a new one. Returns the guest id. */
function asm_find_or_create_guest(PDO $conn, int $companyId, string $name, string $phone, string $email): int
{
    $digits = preg_replace('/\D+/', '', $phone);
    $last9 = strlen($digits) >= 7 ? substr($digits, -9) : '';
    $st = $conn->prepare('SELECT id, phone, email, is_active FROM ars_guests WHERE company_id = ?');
    $st->execute([$companyId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) {
        $gd = preg_replace('/\D+/', '', (string)$g['phone']);
        if (($last9 !== '' && strlen($gd) >= 7 && substr($gd, -9) === $last9) || ($email !== '' && strcasecmp((string)$g['email'], $email) === 0)) {
            if (empty($g['is_active'])) {
                $conn->prepare('UPDATE ars_guests SET is_active = 1 WHERE id = ? AND company_id = ?')->execute([(int)$g['id'], $companyId]);
            }
            return (int)$g['id'];
        }
    }
    $parts = preg_split('/\s+/', trim($name), 2);
    $conn->prepare('INSERT INTO ars_guests (company_id, first_name, last_name, email, phone) VALUES (?, ?, ?, ?, ?)')
        ->execute([$companyId, mb_substr($parts[0] ?? '', 0, 100), mb_substr(($parts[1] ?? '') !== '' ? $parts[1] : '-', 0, 100),
            $email !== '' ? $email : null, $phone !== '' ? $phone : null]);
    return (int)$conn->lastInsertId();
}

/** Whole months between two dates when check-out falls on the same day of the month (1 Jan - 1 Mar = 2), else null. */
function asm_whole_months(string $in, string $out): ?int
{
    $a = new DateTime($in);
    $b = new DateTime($out);
    $diff = $a->diff($b);
    return ($diff->d === 0 && ($diff->y * 12 + $diff->m) >= 1) ? $diff->y * 12 + $diff->m : null;
}

/**
 * Create a booking from the form. $f holds the field values as typed. Returns
 * ['ok' => bool, 'error' => string, 'booking_id' => ?int, 'booking_number' => ?string, 'total' => ?float].
 *
 * Rate type: Nightly = the rate per night (blank = the unit's own rate); Weekly = rate / 7 per night;
 * Monthly = the rate per month: whole months cost rate x months, any other length rate x nights / 30.
 */
function asm_form_create(PDO $conn, int $companyId, array $f, ?int $userId, array $settings): array
{
    $fail = static fn(string $m): array => ['ok' => false, 'error' => $m, 'booking_id' => null];
    $name = trim(preg_replace('/\s+/', ' ', (string)($f['guest_name'] ?? '')));
    $phone = preg_replace('/[^\d+]/', '', (string)($f['phone'] ?? ''));
    $email = trim((string)($f['email'] ?? ''));
    $unitId = (int)($f['unit_id'] ?? 0);
    $in = (string)($f['check_in'] ?? '');
    $out = (string)($f['check_out'] ?? '');
    $rateType = (string)($f['rate_type'] ?? 'nightly');
    $rate = ($f['rate'] ?? '') !== '' ? (float)$f['rate'] : null;
    $guests = max(1, (int)($f['guests'] ?? 1));
    $deposit = max(0.0, (float)($f['deposit'] ?? 0));
    $source = (string)($f['source'] ?? 'direct');
    $notes = trim((string)($f['notes'] ?? ''));

    $idCheck = asm_guest_id_check($f);
    if (!$idCheck['ok']) return $fail($idCheck['error']);
    if (mb_strlen($name) < 2) return $fail('Enter the guest name.');
    if (strlen(preg_replace('/\D/', '', $phone)) < 7) return $fail('Enter the guest phone number.');
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) return $fail('The email does not look right.');
    if ($unitId <= 0) return $fail('Choose the unit.');
    $isDate = static fn(string $d): bool => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
    if (!$isDate($in) || !$isDate($out)) return $fail('Enter the check-in and check-out dates.');
    if ($out <= $in) return $fail('Check-out must be after check-in.');
    if (!in_array($rateType, ['nightly', 'weekly', 'monthly'], true)) return $fail('Choose the rate type.');
    if ($rateType !== 'nightly' && ($rate === null || $rate <= 0)) return $fail('Enter the ' . $rateType . ' rate.');
    if ($rate !== null && $rate < 0) return $fail('The rate cannot be negative.');
    $known = false;
    foreach (asm_units($conn, $companyId) as $u) {
        $known = $known || $u['id'] === $unitId;
    }
    if (!$known) return $fail('That unit is not available for short-term bookings.');

    $nights = (int)(new DateTime($in))->diff(new DateTime($out))->days;
    $data = [
        'unit_id' => $unitId, 'check_in' => $in, 'check_out' => $out, 'num_guests' => $guests,
        'vat_mode' => 'exclusive', 'deposit_amount' => $deposit, 'deposit_currency' => 'AED',
        'booking_source' => $source === 'airbnb' ? 'airbnb' : 'direct',
        'display_rate_type' => $rateType, 'display_rate' => $rate,
    ];
    if ($rateType === 'nightly') {
        $data['pricing_mode'] = 'nightly';
        if ($rate !== null && $rate > 0) $data['rate_override'] = $rate;
    } elseif ($rateType === 'weekly') {
        $data['pricing_mode'] = 'nightly';
        $data['rate_override'] = round($rate / 7, 4);
    } else {
        $months = asm_whole_months($in, $out);
        $data['pricing_mode'] = 'manual_total';
        $data['manual_total_amount'] = round($months !== null ? $rate * $months : $rate * $nights / 30, 2);
    }

    // What the booking page has no box for goes into the internal notes.
    $extra = [];
    $inTime = preg_match('/^\d{2}:\d{2}$/', (string)($f['check_in_time'] ?? '')) ? $f['check_in_time'] : '';
    $outTime = preg_match('/^\d{2}:\d{2}$/', (string)($f['check_out_time'] ?? '')) ? $f['check_out_time'] : '';
    if ($inTime !== '' || $outTime !== '') {
        $extra[] = 'Check-in ' . ($inTime ?: 'default time') . ', check-out ' . ($outTime ?: 'default time');
    }
    $sourceNames = ['direct' => 'ARS Direct', 'airbnb' => 'Airbnb', 'booking' => 'Booking.com', 'other' => 'Other'];
    if (in_array($source, ['booking', 'other'], true)) {
        $extra[] = 'Source: ' . $sourceNames[$source];
    }
    if ($rateType !== 'nightly') {
        $extra[] = ucfirst($rateType) . ' rate AED ' . number_format((float)$rate, 2);
    }
    if ($notes !== '') $extra[] = $notes;
    $data['internal_notes'] = mb_substr(implode(' | ', $extra), 0, 1000);

    $data['guest_id'] = asm_find_or_create_guest($conn, $companyId, $name, $phone, $email);
    asm_guest_id_save($conn, $companyId, (int)$data['guest_id'], $f);
    ars_deposit_ensure_schema($conn);
    $res = ars_create_booking($conn, $companyId, $data, $userId, $settings);
    if (!$res['ok']) {
        return $fail($res['error']);
    }
    $row = $conn->prepare('SELECT total_amount FROM ars_bookings WHERE id = ?');
    $row->execute([(int)$res['booking_id']]);
    return ['ok' => true, 'error' => '', 'booking_id' => (int)$res['booking_id'], 'guest_id' => (int)$data['guest_id'], 'booking_number' => (string)$res['booking_number'], 'total' => (float)$row->fetchColumn()];
}

/**
 * Why a guest cannot be moved in yet (null = they can). A long stay (or a unit set to use the move-in process) has the
 * same gates as the saifsys Move-In page: payment, then the checklist, then the keys. The payment gate is never skipped
 * from the app; Owner / Admin / ARS core staff confirm a payment by hand on the booking's Move-In page.
 */
function asm_in_blocker(PDO $conn, int $companyId, array $b, ?array $rec, ?array $insp): ?string
{
    if ($b['status'] === 'pending') {
        return 'The booking is not confirmed yet. The office confirms it first.';
    }
    if ($b['status'] !== 'confirmed') {
        return 'The guest is ' . str_replace('_', ' ', (string)$b['status']) . ', so there is no move-in to do.';
    }
    if (!$insp || $insp['status'] !== 'completed') {
        return 'Submit the move-in checklist first.';
    }
    if (amp_ready($conn) && amp_process_on($conn, $companyId, $b, 'in')) {
        $pay = amp_payment($b);
        if (!$pay['auto_done'] && empty($rec['payment_override'])) {
            $what = [];
            if (!$pay['first']['done']) {
                $what[] = 'the first payment';
            }
            if (!$pay['deposit']['done']) {
                $what[] = 'the security deposit';
            }
            return 'Not received yet: ' . implode(' and ', $what) . '. The office must confirm it before the keys are handed over.';
        }
    }
    return null;
}

/**
 * What the app shows after a move-in checklist is submitted: whether the guest can be moved in now, and the keys to hand
 * over. The keys are the same rows as on the saifsys Move-In page.
 *
 * @return array<string,mixed>
 */
function asm_checkin_info(PDO $conn, int $companyId, int $bookingId, array $insp): array
{
    require_once __DIR__ . '/ars_move_process.php';
    $b = amp_booking($conn, $companyId, $bookingId);
    $status = (string)($b['status'] ?? '');
    $today = (new DateTime('now', new DateTimeZone('Asia/Dubai')))->format('Y-m-d');
    $needsKeys = $b && amp_ready($conn) && amp_process_on($conn, $companyId, $b, 'in');
    $rec = $needsKeys ? amp_record($conn, $companyId, $bookingId, 'in') : null;
    $keys = [];
    if ($rec) {
        foreach (amp_keys($conn, $companyId, $bookingId) as $k) {
            $keys[] = ['id' => (int)$k['id'], 'label' => (string)$k['key_label'], 'quantity' => (int)$k['quantity'], 'card' => (string)($k['card_numbers'] ?? '')];
        }
    }
    $blocker = $b ? asm_in_blocker($conn, $companyId, $b, $rec, $insp) : 'Booking not found.';
    $date = $rec && !empty($rec['key_handover_date']) ? (string)$rec['key_handover_date'] : (string)($b['check_in'] ?? $today);
    return [
        'done' => in_array($status, ['checked_in', 'checked_out', 'completed'], true),
        'can' => $blocker === null,
        'blocker' => $blocker,
        'needs_keys' => $needsKeys,
        'keys' => $keys,
        'date' => $date > $today ? $today : $date,
        'planned' => (string)($b['check_in'] ?? ''),
        'today' => $today,
    ];
}

/**
 * The guest arrives: hand over the keys (when the stay needs it) and check the guest in, the same way the booking page does.
 * Payment is checked, never recorded, here.
 *
 * @param array<string,mixed> $body  move_in_date (default: the booking's), keys {id: {qty, card}}
 * @return array{ok:bool,error?:string}
 */
function asm_in_finish(PDO $conn, int $companyId, int $bookingId, ?int $userId, string $staffName, array $body): array
{
    require_once __DIR__ . '/ars_move_process.php';
    require_once __DIR__ . '/ars_checkout.php';
    $b = amp_booking($conn, $companyId, $bookingId);
    if (!$b) {
        return ['ok' => false, 'error' => 'That booking is not there any more.'];
    }
    $insp = ars_move_inspection_find($conn, $companyId, $bookingId, 'in');
    $needs = amp_ready($conn) && amp_process_on($conn, $companyId, $b, 'in');
    $rec = $needs ? amp_record($conn, $companyId, $bookingId, 'in') : null;
    if ($err = asm_in_blocker($conn, $companyId, $b, $rec, $insp)) {
        return ['ok' => false, 'error' => $err];
    }
    if ($needs && !$rec && $b['status'] === 'confirmed') {
        $st = amp_start($conn, $companyId, $b, 'in', $userId);
        if (!$st['ok']) {
            return ['ok' => false, 'error' => $st['error']];
        }
        $rec = amp_record($conn, $companyId, $bookingId, 'in');
    }
    $today = (new DateTime('now', new DateTimeZone('Asia/Dubai')))->format('Y-m-d');

    if ($needs && $rec) {
        $date = trim((string)($body['move_in_date'] ?? '')) ?: ((string)($rec['key_handover_date'] ?: $b['check_in']));
        $d = DateTime::createFromFormat('Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) {
            return ['ok' => false, 'error' => 'Choose a valid move-in date.'];
        }
        if ($err = amp_move_in_date_error($b, $date)) {
            return ['ok' => false, 'error' => $err];
        }
        if ($date > $today) {
            return ['ok' => false, 'error' => 'The move-in date (' . date('d M Y', strtotime($date)) . ') is in the future. Hand the keys over on that day.'];
        }
        if (empty($rec['keys_handed_over'])) {
            $u = $conn->prepare('UPDATE ars_move_keys SET quantity = ?, card_numbers = ? WHERE id = ? AND company_id = ? AND booking_id = ?');
            foreach ((array)($body['keys'] ?? []) as $kid => $k) {
                $qty = trim((string)($k['qty'] ?? ''));
                if (!ctype_digit($qty) || (int)$qty > 99) {
                    return ['ok' => false, 'error' => 'Enter a key quantity from 0 to 99.'];
                }
                $card = trim((string)($k['card'] ?? ''));
                $u->execute([(int)$qty, $card !== '' ? mb_substr($card, 0, 255) : null, (int)$kid, $companyId, $bookingId]);
            }
            $rows = amp_keys($conn, $companyId, $bookingId);
            $something = amp_keys_summary($rows)['rows'] > 0;
            foreach ($rows as $k) {
                $something = $something || trim((string)$k['card_numbers']) !== '';
            }
            if (!$something) {
                return ['ok' => false, 'error' => 'Enter a quantity, or the access code / card no. (quantity can stay 0 when there is no physical key).'];
            }
            $conn->prepare('UPDATE ars_move_ins SET key_handover_date = ?, keys_handed_over = 1, keys_handed_over_at = NOW(), keys_handed_over_by = ? WHERE id = ? AND company_id = ?')
                ->execute([$date, $userId, (int)$rec['id'], $companyId]);
            amp_log($conn, $companyId, $b, 'move_in_keys', 'Keys & access handed over (staff app)', '', $userId);
        }
    }

    $audit = static function (string $action, string $summary) use ($companyId, $bookingId, $userId, $b, $staffName): void {
        try {
            require_once dirname(__DIR__, 3) . '/includes/AuditService.php';
            AuditService::logEvent([
                'action' => $action, 'module' => 'ars', 'company_id' => $companyId, 'object_type' => 'ars_bookings',
                'object_id' => (string)$bookingId, 'object_ref' => (string)($b['booking_number'] ?? ('Booking #' . $bookingId)),
                'summary' => $summary . ' (staff app: ' . $staffName . ')', 'user_id' => $userId, 'source' => 'user', 'success' => true,
            ]);
        } catch (Throwable $ignored) {
        }
    };
    ars_booking_check_in($conn, $companyId, $b, $userId, $audit);
    return ['ok' => true];
}

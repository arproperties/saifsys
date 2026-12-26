<?php
/**
 * Date changes a guest asks for through Reem's WhatsApp agent.
 *
 * The owner's rule (2026-12-26): only for a booking on the sender's own WhatsApp number, and only while check-in
 * is more than 24 hours away (counted from the start of the check-in day, Dubai time, so it is never late).
 *   - Same number of nights, and saifsys itself still lets the stay dates be edited (pending, not financially
 *     locked): the dates move at once and the price stays exactly as it is. No admin.
 *   - Anything else (more or fewer nights, or a booking already paid/locked): nothing changes; a request is
 *     filed in ars_wa_date_requests and shown under ARS → WhatsApp payments → Date changes. The admin makes the
 *     change on the booking page and taps Done, or Refuses with a reason the agent can pass on.
 * Either way the new dates must be free on the unit and meet its minimum stay.
 */

declare(strict_types=1);

require_once __DIR__ . '/ars_helpers.php';
require_once __DIR__ . '/ars_pricing.php';
require_once __DIR__ . '/ars_availability.php';
require_once __DIR__ . '/ars_activity.php';
require_once __DIR__ . '/ars_booking_requests.php';
require_once __DIR__ . '/ars_financial_lock.php';

function ars_wa_dates_ensure(PDO $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $conn->exec("CREATE TABLE IF NOT EXISTS ars_wa_date_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        company_id INT NOT NULL,
        booking_id INT NOT NULL,
        booking_number VARCHAR(50) NULL,
        guest_id INT NULL,
        wa_phone VARCHAR(20) NOT NULL,
        old_check_in DATE NOT NULL,
        old_check_out DATE NOT NULL,
        old_nights INT NOT NULL,
        new_check_in DATE NOT NULL,
        new_check_out DATE NOT NULL,
        new_nights INT NOT NULL,
        why VARCHAR(30) NOT NULL,
        guest_note VARCHAR(500) NULL,
        request_id VARCHAR(80) NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'waiting',
        decided_by INT NULL,
        decided_at DATETIME NULL,
        refuse_reason VARCHAR(500) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_ars_wa_dates_request (request_id),
        KEY idx_ars_wa_dates_status (company_id, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

/** True while the start of $day (Dubai) is more than 24 hours away. */
function ars_wa_dates_far_enough(string $day): bool
{
    $tz = new DateTimeZone('Asia/Dubai');
    $start = DateTime::createFromFormat('!Y-m-d', substr($day, 0, 10), $tz);
    return $start && $start->getTimestamp() - (new DateTime('now', $tz))->getTimestamp() > 86400;
}

/**
 * What would happen if this booking moved to these dates. Throws RuntimeException with a message the guest
 * may be told when it cannot happen at all. Returns ['mode' => 'now'|'request', 'why', 'check_in', 'check_out', 'nights'].
 */
function ars_wa_dates_check(PDO $conn, array $b, string $checkIn, string $checkOut): array
{
    $in = DateTime::createFromFormat('!Y-m-d', $checkIn);
    $out = DateTime::createFromFormat('!Y-m-d', $checkOut);
    if (!$in || $in->format('Y-m-d') !== $checkIn || !$out || $out->format('Y-m-d') !== $checkOut) {
        throw new RuntimeException('The new dates must be written as YYYY-MM-DD.');
    }
    if ($checkOut <= $checkIn) {
        throw new RuntimeException('Check-out must be after check-in.');
    }
    if (!in_array((string)$b['status'], ['pending', 'confirmed'], true)) {
        throw new RuntimeException('Booking ' . $b['booking_number'] . ' is ' . $b['status'] . ', so its dates cannot be changed here. Please call the office.');
    }
    if (!ars_wa_dates_far_enough((string)$b['check_in'])) {
        throw new RuntimeException('Dates can only be changed more than 24 hours before check-in. Please call the office.');
    }
    if (!ars_wa_dates_far_enough($checkIn)) {
        throw new RuntimeException('The new check-in must be more than 24 hours away.');
    }
    if ($checkIn === substr((string)$b['check_in'], 0, 10) && $checkOut === substr((string)$b['check_out'], 0, 10)) {
        throw new RuntimeException('Those are already the booking\'s dates.');
    }
    $nights = (int)(($out->getTimestamp() - $in->getTimestamp()) / 86400);
    $minStay = ars_validate_minimum_stay($conn, (int)$b['company_id'], (int)$b['unit_id'], $checkIn, $checkOut, $nights);
    if ($minStay) {
        throw new RuntimeException($minStay);
    }
    $free = ars_check_availability($conn, (int)$b['unit_id'], $checkIn, $checkOut, (int)$b['id']);
    if (!$free['available']) {
        throw new RuntimeException('The unit is not free on those dates.');
    }
    if ($nights !== (int)$b['nights']) {
        $why = 'nights_change';
    } elseif (!ars_booking_can_edit_pending_stay_dates($conn, $b)['ok']) {
        $why = 'locked';
    } else {
        $why = null;
    }
    return ['mode' => $why ? 'request' : 'now', 'why' => $why, 'check_in' => $checkIn, 'check_out' => $checkOut, 'nights' => $nights];
}

/** Same nights, unlocked: move the dates, keep every amount. Runs its own transaction with the unit locked. */
function ars_wa_dates_apply_now(PDO $conn, array $b, string $checkIn, string $checkOut): array
{
    $cid = (int)$b['company_id'];
    $bookingId = (int)$b['id'];
    $conn->beginTransaction();
    try {
        $s = $conn->prepare('SELECT * FROM ars_bookings WHERE id = ? AND company_id = ? FOR UPDATE');
        $s->execute([$bookingId, $cid]);
        $fresh = $s->fetch(PDO::FETCH_ASSOC);
        $conn->prepare('SELECT id FROM re_units WHERE id = ? FOR UPDATE')->execute([(int)$fresh['unit_id']]);
        $fresh['booking_number'] = $fresh['booking_number'] ?? $b['booking_number'];
        $check = ars_wa_dates_check($conn, $fresh, $checkIn, $checkOut);
        if ($check['mode'] !== 'now') {
            throw new RuntimeException('This change needs the office now. Ask again so it is sent as a request.');
        }
        $u = $conn->prepare("UPDATE ars_bookings SET check_in = ?, check_out = ?, updated_at = NOW() WHERE id = ? AND company_id = ? AND status = 'pending' AND nights = ?");
        $u->execute([$checkIn, $checkOut, $bookingId, $cid, (int)$fresh['nights']]);
        if (!$u->rowCount()) {
            throw new RuntimeException('The booking changed meanwhile. Nothing was changed.');
        }
        ars_recalc_booking_totals($conn, $bookingId);
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        throw $e;
    }
    $old = substr((string)$fresh['check_in'], 0, 10) . ' → ' . substr((string)$fresh['check_out'], 0, 10);
    $new = $checkIn . ' → ' . $checkOut;
    try {
        ars_booking_activity_log($conn, [
            'company_id' => $cid, 'booking_id' => $bookingId, 'booking_number' => $fresh['booking_number'],
            'event_category' => 'operational', 'event_type' => 'stay_dates_corrected',
            'title' => 'Stay dates moved by the guest on WhatsApp (Reem WhatsApp Agent)',
            'description' => 'Same ' . (int)$fresh['nights'] . ' nights, price kept AED ' . number_format((float)$fresh['total_amount'], 2),
            'previous_value' => $old, 'new_value' => $new, 'created_by' => null,
        ]);
    } catch (Throwable $ignored) {
    }
    return ['changed' => true, 'booking_number' => $fresh['booking_number'], 'check_in' => $checkIn, 'check_out' => $checkOut,
        'nights' => (int)$fresh['nights'], 'total' => round((float)$fresh['total_amount'], 2), 'note' => 'Done. Same price.'];
}

/** Anything else: file it for the admin. The same request_id never files twice. */
function ars_wa_dates_file_request(PDO $conn, array $b, string $digits, array $check, string $note, ?string $requestId): array
{
    ars_wa_dates_ensure($conn);
    if ($requestId) {
        $dup = $conn->prepare('SELECT id, status FROM ars_wa_date_requests WHERE request_id = ?');
        $dup->execute([$requestId]);
        if ($row = $dup->fetch(PDO::FETCH_ASSOC)) {
            return ['already_done' => true, 'id' => (int)$row['id'], 'status' => $row['status']];
        }
    }
    $open = $conn->prepare("SELECT id FROM ars_wa_date_requests WHERE booking_id = ? AND status = 'waiting' LIMIT 1");
    $open->execute([(int)$b['id']]);
    if ($open->fetchColumn()) {
        throw new RuntimeException('A date change for this booking is already waiting for the office.');
    }
    $conn->prepare('INSERT INTO ars_wa_date_requests (company_id, booking_id, booking_number, guest_id, wa_phone, old_check_in, old_check_out, old_nights,
            new_check_in, new_check_out, new_nights, why, guest_note, request_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([(int)$b['company_id'], (int)$b['id'], $b['booking_number'], (int)$b['guest_id'], $digits,
            substr((string)$b['check_in'], 0, 10), substr((string)$b['check_out'], 0, 10), (int)$b['nights'],
            $check['check_in'], $check['check_out'], $check['nights'], $check['why'],
            mb_substr(trim($note), 0, 500) ?: null, $requestId]);
    $id = (int)$conn->lastInsertId();
    try {
        ars_booking_activity_log($conn, [
            'company_id' => (int)$b['company_id'], 'booking_id' => (int)$b['id'], 'booking_number' => $b['booking_number'],
            'event_category' => 'operational', 'event_type' => 'date_change_requested',
            'title' => 'Guest asked on WhatsApp to move to ' . $check['check_in'] . ' → ' . $check['check_out'] . ' (Reem WhatsApp Agent)',
            'new_value' => $check['check_in'] . ' → ' . $check['check_out'], 'created_by' => null,
        ]);
    } catch (Throwable $ignored) {
    }
    return ['already_done' => false, 'id' => $id, 'status' => 'waiting',
        'note' => 'Sent to the office. The booking keeps its current dates until they reply.'];
}

/** Admin: Done (they changed it on the booking page) or Refused with a reason. */
function ars_wa_dates_decide(PDO $conn, int $id, int $userId, bool $done, string $reason): array
{
    ars_wa_dates_ensure($conn);
    $reason = trim($reason);
    if (!$done && mb_strlen($reason) < 3) {
        return [false, 'Write why it is refused.'];
    }
    $u = $conn->prepare("UPDATE ars_wa_date_requests SET status = ?, refuse_reason = ?, decided_by = ?, decided_at = NOW() WHERE id = ? AND status = 'waiting'");
    $u->execute([$done ? 'done' : 'refused', $done ? null : mb_substr($reason, 0, 500), $userId, $id]);
    if (!$u->rowCount()) {
        return [false, 'This request was already dealt with.'];
    }
    return [true, $done ? 'Marked done.' : 'Refused.'];
}

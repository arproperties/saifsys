<?php
/**
 * A guest who is already staying moves to another unit (for example the first
 * unit has a maintenance problem).
 *
 * ars_bookings.unit_id always holds the unit the guest is in NOW, so door codes,
 * housekeeping, the contract and every per-unit page keep working for the new
 * unit. Where the guest was before is kept here, one row per move:
 *   from_unit_id -> to_unit_id, first night in the new unit = move_date.
 * The calendar uses these rows to show the guest in the old unit up to the move
 * date and in the new unit from it. Money (invoices, payments, plan, journals)
 * carries no unit, so a move does not touch accounting.
 */

function ars_unit_moves_ensure_table(PDO $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $conn->exec("CREATE TABLE IF NOT EXISTS ars_booking_unit_moves (
        id INT NOT NULL AUTO_INCREMENT,
        company_id INT NOT NULL,
        booking_id INT NOT NULL,
        from_unit_id INT NOT NULL,
        to_unit_id INT NOT NULL,
        move_date DATE NOT NULL,
        reason VARCHAR(500) NOT NULL,
        created_by INT DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_bum_booking (booking_id, move_date),
        KEY idx_bum_from (from_unit_id),
        KEY idx_bum_to (to_unit_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

/** @return array<int, list<array<string,mixed>>> booking_id => moves, oldest first */
function ars_unit_moves_for_bookings(PDO $conn, int $companyId, array $bookingIds): array
{
    $bookingIds = array_values(array_unique(array_filter(array_map('intval', $bookingIds))));
    if (!$bookingIds) {
        return [];
    }
    ars_unit_moves_ensure_table($conn);
    $in = implode(',', array_fill(0, count($bookingIds), '?'));
    $st = $conn->prepare("SELECT * FROM ars_booking_unit_moves WHERE company_id = ? AND booking_id IN ($in) ORDER BY booking_id, move_date, id");
    $st->execute(array_merge([$companyId], $bookingIds));
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['booking_id']][] = $r;
    }
    return $out;
}

/**
 * Split booking rows into one row per unit the guest was in. A row without
 * moves is returned as it is. A split row keeps the booking's real dates and adds
 * seg_from / seg_to (the part of the stay in that unit), moved_note, and
 * seg_old = true for the units the guest has already left.
 *
 * @param list<array<string,mixed>> $rows each with id, unit_id (current), check_in, occupancy_end
 * @param array<int, list<array<string,mixed>>> $movesByBooking
 * @param array<int,string> $unitNumberOf unit id => unit number
 * @return list<array<string,mixed>>
 */
function ars_unit_moves_expand(array $rows, array $movesByBooking, array $unitNumberOf): array
{
    $fmt = static fn(string $d): string => date('j M', strtotime($d));
    $out = [];
    foreach ($rows as $bk) {
        $moves = $movesByBooking[(int)$bk['id']] ?? [];
        if (!$moves) {
            $out[] = $bk;
            continue;
        }
        $checkIn = substr((string)$bk['check_in'], 0, 10);
        $occEnd = substr((string)($bk['occupancy_end'] ?? $bk['check_out']), 0, 10);
        $segStart = $checkIn;
        $n = count($moves);
        foreach ($moves as $i => $m) {
            $moveDate = substr((string)$m['move_date'], 0, 10);
            $fromNo = $unitNumberOf[(int)$m['from_unit_id']] ?? (string)$m['from_unit_id'];
            $toNo = $unitNumberOf[(int)$m['to_unit_id']] ?? (string)$m['to_unit_id'];
            // The part in the unit the guest left.
            $seg = $bk;
            $seg['unit_id'] = (int)$m['from_unit_id'];
            $seg['seg_from'] = $segStart;
            $seg['seg_to'] = $moveDate;
            $seg['seg_old'] = true;
            $seg['moved_note'] = 'Moved to unit ' . $toNo . ' on ' . $fmt($moveDate);
            $out[] = $seg;
            $segStart = $moveDate;
            // The last move: the part in the unit he is in now.
            if ($i === $n - 1) {
                $cur = $bk;
                $cur['unit_id'] = (int)$m['to_unit_id'];
                $cur['seg_from'] = $moveDate;
                $cur['seg_to'] = $occEnd;
                $cur['moved_note'] = 'Moved here from unit ' . $fromNo . ' on ' . $fmt($moveDate);
                $out[] = $cur;
            }
        }
    }
    return $out;
}

/**
 * Move a booking to another unit from $moveDate. Caller holds the transaction.
 * Returns [from_unit_id, to_unit_id]. Throws RuntimeException with a plain message.
 */
function ars_unit_move_apply(PDO $conn, int $companyId, array $booking, int $toUnitId, string $moveDate, string $reason, ?int $userId): array
{
    ars_unit_moves_ensure_table($conn);
    $bookingId = (int)$booking['id'];
    $status = strtolower((string)($booking['status'] ?? ''));
    if (!in_array($status, ['confirmed', 'checked_in', 'checked-in'], true)) {
        throw new RuntimeException('Only a confirmed or checked-in booking can change unit.');
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $moveDate) || !strtotime($moveDate)) {
        throw new RuntimeException('Pick the date the guest moved.');
    }
    $reason = trim($reason);
    if ($reason === '') {
        throw new RuntimeException('Enter the reason for the move.');
    }
    $fromUnitId = (int)$booking['unit_id'];
    if ($toUnitId <= 0 || $toUnitId === $fromUnitId) {
        throw new RuntimeException('Pick a different unit.');
    }
    $checkIn = substr((string)$booking['check_in'], 0, 10);
    $occEnd = substr((string)($booking['actual_check_out'] ?: $booking['check_out']), 0, 10);
    if ($moveDate < $checkIn || $moveDate >= $occEnd) {
        throw new RuntimeException('The move date must fall inside the stay (' . $checkIn . ' to ' . $occEnd . ').');
    }
    // A later move must come after the last one.
    $last = $conn->prepare('SELECT MAX(move_date) FROM ars_booking_unit_moves WHERE booking_id = ?');
    $last->execute([$bookingId]);
    $lastDate = (string)($last->fetchColumn() ?: '');
    if ($lastDate !== '' && $moveDate <= $lastDate) {
        throw new RuntimeException('This booking already moved on ' . $lastDate . '. The new move must be after it.');
    }
    // The new unit must be a short-term unit of this company.
    $allowed = array_column(ars_fetch_short_term_units($conn, $companyId), 'id');
    if (!in_array($toUnitId, array_map('intval', $allowed), true)) {
        throw new RuntimeException('That unit is not one of the holiday-home units.');
    }
    $conn->prepare('SELECT id FROM re_units WHERE id IN (?, ?) FOR UPDATE')->execute([$fromUnitId, $toUnitId]);
    // Free for the rest of the stay, counted from the move date.
    $avail = ars_check_availability($conn, $toUnitId, $moveDate, $occEnd, $bookingId);
    if (empty($avail['available'])) {
        $names = [];
        foreach ($avail['conflicts'] ?? [] as $c) {
            $names[] = (string)($c['label'] ?? $c['booking_number'] ?? $c['type'] ?? 'another booking');
        }
        throw new RuntimeException('That unit is not free from ' . $moveDate . ' to ' . $occEnd
            . ($names ? ' (' . implode(', ', array_slice($names, 0, 3)) . ')' : '') . '.');
    }
    $conn->prepare('INSERT INTO ars_booking_unit_moves (company_id, booking_id, from_unit_id, to_unit_id, move_date, reason, created_by) VALUES (?,?,?,?,?,?,?)')
        ->execute([$companyId, $bookingId, $fromUnitId, $toUnitId, $moveDate, mb_substr($reason, 0, 500), $userId ?: null]);
    $conn->prepare('UPDATE ars_bookings SET unit_id = ? WHERE id = ? AND company_id = ?')
        ->execute([$toUnitId, $bookingId, $companyId]);
    return [$fromUnitId, $toUnitId];
}

/**
 * The parts of moved stays that sit in $unitId, for the calendar's day cells.
 * 'ids' = bookings that have a move touching this unit (their plain unit_id
 * row must not be used: it would paint the whole stay into the current unit).
 * 'segs' = one row per part in this unit: the booking's columns plus
 * seg_from / seg_to (seg_to = the first day after the guest left this unit).
 *
 * @return array{ids: array<int,bool>, segs: list<array<string,mixed>>}
 */
function ars_unit_moves_unit_segments(PDO $conn, int $unitId): array
{
    ars_unit_moves_ensure_table($conn);
    $out = ['ids' => [], 'segs' => []];
    $st = $conn->prepare('SELECT DISTINCT booking_id FROM ars_booking_unit_moves WHERE from_unit_id = ? OR to_unit_id = ?');
    $st->execute([$unitId, $unitId]);
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    if (!$ids) {
        return $out;
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    $occ = ars_booking_occupancy_end_sql();
    $bk = $conn->prepare("SELECT id, booking_number, check_in, check_out, actual_check_out, is_early_checkout, status, guest_id, unit_id, {$occ} AS occupancy_end
        FROM ars_bookings WHERE id IN ($in) AND status NOT IN ('cancelled','expired')");
    $bk->execute($ids);
    $books = [];
    foreach ($bk->fetchAll(PDO::FETCH_ASSOC) as $b) {
        $books[(int)$b['id']] = $b;
    }
    $mv = $conn->prepare("SELECT * FROM ars_booking_unit_moves WHERE booking_id IN ($in) ORDER BY booking_id, move_date, id");
    $mv->execute($ids);
    $moves = [];
    foreach ($mv->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $moves[(int)$m['booking_id']][] = $m;
    }
    foreach ($books as $bid => $b) {
        $out['ids'][$bid] = true;
        $list = $moves[$bid] ?? [];
        $start = substr((string)$b['check_in'], 0, 10);
        $endAll = substr((string)($b['occupancy_end'] ?: $b['check_out']), 0, 10);
        $n = count($list);
        foreach ($list as $i => $m) {
            $d = substr((string)$m['move_date'], 0, 10);
            if ((int)$m['from_unit_id'] === $unitId) {
                $out['segs'][] = $b + ['seg_from' => $start, 'seg_to' => $d];
            }
            $start = $d;
            if ($i === $n - 1 && (int)$m['to_unit_id'] === $unitId) {
                $out['segs'][] = $b + ['seg_from' => $d, 'seg_to' => $endAll];
            }
        }
    }
    return $out;
}

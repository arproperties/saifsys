<?php
/**
 * "Latest status" of a booking: one short note the office writes and keeps up to date
 * (for example "Guest will pay on Sunday", "Waiting for the renewal contract"). Not the timeline:
 * only the newest text is kept, with who wrote it and when.
 */

function ars_booking_status_ensure(PDO $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $conn->exec("CREATE TABLE IF NOT EXISTS ars_booking_status (
        booking_id INT NOT NULL PRIMARY KEY,
        company_id INT NOT NULL,
        status_text VARCHAR(500) NOT NULL DEFAULT '',
        updated_by INT NULL,
        updated_by_name VARCHAR(120) NOT NULL DEFAULT '',
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_company (company_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!$conn->query("SHOW COLUMNS FROM ars_booking_status LIKE 'renewal_choice'")->fetch()) {
        $conn->exec("ALTER TABLE ars_booking_status ADD COLUMN renewal_choice VARCHAR(10) NOT NULL DEFAULT '' AFTER status_text");
    }
    if (!$conn->query("SHOW COLUMNS FROM ars_booking_status LIKE 'contract_status'")->fetch()) {
        $conn->exec("ALTER TABLE ars_booking_status ADD COLUMN contract_status VARCHAR(20) NOT NULL DEFAULT '', ADD COLUMN contract_status_at DATETIME NULL, ADD COLUMN contract_status_by VARCHAR(120) NOT NULL DEFAULT ''");
    }
    if (!$conn->query("SHOW COLUMNS FROM ars_booking_status LIKE 'leaving_on'")->fetch()) {
        $conn->exec("ALTER TABLE ars_booking_status ADD COLUMN leaving_on DATE NULL");
    }
    if (!$conn->query("SHOW COLUMNS FROM ars_booking_status LIKE 'stay_type'")->fetch()) {
        $conn->exec("ALTER TABLE ars_booking_status ADD COLUMN stay_type VARCHAR(10) NOT NULL DEFAULT '' AFTER renewal_choice");
    }
}

/** booking id => 'renewing' | 'vacant' (what the office decided), for the calendar. @param list<int> $ids @return array<int,string> */
function ars_booking_choice_map(PDO $conn, int $companyId, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) {
        return [];
    }
    ars_booking_status_ensure($conn);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $conn->prepare("SELECT booking_id, renewal_choice FROM ars_booking_status WHERE company_id = ? AND renewal_choice <> '' AND booking_id IN ({$in})");
    $st->execute(array_merge([$companyId], $ids));
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['booking_id']] = (string)$r['renewal_choice'];
    }
    return $out;
}

/** booking id => 'monthly' | 'nightly' for the bookings where the office chose. @param list<int> $ids @return array<int,string> */
function ars_booking_staytype_map(PDO $conn, int $companyId, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) {
        return [];
    }
    ars_booking_status_ensure($conn);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $conn->prepare("SELECT booking_id, stay_type FROM ars_booking_status WHERE company_id = ? AND stay_type <> '' AND booking_id IN ({$in})");
    $st->execute(array_merge([$companyId], $ids));
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['booking_id']] = (string)$r['stay_type'];
    }
    return $out;
}

/** The steps of the tenancy contract the office tracks. */
function ars_contract_statuses(): array
{
    return ['sent' => 'Sent', 'signed_tenant' => 'Signed by tenant', 'signed_both' => 'Signed by both parties'];
}

/** @return array{status:string,at:string,by:string} */
function ars_contract_status_get(PDO $conn, int $companyId, int $bookingId): array
{
    ars_booking_status_ensure($conn);
    $st = $conn->prepare('SELECT contract_status, contract_status_at, contract_status_by FROM ars_booking_status WHERE booking_id = ? AND company_id = ?');
    $st->execute([$bookingId, $companyId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return ['status' => (string)($r['contract_status'] ?? ''), 'at' => (string)($r['contract_status_at'] ?? ''), 'by' => (string)($r['contract_status_by'] ?? '')];
}

/** booking id => contract status code, for the calendar. @param list<int> $ids @return array<int,string> */
function ars_contract_status_map(PDO $conn, int $companyId, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) {
        return [];
    }
    ars_booking_status_ensure($conn);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $conn->prepare("SELECT booking_id, contract_status FROM ars_booking_status WHERE company_id = ? AND contract_status <> '' AND booking_id IN ({$in})");
    $st->execute(array_merge([$companyId], $ids));
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['booking_id']] = (string)$r['contract_status'];
    }
    return $out;
}

/** Sets the contract status ('' = not sent). Returns the date and name saved with it. */
function ars_contract_status_save(PDO $conn, int $companyId, int $bookingId, string $status, ?int $userId, string $userName): void
{
    ars_booking_status_ensure($conn);
    if ($status !== '' && !isset(ars_contract_statuses()[$status])) {
        throw new RuntimeException('Unknown contract status.');
    }
    $chk = $conn->prepare('SELECT id FROM ars_bookings WHERE id = ? AND company_id = ?');
    $chk->execute([$bookingId, $companyId]);
    if (!$chk->fetchColumn()) {
        throw new RuntimeException('Booking not found.');
    }
    $conn->prepare('INSERT INTO ars_booking_status (booking_id, company_id, contract_status, contract_status_at, contract_status_by, updated_by, updated_by_name)
        VALUES (?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE contract_status = VALUES(contract_status), contract_status_at = VALUES(contract_status_at),
        contract_status_by = VALUES(contract_status_by), updated_by = VALUES(updated_by), updated_by_name = VALUES(updated_by_name), updated_at = NOW()')
        ->execute([$bookingId, $companyId, $status, $status === '' ? null : date('Y-m-d H:i:s'), $status === '' ? '' : mb_substr($userName, 0, 120), $userId, mb_substr($userName, 0, 120)]);
}

/** The day the guest has said they will leave early (planned only; the real check-out is a separate step). '' if none. */
function ars_leaving_on_get(PDO $conn, int $companyId, int $bookingId): string
{
    ars_booking_status_ensure($conn);
    $st = $conn->prepare('SELECT leaving_on FROM ars_booking_status WHERE booking_id = ? AND company_id = ?');
    $st->execute([$bookingId, $companyId]);
    return (string)($st->fetchColumn() ?: '');
}

/** booking_id => leaving date, for the calendar hover. */
function ars_leaving_on_map(PDO $conn, int $companyId, array $ids): array
{
    ars_booking_status_ensure($conn);
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) {
        return [];
    }
    $in = implode(',', $ids);
    $st = $conn->prepare("SELECT booking_id, leaving_on FROM ars_booking_status WHERE company_id = ? AND leaving_on IS NOT NULL AND booking_id IN ({$in})");
    $st->execute([$companyId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['booking_id']] = (string)$r['leaving_on'];
    }
    return $out;
}

/** Saves the planned leaving day ('' clears it). It must be today or later, after check-in and before the planned check-out. Changes no dates or money. */
function ars_leaving_on_save(PDO $conn, int $companyId, int $bookingId, string $date, ?int $userId, string $userName): void
{
    ars_booking_status_ensure($conn);
    $chk = $conn->prepare('SELECT check_in, check_out, status FROM ars_bookings WHERE id = ? AND company_id = ?');
    $chk->execute([$bookingId, $companyId]);
    $b = $chk->fetch(PDO::FETCH_ASSOC);
    if (!$b) {
        throw new RuntimeException('Booking not found.');
    }
    $date = trim($date);
    if ($date !== '') {
        $d = DateTime::createFromFormat('Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) {
            throw new RuntimeException('Pick a valid date.');
        }
        if ($date < date('Y-m-d')) {
            throw new RuntimeException('The leaving day cannot be in the past. If the guest has already left, use Early check-out.');
        }
        if ($date <= (string)$b['check_in'] || $date >= (string)$b['check_out']) {
            throw new RuntimeException('The leaving day must be after check-in and before the planned check-out (' . $b['check_out'] . ').');
        }
    }
    $conn->prepare('INSERT INTO ars_booking_status (booking_id, company_id, leaving_on, updated_by, updated_by_name)
        VALUES (?,?,?,?,?)
        ON DUPLICATE KEY UPDATE leaving_on = VALUES(leaving_on), updated_by = VALUES(updated_by), updated_by_name = VALUES(updated_by_name), updated_at = NOW()')
        ->execute([$bookingId, $companyId, $date === '' ? null : $date, $userId, mb_substr($userName, 0, 120)]);
}

/** Sets the stay type the calendar shows: monthly, nightly, or '' to go back to automatic. */
function ars_booking_staytype_save(PDO $conn, int $companyId, int $bookingId, string $type, ?int $userId, string $userName): void
{
    ars_booking_status_ensure($conn);
    if (!in_array($type, ['', 'monthly', 'nightly'], true)) {
        throw new RuntimeException('Choose monthly or night stay.');
    }
    $chk = $conn->prepare('SELECT id FROM ars_bookings WHERE id = ? AND company_id = ?');
    $chk->execute([$bookingId, $companyId]);
    if (!$chk->fetchColumn()) {
        throw new RuntimeException('Booking not found.');
    }
    $conn->prepare('INSERT INTO ars_booking_status (booking_id, company_id, stay_type, updated_by, updated_by_name)
        VALUES (?,?,?,?,?)
        ON DUPLICATE KEY UPDATE stay_type = VALUES(stay_type), updated_by = VALUES(updated_by),
        updated_by_name = VALUES(updated_by_name), updated_at = NOW()')
        ->execute([$bookingId, $companyId, $type, $userId, mb_substr($userName, 0, 120)]);
}

/** Sets the office's decision: renewing, vacant, or '' to clear it. */
function ars_booking_choice_save(PDO $conn, int $companyId, int $bookingId, string $choice, ?int $userId, string $userName): void
{
    ars_booking_status_ensure($conn);
    if (!in_array($choice, ['', 'renewing', 'vacant'], true)) {
        throw new RuntimeException('Choose renewing or vacant.');
    }
    $chk = $conn->prepare('SELECT id FROM ars_bookings WHERE id = ? AND company_id = ?');
    $chk->execute([$bookingId, $companyId]);
    if (!$chk->fetchColumn()) {
        throw new RuntimeException('Booking not found.');
    }
    $conn->prepare('INSERT INTO ars_booking_status (booking_id, company_id, renewal_choice, updated_by, updated_by_name)
        VALUES (?,?,?,?,?)
        ON DUPLICATE KEY UPDATE renewal_choice = VALUES(renewal_choice), updated_by = VALUES(updated_by),
        updated_by_name = VALUES(updated_by_name), updated_at = NOW()')
        ->execute([$bookingId, $companyId, $choice, $userId, mb_substr($userName, 0, 120)]);
}

/** @return array{text:string,by:string,at:string}|null */
function ars_booking_status_get(PDO $conn, int $companyId, int $bookingId): ?array
{
    ars_booking_status_ensure($conn);
    $st = $conn->prepare('SELECT status_text, updated_by_name, updated_at FROM ars_booking_status WHERE booking_id = ? AND company_id = ?');
    $st->execute([$bookingId, $companyId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r || trim((string)$r['status_text']) === '') {
        return null;
    }
    return ['text' => (string)$r['status_text'], 'by' => (string)$r['updated_by_name'], 'at' => (string)$r['updated_at']];
}

/** booking id => latest status text, for the calendar hover. @param list<int> $ids @return array<int,string> */
function ars_booking_status_map(PDO $conn, int $companyId, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) {
        return [];
    }
    ars_booking_status_ensure($conn);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $conn->prepare("SELECT booking_id, status_text FROM ars_booking_status WHERE company_id = ? AND status_text <> '' AND booking_id IN ({$in})");
    $st->execute(array_merge([$companyId], $ids));
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['booking_id']] = (string)$r['status_text'];
    }
    return $out;
}

/** Saves the text (an empty text clears it). The booking must belong to the company. */
function ars_booking_status_save(PDO $conn, int $companyId, int $bookingId, string $text, ?int $userId, string $userName): void
{
    ars_booking_status_ensure($conn);
    $chk = $conn->prepare('SELECT id FROM ars_bookings WHERE id = ? AND company_id = ?');
    $chk->execute([$bookingId, $companyId]);
    if (!$chk->fetchColumn()) {
        throw new RuntimeException('Booking not found.');
    }
    $text = mb_substr(trim(preg_replace('/\s+/', ' ', $text)), 0, 500);
    $conn->prepare('INSERT INTO ars_booking_status (booking_id, company_id, status_text, updated_by, updated_by_name)
        VALUES (?,?,?,?,?)
        ON DUPLICATE KEY UPDATE status_text = VALUES(status_text), updated_by = VALUES(updated_by),
        updated_by_name = VALUES(updated_by_name), updated_at = NOW()')
        ->execute([$bookingId, $companyId, $text, $userId, mb_substr($userName, 0, 120)]);
}

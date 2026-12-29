<?php
/**
 * Bookings and payments that WA Observer sent from the WhatsApp group (api/ars/whatsapp.php), waiting for an
 * admin on ARS → WhatsApp payments.
 *
 * A booking message is checked and kept as a waiting request (ars_wa_booking_requests); nothing is on the
 * calendar. One Confirm creates the booking exactly as the New reservation page does (ars_create_booking),
 * under the admin who confirmed, after checking again that the unit is still free. Reject keeps the reason.
 *
 * A payment message is filed in ars_wa_payments (the list Reem's agent uses) with the payment date, the
 * "received into" text and source 'observer' in extra columns, so the card can be a one-button Confirm.
 */

declare(strict_types=1);

require_once __DIR__ . '/ars_wa_payments.php';
require_once __DIR__ . '/ars_whatsapp_booking.php';
require_once __DIR__ . '/ars_create_booking.php';
require_once __DIR__ . '/ars_availability.php';
require_once __DIR__ . '/ars_permissions.php';
require_once __DIR__ . '/ars_booking_attachments.php';

function ars_wa_observer_ensure(PDO $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    ars_wa_payments_ensure($conn);
    $conn->exec("CREATE TABLE IF NOT EXISTS ars_wa_booking_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        company_id INT NOT NULL,
        unit_id INT NOT NULL,
        unit_label VARCHAR(80) NOT NULL,
        guest_name VARCHAR(200) NOT NULL,
        guest_phone VARCHAR(40) NULL,
        guest_email VARCHAR(190) NULL,
        check_in DATE NOT NULL,
        check_out DATE NOT NULL,
        nights INT NOT NULL,
        num_guests INT NULL,
        amount_text VARCHAR(160) NULL,
        payload LONGTEXT NOT NULL,
        message_text TEXT NULL,
        request_id VARCHAR(80) NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'waiting',
        booking_id INT NULL,
        decided_by INT NULL,
        decided_at DATETIME NULL,
        reject_reason VARCHAR(500) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_ars_wa_bkreq_request (request_id),
        KEY idx_ars_wa_bkreq_status (company_id, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $conn->exec("CREATE TABLE IF NOT EXISTS ars_wa_account_hints (
        company_id INT NOT NULL,
        payment_method VARCHAR(30) NOT NULL,
        hint_key VARCHAR(160) NOT NULL,
        account_code VARCHAR(30) NOT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (company_id, payment_method, hint_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $have = $conn->query('SHOW COLUMNS FROM ars_wa_payments')->fetchAll(PDO::FETCH_COLUMN) ?: [];
    foreach (['payment_date' => 'DATE NULL', 'account_hint' => 'VARCHAR(160) NULL', 'source' => 'VARCHAR(20) NULL', 'booking_request_id' => 'INT NULL'] as $col => $def) {
        if (!in_array($col, $have, true)) {
            $conn->exec("ALTER TABLE ars_wa_payments ADD COLUMN {$col} {$def}");
        }
    }
    $done = true;
}

/** Where the receipts of a payment wait while its booking request is not confirmed yet. */
function ars_wa_observer_stash_dir(int $requestId): string
{
    return dirname(__DIR__, 3) . '/uploads/ars_wa_pending/' . $requestId;
}

/** Keeps one receipt aside for a booking that does not exist yet; same checks as a booking attachment. */
function ars_wa_observer_stash_file(array $request, array $file): array
{
    $name = preg_replace('/[^\w.\- ()]+/u', '_', (string)($file['name'] ?? 'receipt')) ?: 'receipt';
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $size = (int)($file['size'] ?? 0);
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || $size <= 0 || $size > 10 * 1024 * 1024) {
        return ['success' => false, 'error' => 'File must be between 1 byte and 10 MB.'];
    }
    if (!in_array($ext, ars_booking_attachment_allowed_extensions(), true)) {
        return ['success' => false, 'error' => 'File type not allowed.'];
    }
    $dir = ars_wa_observer_stash_dir((int)$request['id']);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['success' => false, 'error' => 'could not be kept'];
    }
    $to = $dir . '/' . bin2hex(random_bytes(6)) . '__' . $name;
    return @copy((string)$file['tmp_name'], $to) ? ['success' => true, 'attachment' => ['id' => 0]] : ['success' => false, 'error' => 'could not be kept'];
}

/**
 * The booking now exists: the payments that waited for it get its number, and their receipts move onto it.
 * They stay waiting for an admin's check on the Payments tab.
 */
function ars_wa_observer_link_payments(PDO $conn, int $requestId, int $bookingId, string $bookingNumber, int $guestId, int $cid): void
{
    $dir = ars_wa_observer_stash_dir($requestId);
    $files = is_dir($dir) ? (glob($dir . '/*') ?: []) : [];
    $ids = [];
    foreach ($files as $path) {
        $orig = preg_replace('/^[0-9a-f]{12}__/', '', basename($path));
        $up = ars_booking_attachment_upload($conn, $cid, $bookingId, ['name' => $orig, 'tmp_name' => $path, 'size' => filesize($path), 'error' => UPLOAD_ERR_OK, 'jarvis' => true], null, 'payment_receipt', null);
        if (!empty($up['success'])) {
            $ids[] = (int)($up['attachment']['id'] ?? 0);
            @unlink($path);
        }
    }
    ars_wa_observer_clear_stash($requestId);   // a slip that could not be moved is not kept lying around
    $conn->prepare("UPDATE ars_wa_payments SET booking_id = ?, booking_number = ?, guest_id = ?, attachment_id = COALESCE(attachment_id, ?)
        WHERE booking_request_id = ? AND booking_id = 0 AND status = 'waiting'")
        ->execute([$bookingId, $bookingNumber, $guestId, $ids[0] ?? null, $requestId]);
    $conn->prepare("UPDATE ars_wa_payments SET guest_note = REPLACE(guest_note, ' (not confirmed yet)', '') WHERE booking_request_id = ?")->execute([$requestId]);

    // Filing could not check the balance (no booking yet): payments that together are more than the booking owes are rejected.
    $b = $conn->prepare('SELECT * FROM ars_bookings WHERE id = ? AND company_id = ?');
    $b->execute([$bookingId, $cid]);
    if ($booking = $b->fetch(PDO::FETCH_ASSOC)) {
        $left = ars_wa_balance($conn, $booking)['balance'];
        $ps = $conn->prepare("SELECT id, amount FROM ars_wa_payments WHERE booking_request_id = ? AND booking_id = ? AND status = 'waiting' ORDER BY id");
        $ps->execute([$requestId, $bookingId]);
        foreach ($ps->fetchAll(PDO::FETCH_ASSOC) as $p) {
            if ((float)$p['amount'] - $left > 0.004) {
                $conn->prepare("UPDATE ars_wa_payments SET status = 'rejected', decided_at = NOW(), reject_reason = ? WHERE id = ? AND status = 'waiting'")
                    ->execute(['More than the balance of the booking (AED ' . number_format(max($left, 0), 2) . ' left)', (int)$p['id']]);
            } else {
                $left -= (float)$p['amount'];
            }
        }
    }
}

function ars_wa_observer_clear_stash(int $requestId): void
{
    $dir = ars_wa_observer_stash_dir($requestId);
    foreach (glob($dir . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($dir);
}

/**
 * Payments that are still waiting for a booking request that has been decided since: the booking was confirmed or
 * rejected at the very moment the payment was filed, or linking failed. Run when the page opens, so none stays stuck.
 */
function ars_wa_observer_fix_orphans(PDO $conn, int $cid): void
{
    $s = $conn->prepare("SELECT DISTINCT r.id, r.status, r.booking_id, b.booking_number, b.guest_id
        FROM ars_wa_payments w
        JOIN ars_wa_booking_requests r ON r.id = w.booking_request_id
        LEFT JOIN ars_bookings b ON b.id = r.booking_id
        WHERE w.company_id = ? AND w.booking_id = 0 AND w.status = 'waiting' AND r.status IN ('confirmed', 'rejected')");
    $s->execute([$cid]);
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
        try {
            if ($r['status'] === 'confirmed' && (int)$r['booking_id'] > 0) {
                ars_wa_observer_link_payments($conn, (int)$r['id'], (int)$r['booking_id'], (string)$r['booking_number'], (int)$r['guest_id'], $cid);
            } else {
                $conn->prepare("UPDATE ars_wa_payments SET status = 'rejected', reject_reason = 'Its booking request was rejected', decided_at = NOW()
                    WHERE booking_request_id = ? AND booking_id = 0 AND status = 'waiting'")->execute([(int)$r['id']]);
                ars_wa_observer_clear_stash((int)$r['id']);
            }
        } catch (Throwable $e) {
            error_log('ARS WhatsApp observer orphan payment: ' . $e->getMessage());
        }
    }
}

function ars_wa_observer_hint_key(string $hint): string
{
    return mb_substr(trim(preg_replace('/\s+/', ' ', strtolower($hint))), 0, 160);
}

/** An admin confirmed "Emirates NBD Main" into this account: the next payment that says it is one tap. */
function ars_wa_observer_learn(PDO $conn, int $cid, string $method, string $hint, string $accountCode): void
{
    $k = ars_wa_observer_hint_key($hint);
    if ($k === '' || $accountCode === '') {
        return;
    }
    $conn->prepare('INSERT INTO ars_wa_account_hints (company_id, payment_method, hint_key, account_code) VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE account_code = VALUES(account_code), updated_at = NOW()')->execute([$cid, $method, $k, $accountCode]);
}

/**
 * The receipt account of this method that the "received into" text means: the one an admin picked for the same
 * text before, else the only account, else the one whose name has all of the text's words; '' when unsure.
 */
function ars_wa_observer_account(PDO $conn, int $cid, string $method, array $options, string $hint): string
{
    $codes = array_map(fn($o) => (string)$o['code'], $options);
    $k = ars_wa_observer_hint_key($hint);
    if ($k !== '') {
        $l = $conn->prepare('SELECT account_code FROM ars_wa_account_hints WHERE company_id = ? AND payment_method = ? AND hint_key = ?');
        $l->execute([$cid, $method, $k]);
        $c = (string)($l->fetchColumn() ?: '');
        if ($c !== '' && in_array($c, $codes, true)) {
            return $c;
        }
    }
    if (count($options) === 1) {
        return (string)$options[0]['code'];
    }
    $words = preg_split('/[^a-z0-9]+/', strtolower($hint), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $words = array_values(array_diff($words, ['main', 'account', 'acc', 'bank', 'the', 'into', 'to']));
    if (!$words) {
        return '';
    }
    $hit = [];
    foreach ($options as $o) {
        $hay = strtolower($o['code'] . ' ' . $o['name']);
        $all = true;
        foreach ($words as $w) {
            if (!str_contains($hay, $w)) {
                $all = false;
                break;
            }
        }
        if ($all) {
            $hit[] = (string)$o['code'];
        }
    }
    return count($hit) === 1 ? $hit[0] : '';
}

/** Owner, Admin or ARS Core taps Confirm: the booking is created and goes on the calendar. Returns [ok, message]. */
function ars_wa_booking_request_confirm(PDO $conn, int $id, int $userId): array
{
    ars_wa_observer_ensure($conn);
    if (!ars_wa_can_confirm($conn, $userId)) {
        return [false, 'Only Owner, Admin or ARS Core can confirm.'];
    }
    // Claim it, so two taps never make two bookings. A claim that is over 5 minutes old died halfway (decided_at
    // holds the time of the claim until the request is finished): it can be taken again.
    $claim = $conn->prepare("UPDATE ars_wa_booking_requests SET status = 'confirming', decided_at = NOW()
        WHERE id = ? AND (status = 'waiting' OR (status = 'confirming' AND decided_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)))");
    $claim->execute([$id]);
    if ($claim->rowCount() !== 1) {
        return [false, 'That request is not waiting any more.'];
    }
    $s = $conn->prepare('SELECT * FROM ars_wa_booking_requests WHERE id = ?');
    $s->execute([$id]);
    $r = $s->fetch(PDO::FETCH_ASSOC);
    $back = function (string $msg) use ($conn, $id): array {
        $conn->prepare("UPDATE ars_wa_booking_requests SET status = 'waiting', decided_at = NULL WHERE id = ? AND status = 'confirming'")->execute([$id]);
        return [false, $msg];
    };

    $cid = (int)$r['company_id'];
    $q = json_decode((string)$r['payload'], true);
    if (!is_array($q)) {
        return $back('The saved request is damaged. Reject it and ask for the message again.');
    }
    $conf = ars_wa_booking_conflicts($conn, (int)$r['unit_id'], $r['check_in'], $r['check_out'], (string)($q['internal_notes'] ?? ''));
    if ($conf['unavailable'] || $conf['same_code']) {
        return $back('Unit ' . $r['unit_label'] . ' is not free for these nights any more: ' . implode(', ', array_merge($conf['unavailable'], $conf['same_code'])) . '. Reject this request.');
    }

    $newGuestId = 0;
    try {
        $guest = ars_wa_booking_find_guest($conn, $cid, (string)$r['guest_phone'], (string)$r['guest_email']);
        if ($guest) {
            $guestId = (int)$guest['id'];
            if (empty($guest['is_active'])) {
                $conn->prepare('UPDATE ars_guests SET is_active = 1 WHERE id = ? AND company_id = ?')->execute([$guestId, $cid]);
            }
        } else {
            [$fn, $ln] = ars_wa_booking_split_name(trim(preg_replace('/^(mr|mrs|ms|miss|dr)\.?\s+/i', '', (string)$r['guest_name'])));
            $conn->prepare('INSERT INTO ars_guests (company_id, first_name, last_name, email, phone) VALUES (?, ?, ?, ?, ?)')
                ->execute([$cid, mb_substr($fn, 0, 100), mb_substr($ln, 0, 100), $r['guest_email'] ?: null, $r['guest_phone'] ?: null]);
            $guestId = $newGuestId = (int)$conn->lastInsertId();
        }
        $q['guest_id'] = $guestId;
        $q['unit_id'] = (int)$r['unit_id'];
        $q['internal_notes'] = trim((string)($q['internal_notes'] ?? '') . "\nConfirmed in ARS → WhatsApp payments");
        $made = ars_create_booking($conn, $cid, $q, $userId, getArsSettings($conn, $cid));
    } catch (Throwable $e) {
        error_log('ARS WhatsApp booking request confirm: ' . $e->getMessage());
        $made = ['ok' => false, 'error' => 'Something went wrong on the server.'];
    }
    if (empty($made['ok'])) {
        if ($newGuestId > 0) {
            $conn->prepare('DELETE FROM ars_guests WHERE id = ? AND company_id = ?')->execute([$newGuestId, $cid]);
        }
        return $back((string)($made['error'] ?? 'The booking was not created.'));
    }
    $conn->prepare("UPDATE ars_wa_booking_requests SET status = 'confirmed', booking_id = ?, decided_by = ?, decided_at = NOW() WHERE id = ?")
        ->execute([(int)$made['booking_id'], $userId, $id]);
    try {
        ars_wa_observer_link_payments($conn, $id, (int)$made['booking_id'], (string)($made['booking_number'] ?? ''), (int)$guestId, $cid);
    } catch (Throwable $e) {
        error_log('ARS WhatsApp booking request: linking payments failed: ' . $e->getMessage());
    }
    return [true, 'Booking ' . ($made['booking_number'] ?? '') . ' created. It is on the calendar.'];
}

function ars_wa_booking_request_reject(PDO $conn, int $id, int $userId, string $reason): array
{
    ars_wa_observer_ensure($conn);
    if (!ars_wa_can_confirm($conn, $userId)) {
        return [false, 'Only Owner, Admin or ARS Core can reject.'];
    }
    $reason = trim($reason);
    if (mb_strlen($reason) < 3) {
        return [false, 'Write why it is rejected.'];
    }
    $u = $conn->prepare("UPDATE ars_wa_booking_requests SET status = 'rejected', reject_reason = ?, decided_by = ?, decided_at = NOW() WHERE id = ? AND (status = 'waiting' OR (status = 'confirming' AND decided_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)))");
    $u->execute([mb_substr($reason, 0, 500), $userId, $id]);
    if ($u->rowCount() !== 1) {
        return [false, 'That request is not waiting any more.'];
    }
    // Payments that waited for this booking cannot go anywhere: they are rejected with it.
    $conn->prepare("UPDATE ars_wa_payments SET status = 'rejected', reject_reason = 'Its booking request was rejected', decided_by = ?, decided_at = NOW()
        WHERE booking_request_id = ? AND booking_id = 0 AND status = 'waiting'")->execute([$userId, $id]);
    ars_wa_observer_clear_stash($id);
    return [true, 'Rejected. Nothing was booked.'];
}

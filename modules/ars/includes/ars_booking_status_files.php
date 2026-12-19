<?php
/**
 * Files the office attaches to a booking's status line (a signed notice, a screenshot of the guest's message, ...).
 * Same rules as the unit documents: company-scoped, extension and type checked, kept in a folder the web server
 * refuses to serve, read only through booking_status_file.php after the session check.
 */
declare(strict_types=1);

require_once __DIR__ . '/ars_guest_attachments.php';

function ars_bsf_root(): string
{
    return dirname(__DIR__, 3) . '/uploads/ars_booking_status';
}

function ars_bsf_ensure(PDO $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $conn->exec("CREATE TABLE IF NOT EXISTS ars_booking_status_files (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        company_id INT NOT NULL,
        booking_id INT NOT NULL,
        original_name VARCHAR(255) NOT NULL,
        relative_path VARCHAR(500) NOT NULL,
        file_size INT UNSIGNED NOT NULL DEFAULT 0,
        uploaded_by INT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_bsf (company_id, booking_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $root = ars_bsf_root();
    ars_guest_attachments_ensure_writable_dir($root);
    $ht = $root . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "Options -Indexes\n<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
    }
}

/** booking id => list of [id, name]. @param list<int> $ids @return array<int,list<array{id:int,name:string}>> */
function ars_bsf_map(PDO $conn, int $companyId, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) {
        return [];
    }
    ars_bsf_ensure($conn);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $conn->prepare("SELECT id, booking_id, original_name FROM ars_booking_status_files WHERE company_id = ? AND booking_id IN ({$in}) ORDER BY id");
    $st->execute(array_merge([$companyId], $ids));
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['booking_id']][] = ['id' => (int)$r['id'], 'name' => (string)$r['original_name']];
    }
    return $out;
}

/** @param array{name?:string,tmp_name?:string,error?:int,size?:int} $file @return array{id:int,name:string} */
function ars_bsf_upload(PDO $conn, int $companyId, int $bookingId, array $file, ?int $userId): array
{
    ars_bsf_ensure($conn);
    $chk = $conn->prepare('SELECT id FROM ars_bookings WHERE id = ? AND company_id = ?');
    $chk->execute([$bookingId, $companyId]);
    if (!$chk->fetchColumn()) {
        throw new RuntimeException('Booking not found.');
    }
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Upload failed. The file may be too large.');
    }
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > 10 * 1024 * 1024) {
        throw new RuntimeException('The file must be 10 MB or smaller.');
    }
    $orig = (string)($file['name'] ?? 'file');
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    if (!in_array($ext, ars_guest_attachment_allowed_extensions(), true)) {
        throw new RuntimeException('This file type is not allowed.');
    }
    $mime = class_exists('finfo') ? (string)(new finfo(FILEINFO_MIME_TYPE))->file((string)$file['tmp_name']) : '';
    $expected = ars_guest_attachment_mime_map()[$ext] ?? '';
    if ($mime !== '') {
        $ok = $mime === $expected
            || ($ext === 'txt' && str_starts_with($mime, 'text/'))
            || (str_starts_with($ext, 'jp') && $mime === 'image/jpeg')
            || (str_starts_with($mime, 'image/') && in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true));
        if (!$ok) {
            throw new RuntimeException('The file content does not match its type.');
        }
    }
    $dir = ars_bsf_root() . '/' . $companyId . '/' . $bookingId;
    if (!ars_guest_attachments_ensure_writable_dir($dir)) {
        throw new RuntimeException('Could not create the upload folder.');
    }
    $stored = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file((string)$file['tmp_name'], $dir . '/' . $stored)) {
        throw new RuntimeException('Could not save the uploaded file.');
    }
    $safe = substr(preg_replace('/[^\w.\- ()]+/u', '_', $orig) ?: 'file.' . $ext, 0, 240);
    $rel = 'uploads/ars_booking_status/' . $companyId . '/' . $bookingId . '/' . $stored;
    try {
        $conn->prepare('INSERT INTO ars_booking_status_files (company_id, booking_id, original_name, relative_path, file_size, uploaded_by) VALUES (?,?,?,?,?,?)')
            ->execute([$companyId, $bookingId, $safe, $rel, $size, $userId]);
    } catch (Throwable $e) {
        @unlink($dir . '/' . $stored);
        throw $e;
    }
    return ['id' => (int)$conn->lastInsertId(), 'name' => $safe];
}

/** @return array{path:string,name:string}|null */
function ars_bsf_resolve(PDO $conn, int $companyId, int $fileId): ?array
{
    ars_bsf_ensure($conn);
    $st = $conn->prepare('SELECT original_name, relative_path FROM ars_booking_status_files WHERE id = ? AND company_id = ?');
    $st->execute([$fileId, $companyId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        return null;
    }
    $abs = dirname(__DIR__, 3) . '/' . ltrim((string)$r['relative_path'], '/');
    return is_file($abs) ? ['path' => $abs, 'name' => (string)$r['original_name']] : null;
}

function ars_bsf_delete(PDO $conn, int $companyId, int $fileId): void
{
    ars_bsf_ensure($conn);
    $st = $conn->prepare('SELECT relative_path FROM ars_booking_status_files WHERE id = ? AND company_id = ?');
    $st->execute([$fileId, $companyId]);
    $rel = $st->fetchColumn();
    if ($rel === false) {
        throw new RuntimeException('File not found.');
    }
    $conn->prepare('DELETE FROM ars_booking_status_files WHERE id = ? AND company_id = ?')->execute([$fileId, $companyId]);
    $abs = dirname(__DIR__, 3) . '/' . ltrim((string)$rel, '/');
    if (is_file($abs)) {
        @unlink($abs);
    }
}

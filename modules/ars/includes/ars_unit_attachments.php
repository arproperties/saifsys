<?php
/**
 * ARS unit documents — files kept on a unit (title deed, permit, floor plan, ...).
 *
 * Same rules as ars_guest_attachments.php: company-scoped, extension + MIME
 * checked, stored in a folder the web server refuses to serve. A file is only
 * ever read through unit_document_view.php, after the session and unit checks.
 * Unlike unit photos, these never appear on the public listing.
 */

declare(strict_types=1);

// Allowed file types, MIME map and the folder helper are shared with guest documents.
require_once __DIR__ . '/ars_guest_attachments.php';

function ars_unit_attachments_storage_root(): string {
    return dirname(__DIR__, 3) . '/uploads/ars_unit_attachments';
}

function ars_unit_attachments_ensure_schema(PDO $conn): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $conn->exec("
        CREATE TABLE IF NOT EXISTS ars_unit_attachments (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            company_id INT NOT NULL,
            unit_id INT NOT NULL,
            original_name VARCHAR(255) NOT NULL,
            stored_name VARCHAR(255) NOT NULL,
            relative_path VARCHAR(500) NOT NULL,
            mime_type VARCHAR(120) NOT NULL,
            file_size INT UNSIGNED NOT NULL DEFAULT 0,
            uploaded_by INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_ars_uatt_unit (company_id, unit_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $root = ars_unit_attachments_storage_root();
    if (!ars_guest_attachments_ensure_writable_dir($root)) {
        error_log('ars_unit_attachments: storage root not writable: ' . $root);
    }
    $ht = $root . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, implode("\n", [
            'Options -Indexes',
            '<IfModule mod_authz_core.c>',
            '  Require all denied',
            '</IfModule>',
            '<IfModule !mod_authz_core.c>',
            '  Order allow,deny',
            '  Deny from all',
            '</IfModule>',
            '',
        ]));
    }
}

/** Bootstrap icon for a file name, by its extension. */
function ars_unit_attachment_icon(string $filename): string {
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    if ($ext === 'pdf') {
        return 'bi-file-earmark-pdf';
    }
    if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
        return 'bi-file-earmark-image';
    }
    if (in_array($ext, ['doc', 'docx'], true)) {
        return 'bi-file-earmark-word';
    }
    if (in_array($ext, ['xls', 'xlsx'], true)) {
        return 'bi-file-earmark-excel';
    }
    return 'bi-file-earmark-text';
}

/** "340 KB" / "1.2 MB" */
function ars_unit_attachment_size_label(int $bytes): string {
    if ($bytes >= 1024 * 1024) {
        return number_format($bytes / (1024 * 1024), 1) . ' MB';
    }
    return max(1, (int)round($bytes / 1024)) . ' KB';
}

/**
 * @return list<array<string,mixed>>
 */
function ars_unit_attachments_list(PDO $conn, int $companyId, int $unitId): array {
    ars_unit_attachments_ensure_schema($conn);
    $stmt = $conn->prepare("
        SELECT a.id, a.original_name, a.mime_type, a.file_size, a.uploaded_by, a.created_at,
               u.fullname AS uploaded_by_name
        FROM ars_unit_attachments a
        LEFT JOIN `user` u ON u.id = a.uploaded_by
        WHERE a.company_id = ? AND a.unit_id = ?
        ORDER BY a.id DESC
    ");
    $stmt->execute([$companyId, $unitId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * Save one uploaded file on the unit.
 *
 * @param array{name?:string,tmp_name?:string,error?:int,size?:int} $file
 * @return array{success:bool,error:?string,attachment:?array}
 */
function ars_unit_attachment_upload(PDO $conn, int $companyId, int $unitId, array $file, ?int $userId): array {
    ars_unit_attachments_ensure_schema($conn);

    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $tooBig = in_array((int)($file['error'] ?? 0), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
        return [
            'success' => false,
            'error' => $tooBig ? 'The file is too large.' : 'Upload failed (error code ' . (int)($file['error'] ?? 0) . ').',
            'attachment' => null,
        ];
    }
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > 10 * 1024 * 1024) {
        return ['success' => false, 'error' => 'The file must be 10 MB or smaller.', 'attachment' => null];
    }

    $orig = (string)($file['name'] ?? 'file');
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    if (!in_array($ext, ars_guest_attachment_allowed_extensions(), true)) {
        return ['success' => false, 'error' => 'This file type is not allowed.', 'attachment' => null];
    }

    $mime = '';
    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string)$finfo->file((string)$file['tmp_name']);
    } elseif (function_exists('mime_content_type')) {
        $mime = (string)@mime_content_type((string)$file['tmp_name']);
    }
    $expected = ars_guest_attachment_mime_map()[$ext] ?? '';
    if ($mime === '') {
        $mime = $expected !== '' ? $expected : 'application/octet-stream';
    } else {
        $mimeOk = $mime === $expected
            || ($ext === 'txt' && str_starts_with($mime, 'text/'))
            || (str_starts_with($ext, 'jp') && $mime === 'image/jpeg')
            || (str_starts_with($mime, 'image/') && in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true));
        if (!$mimeOk) {
            return ['success' => false, 'error' => 'The file content does not match its type (' . $mime . ').', 'attachment' => null];
        }
    }

    $dir = ars_unit_attachments_storage_root() . '/' . $companyId . '/' . $unitId;
    if (!ars_guest_attachments_ensure_writable_dir($dir)) {
        return [
            'success' => false,
            'error' => 'Could not create the upload folder. Make sure uploads/ars_unit_attachments is writable.',
            'attachment' => null,
        ];
    }

    $stored = bin2hex(random_bytes(16)) . '.' . $ext;
    $dest = $dir . '/' . $stored;
    if (!move_uploaded_file((string)$file['tmp_name'], $dest)) {
        return ['success' => false, 'error' => 'Could not save the uploaded file.', 'attachment' => null];
    }

    $rel = 'uploads/ars_unit_attachments/' . $companyId . '/' . $unitId . '/' . $stored;
    $safeOrig = substr(preg_replace('/[^\w.\- ()]+/u', '_', $orig) ?: 'file.' . $ext, 0, 240);

    try {
        $conn->prepare("
            INSERT INTO ars_unit_attachments
                (company_id, unit_id, original_name, stored_name, relative_path, mime_type, file_size, uploaded_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([$companyId, $unitId, $safeOrig, $stored, $rel, $mime, $size, $userId]);
    } catch (Throwable $e) {
        @unlink($dest); // no row, so no file either
        throw $e;
    }

    return [
        'success' => true,
        'error' => null,
        'attachment' => [
            'id' => (int)$conn->lastInsertId(),
            'original_name' => $safeOrig,
            'mime_type' => $mime,
            'file_size' => $size,
        ],
    ];
}

/**
 * @return array{success:bool,error:?string,path:?string,filename:?string,mime:?string}
 */
function ars_unit_attachment_resolve(PDO $conn, int $companyId, int $unitId, int $attachmentId): array {
    ars_unit_attachments_ensure_schema($conn);
    $stmt = $conn->prepare("
        SELECT * FROM ars_unit_attachments
        WHERE id = ? AND company_id = ? AND unit_id = ?
        LIMIT 1
    ");
    $stmt->execute([$attachmentId, $companyId, $unitId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['success' => false, 'error' => 'Document not found.', 'path' => null, 'filename' => null, 'mime' => null];
    }
    $abs = dirname(__DIR__, 3) . '/' . ltrim((string)$row['relative_path'], '/');
    if (!is_file($abs)) {
        return ['success' => false, 'error' => 'Document file missing on disk.', 'path' => null, 'filename' => null, 'mime' => null];
    }
    return [
        'success' => true,
        'error' => null,
        'path' => $abs,
        'filename' => (string)$row['original_name'],
        // Served type comes from the extension, never from the stored mime.
        'mime' => ars_guest_attachment_serve_mime((string)$row['original_name']),
    ];
}

/**
 * Delete a document row and its file.
 *
 * @return array{success:bool,error:?string,original_name:?string}
 */
function ars_unit_attachment_delete(PDO $conn, int $companyId, int $unitId, int $attachmentId): array {
    ars_unit_attachments_ensure_schema($conn);
    $stmt = $conn->prepare("
        SELECT * FROM ars_unit_attachments
        WHERE id = ? AND company_id = ? AND unit_id = ?
        LIMIT 1
    ");
    $stmt->execute([$attachmentId, $companyId, $unitId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['success' => false, 'error' => 'Document not found.', 'original_name' => null];
    }
    $conn->prepare("DELETE FROM ars_unit_attachments WHERE id = ? AND company_id = ? AND unit_id = ?")
        ->execute([$attachmentId, $companyId, $unitId]);

    $abs = dirname(__DIR__, 3) . '/' . ltrim((string)$row['relative_path'], '/');
    if (is_file($abs)) {
        @unlink($abs);
    }
    return ['success' => true, 'error' => null, 'original_name' => (string)$row['original_name']];
}

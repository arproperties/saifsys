<?php
/**
 * Unit documents — upload / delete, from the Documents card on unit_edit.php.
 * Company-scoped through arsPageAuth(); the unit is re-checked on every call.
 */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/includes/ars_helpers.php';
require_once __DIR__ . '/includes/ars_permissions.php';
require_once __DIR__ . '/includes/ars_unit_attachments.php';

header('Content-Type: application/json');
$arsCompanyId = arsPageAuth($conn);
ars_ajax_csrf_verify();

$userId = current_user_id();
$action = (string)($_POST['action'] ?? '');
$unitId = (int)($_POST['unit_id'] ?? 0);

if ($unitId <= 0) {
    echo json_encode(['success' => false, 'error' => 'Missing unit_id']);
    exit;
}
try {
    ars_assert_unit_usable_for_ars($conn, $unitId, $arsCompanyId);
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'error' => 'Unit not found']);
    exit;
}

try {
    switch ($action) {

        case 'upload': {
            $files = $_FILES['documents'] ?? null;
            $count = is_array($files['name'] ?? null) ? count($files['name']) : 0;
            if ($count === 0) {
                echo json_encode(['success' => false, 'error' => 'No file uploaded.']);
                exit;
            }
            $uploaded = 0;
            $errors = [];
            for ($i = 0; $i < $count; $i++) {
                $one = [
                    'name' => $files['name'][$i] ?? '',
                    'tmp_name' => $files['tmp_name'][$i] ?? '',
                    'error' => $files['error'][$i] ?? UPLOAD_ERR_NO_FILE,
                    'size' => $files['size'][$i] ?? 0,
                ];
                $up = ars_unit_attachment_upload($conn, $arsCompanyId, $unitId, $one, $userId);
                if ($up['success']) {
                    $uploaded++;
                } else {
                    $errors[] = (string)$one['name'] . ': ' . (string)$up['error'];
                }
            }
            echo json_encode([
                'success' => $uploaded > 0,
                'uploaded' => $uploaded,
                'errors' => $errors,
                'error' => $uploaded > 0 ? null : implode("\n", $errors),
            ]);
            break;
        }

        case 'delete': {
            $attachmentId = (int)($_POST['attachment_id'] ?? 0);
            if ($attachmentId <= 0) {
                echo json_encode(['success' => false, 'error' => 'Missing document.']);
                exit;
            }
            $res = ars_unit_attachment_delete($conn, $arsCompanyId, $unitId, $attachmentId);
            echo json_encode($res['success'] ? ['success' => true] : ['success' => false, 'error' => $res['error']]);
            break;
        }

        default:
            echo json_encode(['success' => false, 'error' => 'Unknown action']);
    }
} catch (Throwable $e) {
    error_log('[ARS unit documents] ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Server error. Please try again.']);
}

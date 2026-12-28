<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/url_helper.php';
require_once __DIR__ . '/../includes/AuditService.php';
require_once __DIR__ . '/../includes/audit_bridge.php';
require_once __DIR__ . '/../lib/Guard.php';
require_once __DIR__ . '/includes/hr_employee_lifecycle.php';
require_once __DIR__ . '/includes/hr_schedule_helper.php';
require_once __DIR__ . '/includes/hr_weekly_off.php';
require_once __DIR__ . '/includes/hr_weekly_off_plans.php';
require_once __DIR__ . '/includes/hr_document_file_helper.php';
require_once __DIR__ . '/includes/hr_loans.php';
require_once __DIR__ . '/includes/employee_view/load_employee.php';
require_once __DIR__ . '/includes/employee_view/load_payroll.php';
require_once __DIR__ . '/../modules/operations/includes/ops_pin.php';
require_once __DIR__ . '/../modules/operations/includes/ops_attendance_reminder.php';
require_once __DIR__ . '/includes/hr_employee_login.php';
require_once __DIR__ . '/includes/hr_fleet.php';
require_once __DIR__ . '/includes/hr_employee_bills.php';
require_once __DIR__ . '/includes/hr_upload_guard.php';
require_once __DIR__ . '/includes/hr_required_docs.php';
require_once __DIR__ . '/includes/hr_shift_templates.php';
require_once __DIR__ . '/includes/hr_comp_off.php';
require_once __DIR__ . '/includes/hr_leave_withdraw.php';
require_once __DIR__ . '/includes/hr_adjust_attachment.php';
require_once __DIR__ . '/includes/hr_bonus_month.php';

$roles = current_user_roles($conn);
$isWorkerSelfService = Guard::isWorker($roles);
$isOwner = in_array('Owner', $roles);
// Issue loans / record cash repayments: same as cash_advances.php (Owner, Admin, HR).
$canManageLoans = !$isWorkerSelfService && (bool) array_intersect($roles, ['Owner', 'Admin', 'HR']);
// Hand out a staff app PIN: the same people who can create a login, because it
// is the same decision — who gets into the company's systems from a phone.
$canManageOpsPin = $canManageLoans;

if (!function_exists('app_get_setting')) {
    function app_get_setting(PDO $conn, string $key, $default = '')
    {
        static $cache = [];
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }
        $stmt = $conn->prepare("SELECT `value` FROM settings WHERE `key` = ? LIMIT 1");
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();
        if ($value === false || $value === null) {
            $cache[$key] = $default;
            return $default;
        }
        $cache[$key] = $value;
        return $value;
    }
}

if (!$isWorkerSelfService) {
require_role(['Owner','Admin','HR'], $conn);
}

// For workers, get employee ID from session (clean URL) or GET (backward compatibility)
// For admins/HR, get from GET parameter
if ($isWorkerSelfService) {
    $selfEmployeeId = Guard::currentEmployeeId($conn);
    if (!$selfEmployeeId) {
        http_response_code(500);
        echo "Your employee profile is not linked yet. Please contact HR.";
        exit;
    }
    // Workers always use their own ID from session, ignore URL parameter for security
    $employee_id = (string)$selfEmployeeId;
    // Store in session for clean URLs
    $_SESSION['employee_view_id'] = $employee_id;
} else {
    // Admins/HR can view any employee via GET parameter
$employee_id = isset($_GET['id']) ? trim($_GET['id']) : '';
if ($employee_id === '') {
    http_response_code(400);
    echo "Missing employee id.";
    exit;
    }
}

$workerReadOnly = $isWorkerSelfService;

if ($workerReadOnly && $_SERVER['REQUEST_METHOD'] === 'POST') {
    // Workers may only send their own self-service actions. The URL and Referer
    // are never trusted here: a worker controls both.
    $allowedActions = ['leave_create', 'cash_advance_request', 'add_expense', 'add_emergency_contact', 'del_emergency_contact', 'update_contact_info'];
    // Every other action this page handles. Each handler runs on its own, so a
    // request naming one of these is refused even next to an allowed action.
    // A new staff-only action on this page belongs in this list.
    $staffActions = [
        'add_asset', 'edit_asset', 'del_asset', 'lost_asset', 'return_asset',
        'add_bill', 'edit_bill', 'del_bill', 'approve_bill', 'remove_evidence',
        'add_bill_item', 'edit_bill_item', 'del_bill_item',
        'add_bonus', 'edit_bonus', 'del_bonus',
        'add_cash_adv', 'del_cash_adv', 'approve_cash_adv', 'reject_cash_adv',
        'add_deduction', 'del_deduction', 'attach_adj', 'remove_adj',
        'add_history', 'del_history', 'add_note', 'del_note',
        'add_training', 'del_training', 'update_training_status',
        'doc_action', 'delete_doc_id', 'leave_change_status', 'save_schedule', 'copy_schedule', 'shift_template_save', 'shift_template_delete',
        'employee_avatar_upload', 'employee_avatar_delete', 'save_required_doc_reason', 'save_reminder', 'save_weekly_off',
    ];
    $postedKeys = array_keys($_POST);
    $isAllowedAction = array_intersect($postedKeys, $allowedActions)
        && !array_intersect($postedKeys, $staffActions);

    if (!$isAllowedAction) {
        require_once __DIR__ . '/../includes/AuditService.php';
        AuditService::log([
            'action' => 'forbidden_mutation',
            'object_type' => 'employee_self_service',
            'object_id' => $employee_id,
            'summary' => 'Worker attempted to modify a restricted tab',
            'success' => false,
        ]);
        http_response_code(403);
        echo "This action is not permitted.";
        exit;
    }
}

/* ------------------------------------
   Helper function to log employee activities
------------------------------------- */
function logEmployeeActivity(PDO $conn, int $employeeId, string $actionType, string $description, ?string $changedField = null, ?string $oldValue = null, ?string $newValue = null, ?int $performedBy = null): void {
    try {
        $performedBy = $performedBy ?? ($_SESSION['user']['id'] ?? null);
        $ipAddress = $_SERVER['REMOTE_ADDR'] ?? null;
        
        $stmt = $conn->prepare("
            INSERT INTO employee_activity_log 
            (employee_id, action_type, action_description, changed_field, old_value, new_value, performed_by, ip_address)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $employeeId,
            $actionType,
            $description,
            $changedField,
            $oldValue,
            $newValue,
            $performedBy,
            $ipAddress
        ]);
    } catch (Exception $e) {
        // Fail silently - don't break the application if logging fails
        error_log('Failed to log employee activity: ' . $e->getMessage());
    }
}

/* ------------------------------------
   Load employee (by id or employee_code)
------------------------------------- */
$emp = null;
$emp = employee_view_load_employee($conn, $employee_id);
if (!$emp) { http_response_code(404); echo "Employee not found."; exit; }

if (!$workerReadOnly) {
    $_SESSION['hr_employee_profile_view_audit'] = $_SESSION['hr_employee_profile_view_audit'] ?? [];
    $auditKey = (string)$emp['id'];
    if (empty($_SESSION['hr_employee_profile_view_audit'][$auditKey])) {
        $empLabel = trim(($emp['full_name'] ?? '') . ' (' . ($emp['employee_code'] ?? ('#' . $emp['id'])) . ')');
        AuditService::logEvent([
            'action' => 'view',
            'module' => 'hr',
            'company_id' => isset($emp['company_id']) ? (int)$emp['company_id'] : null,
            'object_type' => 'employee_profile',
            'object_id' => (string)$emp['id'],
            'object_ref' => $empLabel !== '' ? $empLabel : ('employee_profile #' . $emp['id']),
            'summary' => 'Viewed employee profile with sensitive HR sections — ' . $empLabel,
            'new_data' => [
                'employee_code' => $emp['employee_code'] ?? null,
                'employee_name' => $emp['full_name'] ?? null,
                'company_id' => $emp['company_id'] ?? null,
                'company_name' => $emp['company_name'] ?? null,
            ],
            'source' => 'user',
            'success' => true,
        ]);
        $_SESSION['hr_employee_profile_view_audit'][$auditKey] = true;
    }
}

$employeeAvatarPath = null;
$avatarMsg = '';
$avatarErr = '';
$canManageAvatar = (!$workerReadOnly && array_intersect($roles, ['Owner','Admin']));
// Named apart from the layout's $avatarInitial, which is the signed-in user's
// and is set again when the header is included.
$empInitial = mb_strtoupper(mb_substr(trim($emp['full_name'] ?: $emp['employee_code'] ?: 'U'), 0, 1));
if (!empty($emp['user_id'])) {
    $avatarStmt = $conn->prepare("SELECT avatar_path FROM user WHERE id=?");
    $avatarStmt->execute([(int)$emp['user_id']]);
    $employeeAvatarPath = $avatarStmt->fetchColumn() ?: null;

    if ($canManageAvatar && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (isset($_POST['employee_avatar_upload'])) {
            csrf_verify();
            if (!isset($_FILES['employee_avatar']) || empty($_FILES['employee_avatar']['name'])) {
                $avatarErr = 'Please choose an image to upload.';
            } else {
                require_once __DIR__ . '/../includes/profile_functions.php';
                $result = uploadUserAvatar($conn, (int)$emp['user_id'], $_FILES['employee_avatar']);
                if (!empty($result['success'])) {
                    $avatarMsg = $result['message'] ?? 'Photo updated successfully.';
                    $employeeAvatarPath = $result['path'] ?? $employeeAvatarPath;
                    $empLabel = trim(($emp['full_name'] ?? '') . ' (' . ($emp['employee_code'] ?? '') . ')');
                    audit_bridge_hr_ops(
                        'avatar_uploaded',
                        'employees',
                        (int)$emp['id'],
                        'Uploaded employee photo for ' . $empLabel,
                        isset($emp['company_id']) ? (int)$emp['company_id'] : null,
                        ['employee_id' => (int)$emp['id'], 'user_id' => (int)$emp['user_id']],
                        $empLabel,
                        isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
                    );
                } else {
                    $avatarErr = $result['error'] ?? 'Unable to upload photo.';
                }
            }
        } elseif (isset($_POST['employee_avatar_delete'])) {
            csrf_verify();
            require_once __DIR__ . '/../includes/profile_functions.php';
            $res = deleteUserAvatar($conn, (int)$emp['user_id']);
            if (!empty($res['success'])) {
                $avatarMsg = $res['message'] ?? 'Photo removed.';
                $employeeAvatarPath = null;
                $empLabel = trim(($emp['full_name'] ?? '') . ' (' . ($emp['employee_code'] ?? '') . ')');
                audit_bridge_hr_ops(
                    'avatar_deleted',
                    'employees',
                    (int)$emp['id'],
                    'Deleted employee photo for ' . $empLabel,
                    isset($emp['company_id']) ? (int)$emp['company_id'] : null,
                    ['employee_id' => (int)$emp['id'], 'user_id' => (int)$emp['user_id']],
                    $empLabel,
                    isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
                );
            } else {
                $avatarErr = $res['error'] ?? 'Unable to remove photo.';
            }
        }
    }
}

$employeeOfMonthData = null;
$employeeOfMonthBanner = null;
$employeeOfMonthInitial = '';
$isEmployeeOfMonthSelf = false;
$employeeOfMonthHeadline = 'Employee of the Month';
$employeeOfMonthTargetHoursSetting = (float)app_get_setting($conn, 'employee_of_month_target_hours', '160');
$employeeOfMonthMessageSetting = app_get_setting($conn, 'employee_of_month_message', "🎉 Congratulations {name}! You're our Employee of the Month! 🌟");
$employeeOfMonthMonthSetting = app_get_setting($conn, 'employee_of_month_month', date('Y-m-01'));
$employeeOfMonthMonthDate = date('Y-m-01', strtotime($employeeOfMonthMonthSetting));
$selectedEmployeeOfMonthId = (int)app_get_setting($conn, 'employee_of_month_id', '0');
$currentAwardRecord = null;

try {
    $awardStmt = $conn->prepare("
        SELECT ea.*, e.full_name, e.employee_code, e.position_title, e.user_id,
               u.avatar_path
        FROM employee_awards ea
        JOIN employees e ON e.id = ea.employee_id
        LEFT JOIN `user` u ON u.id = e.user_id
        WHERE ea.award_type = 'employee_of_month'
          AND ea.award_month = ?
        LIMIT 1
    ");
    $awardStmt->execute([$employeeOfMonthMonthDate]);
    $currentAwardRecord = $awardStmt->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (Throwable $e) {
    $currentAwardRecord = null;
}

if ($currentAwardRecord) {
    $employeeOfMonthData = $currentAwardRecord;
    $employeeOfMonthHeadline = $currentAwardRecord['headline'] ?: $employeeOfMonthHeadline;
    $employeeOfMonthMessageSetting = $currentAwardRecord['message'] ?: $employeeOfMonthMessageSetting;
} elseif ($selectedEmployeeOfMonthId > 0) {
    $fallbackStmt = $conn->prepare("
        SELECT e.id, e.full_name, e.employee_code, e.position_title,
               u.avatar_path
        FROM employees e
        LEFT JOIN `user` u ON u.id = e.user_id
        WHERE e.id = ?
        LIMIT 1
    ");
    $fallbackStmt->execute([$selectedEmployeeOfMonthId]);
    $employeeOfMonthData = $fallbackStmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

if ($employeeOfMonthData) {
    $employeeAwardIdValue = isset($employeeOfMonthData['employee_id'])
        ? (int)$employeeOfMonthData['employee_id']
        : (int)($employeeOfMonthData['id'] ?? 0);
    $name = trim($employeeOfMonthData['full_name'] ?? '');
    if ($name === '') {
        $name = 'Employee #' . $employeeAwardIdValue;
    }
    $employeeOfMonthBanner = str_replace(
        ['{name}', '{Name}', '{NAME}'],
        $name,
        $employeeOfMonthMessageSetting
    );
    $employeeOfMonthInitial = strtoupper(substr($name, 0, 1));
    $isEmployeeOfMonthSelf = ($employeeAwardIdValue === (int)$emp['id']);
}

$profileFeatureFlags = [
    'stats'    => (int)app_get_setting($conn, 'emp_profile_show_stats', '1') === 1,
    'kudos'    => (int)app_get_setting($conn, 'emp_profile_show_kudos', '1') === 1,
    'rewards'  => (int)app_get_setting($conn, 'emp_profile_show_rewards', '1') === 1,
    'progress' => (int)app_get_setting($conn, 'emp_profile_show_progress', '1') === 1,
    'history'  => (int)app_get_setting($conn, 'emp_profile_show_history', '1') === 1,
];

$rewardDefaultItemsSetting = app_get_setting($conn, 'emp_profile_reward_defaults', json_encode([
    'Certificate sent',
    'Bonus processed',
    'Celebration announced'
]));
$rewardDefaultItems = json_decode($rewardDefaultItemsSetting, true);
if (!is_array($rewardDefaultItems)) {
    $rewardDefaultItems = ['Certificate sent', 'Bonus processed', 'Celebration announced'];
}

$latestAwardForEmployee = null;
$latestAwardChecklists = [];
try {
    $latestAwardStmt = $conn->prepare("
        SELECT ea.*, e.full_name, e.employee_code, u.avatar_path
        FROM employee_awards ea
        JOIN employees e ON e.id = ea.employee_id
        LEFT JOIN `user` u ON u.id = e.user_id
        WHERE ea.award_type = 'employee_of_month'
          AND ea.employee_id = ?
        ORDER BY ea.award_month DESC
        LIMIT 1
    ");
    $latestAwardStmt->execute([$emp['id']]);
    $latestAwardForEmployee = $latestAwardStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($latestAwardForEmployee) {
        $latestChecklistStmt = $conn->prepare("
            SELECT id, item_label, is_done
            FROM employee_award_checklists
            WHERE award_id = ?
            ORDER BY id
        ");
        $latestChecklistStmt->execute([$latestAwardForEmployee['id']]);
        $latestAwardChecklists = $latestChecklistStmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    $latestAwardForEmployee = null;
    $latestAwardChecklists = [];
}

$awardHistory = [];
if ($profileFeatureFlags['history']) {
    try {
        $histStmt = $conn->query("
            SELECT ea.*, e.full_name, e.employee_code
            FROM employee_awards ea
            JOIN employees e ON e.id = ea.employee_id
            WHERE ea.award_type = 'employee_of_month'
            ORDER BY ea.award_month DESC
            LIMIT 8
        ");
        $awardHistory = $histStmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $awardHistory = [];
    }
}

$kudosFeed = [];
if ($profileFeatureFlags['kudos']) {
    try {
        $kudosQuery = "
            SELECT k.*, au.fullname AS author_name, au.username AS author_username
            FROM employee_kudos k
            LEFT JOIN `user` au ON au.id = k.author_id
            WHERE k.employee_id = ?
        ";
        if ($workerReadOnly) {
            $kudosQuery .= " AND k.visibility = 'public'";
        }
        $kudosQuery .= " ORDER BY k.created_at DESC LIMIT 6";
        $kudosStmt = $conn->prepare($kudosQuery);
        $kudosStmt->execute([$emp['id']]);
        $kudosFeed = $kudosStmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $kudosFeed = [];
    }
}

/* --------------------------
   Helper functions (Leave)
--------------------------- */
function working_days_inclusive($from, $to, ?int $employeeId = null, ?PDO $conn = null): int {
    if ($employeeId && $conn) {
        return hr_schedule_leave_days($conn, $employeeId, $from, $to);
    }
    return hr_schedule_calendar_days($from, $to);
}
function ensure_balance(PDO $conn, int $employee_id, int $type_id, int $year): void {
    $q = $conn->prepare("SELECT id FROM leave_balances WHERE employee_id=? AND leave_type_id=? AND year=?");
    $q->execute([$employee_id,$type_id,$year]);
    if (!$q->fetchColumn()) {
        $quota = $conn->prepare("SELECT annual_quota_days FROM leave_types WHERE id=?");
        $quota->execute([$type_id]);
        $opening = (float)($quota->fetchColumn() ?: 0);
        $ins = $conn->prepare("INSERT INTO leave_balances (employee_id,leave_type_id,year,opening,accrued,taken,carried,closing)
                               VALUES (?,?,?,?,?,?,?,?)");
        $ins->execute([$employee_id,$type_id,$year,$opening,0,0,0,$opening]);
    }
}

/* ------------------------------------
   Handle Document actions (existing)
------------------------------------- */
$errors = [];
$success = null;

// Make sure upload dir exists (documents)
$upload_dir = __DIR__ . '/../uploads/docs';
if (!is_dir($upload_dir)) @mkdir($upload_dir, 0775, true);

// Create/Update document
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['doc_action'])) {
    csrf_verify();
    $doc_action  = $_POST['doc_action'];
    $doc_id      = $_POST['doc_id'] ?? null;
    $doc_type    = trim($_POST['doc_type'] ?? '');
    $doc_number  = trim($_POST['doc_number'] ?? '');
    $issued_at   = trim($_POST['issued_at'] ?? '');
    $expires_at  = trim($_POST['expires_at'] ?? '');
    $notes       = trim($_POST['notes'] ?? '');

    // Passport, Visa, Labor Card, Contract and National ID need a date or N/A ticked.
    $expiryNa    = !empty($_POST['expiry_na']);
    $expiryError = hr_required_docs_expiry_error($doc_type, 0, $expires_at, $expiryNa);
    if ($expiryError !== null) {
        $errors[] = $expiryError;
    }
    if ($expiryNa) {
        $expires_at = '';
    }

    $issued_at   = $issued_at   ? date('Y-m-d', strtotime($issued_at))   : null;
    $expires_at  = $expires_at  ? date('Y-m-d', strtotime($expires_at))  : null;

    $file_name_to_store = null;
    if (!$errors && !empty($_FILES['doc_file']['name'])) {
        $ext  = hr_upload_safe_ext((string)$_FILES['doc_file']['name']);
        if ($ext === null) {
            $errors[] = "File must be a PDF or an image (JPG, PNG, WEBP).";
        } else {
            hr_upload_protect_dir($upload_dir);
            $safe = 'doc_' . $emp['id'] . '_' . time() . '.' . $ext;
            $dest = $upload_dir . '/' . $safe;
            if (!move_uploaded_file($_FILES['doc_file']['tmp_name'], $dest)) {
                $errors[] = "Upload failed: cannot write to folder.";
            } else {
                $file_name_to_store = $safe;
            }
        }
    }

    if (!$errors) {
        if ($doc_action === 'create') {
            $sql = "INSERT INTO employee_documents
                    (employee_id, doc_type, doc_number, issued_at, expires_at, notes, file_path, created_at)
                    VALUES (?,?,?,?,?,?,?,NOW())";
            $stmt = $conn->prepare($sql);
            $stmt->execute([$emp['id'], $doc_type, $doc_number, $issued_at, $expires_at, $notes, $file_name_to_store]);
            $newDocId = (int)$conn->lastInsertId();
            $success = "Document added.";
            
            // Log activity
            logEmployeeActivity($conn, $emp['id'], 'document_added', "Added document: {$doc_type}" . ($doc_number ? " (#{$doc_number})" : ''));
            $empLabel = trim(($emp['full_name'] ?? '') . ' (' . ($emp['employee_code'] ?? '') . ')');
            audit_bridge_hr_ops(
                'document_uploaded',
                'employee_documents',
                $newDocId > 0 ? $newDocId : (int)$emp['id'],
                'Uploaded document ' . $doc_type . ($doc_number ? (' #' . $doc_number) : '') . ' for ' . $empLabel,
                isset($emp['company_id']) ? (int)$emp['company_id'] : null,
                [
                    'employee_id' => (int)$emp['id'],
                    'doc_type' => $doc_type,
                    'doc_number' => $doc_number !== '' ? $doc_number : null,
                    'expires_at' => $expires_at,
                    'has_file' => $file_name_to_store ? true : false,
                ],
                'Doc #' . ($newDocId > 0 ? $newDocId : '?') . ' — ' . $empLabel,
                isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
            );
        } elseif ($doc_action === 'update' && $doc_id) {
            if ($file_name_to_store) {
                $sql = "UPDATE employee_documents
                        SET doc_type=?, doc_number=?, issued_at=?, expires_at=?, notes=?, file_path=?, updated_at=NOW()
                        WHERE id=? AND employee_id=?";
                $params = [$doc_type, $doc_number, $issued_at, $expires_at, $notes, $file_name_to_store, $doc_id, $emp['id']];
            } else {
                $sql = "UPDATE employee_documents
                        SET doc_type=?, doc_number=?, issued_at=?, expires_at=?, notes=?, updated_at=NOW()
                        WHERE id=? AND employee_id=?";
                $params = [$doc_type, $doc_number, $issued_at, $expires_at, $notes, $doc_id, $emp['id']];
            }
            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            $success = "Document updated.";
            
            // Log activity
            logEmployeeActivity($conn, $emp['id'], 'document_updated', "Updated document: {$doc_type}" . ($doc_number ? " (#{$doc_number})" : ''));
            $empLabel = trim(($emp['full_name'] ?? '') . ' (' . ($emp['employee_code'] ?? '') . ')');
            audit_bridge_hr_ops(
                'document_updated',
                'employee_documents',
                (int)$doc_id,
                'Updated document ' . $doc_type . ($doc_number ? (' #' . $doc_number) : '') . ' for ' . $empLabel,
                isset($emp['company_id']) ? (int)$emp['company_id'] : null,
                [
                    'employee_id' => (int)$emp['id'],
                    'doc_type' => $doc_type,
                    'doc_number' => $doc_number !== '' ? $doc_number : null,
                    'expires_at' => $expires_at,
                    'file_replaced' => $file_name_to_store ? true : false,
                ],
                'Doc #' . (int)$doc_id . ' — ' . $empLabel,
                isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
            );
        }
    }
}

// Delete document
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_doc_id'])) {
    csrf_verify();
    $del_id = (int)$_POST['delete_doc_id'];
    $q = $conn->prepare("SELECT file_path, doc_type, doc_number FROM employee_documents WHERE id=? AND employee_id=?");
    $q->execute([$del_id, $emp['id']]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        if (!empty($row['file_path'])) {
            $p = hr_document_file_absolute_path($row['file_path']);
            if (is_file($p)) @unlink($p);
        }
    }
    $conn->prepare("DELETE FROM employee_documents WHERE id=? AND employee_id=?")->execute([$del_id, $emp['id']]);
    $success = "Document deleted.";
    
    // Log activity
    logEmployeeActivity($conn, $emp['id'], 'document_deleted', "Deleted document #{$del_id}");
    $empLabel = trim(($emp['full_name'] ?? '') . ' (' . ($emp['employee_code'] ?? '') . ')');
    audit_bridge_hr_ops(
        'document_deleted',
        'employee_documents',
        $del_id,
        'Deleted document'
            . (!empty($row['doc_type']) ? (' ' . $row['doc_type']) : '')
            . (!empty($row['doc_number']) ? (' #' . $row['doc_number']) : '')
            . ' for ' . $empLabel,
        isset($emp['company_id']) ? (int)$emp['company_id'] : null,
        [
            'employee_id' => (int)$emp['id'],
            'doc_type' => $row['doc_type'] ?? null,
            'doc_number' => $row['doc_number'] ?? null,
        ],
        'Doc #' . $del_id . ' — ' . $empLabel,
        isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
    );
}

/* ------------------------------------
   Leave tab actions (new)
------------------------------------- */

// Initialize messages from session (for PRG pattern)
$leave_msg = $_SESSION['leave_msg'] ?? '';
$leave_err = $_SESSION['leave_err'] ?? '';
unset($_SESSION['leave_msg'], $_SESSION['leave_err']);

$year = (int)($_GET['year'] ?? date('Y'));

// New leave request (by HR/Admin/Owner from profile)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['leave_create'])) {
    csrf_verify();
    $leave_type_id = (int)($_POST['leave_type_id'] ?? 0);
    $date_from     = $_POST['date_from'] ?? '';
    $date_to       = $_POST['date_to'] ?? '';
    $reason        = trim($_POST['reason'] ?? '');
    $days          = ($date_from && $date_to) ? working_days_inclusive($date_from, $date_to, (int)$emp['id'], $conn) : 0;

    if (!$leave_type_id || !$date_from || !$date_to) {
        $_SESSION['leave_err'] = 'Please fill all required fields for the leave request.';
    } elseif (($dateErr = hr_leave_dates_error($date_from, $date_to)) !== null) {
        $_SESSION['leave_err'] = $dateErr;
    } elseif ($days <= 0) {
        $_SESSION['leave_err'] = 'The leave must be at least one day.';
    } elseif (($coErr = hr_comp_off_leave_error($conn, (int)$emp['id'], $leave_type_id, $date_from, (float)$days)) !== null) {
        $_SESSION['leave_err'] = $coErr;
    } else {
        // attachment (optional)
        $attach_path = null;
        if (!empty($_FILES['leave_attachment']['name'])) {
            $dir = __DIR__.'/../uploads/leave_attachments';
            if (!is_dir($dir)) @mkdir($dir,0775,true);
            $ext = hr_upload_safe_ext((string)$_FILES['leave_attachment']['name']);
            if (!is_writable($dir)) {
                $_SESSION['leave_err'] = 'Upload folder not writable.';
            } elseif ($ext === null) {
                $_SESSION['leave_err'] = 'Attachment must be a PDF or an image (JPG, PNG, WEBP).';
            } else {
                hr_upload_protect_dir($dir);
                $fname = 'att_'.time().'_'.mt_rand(1000,9999).'.'.$ext;
                if (move_uploaded_file($_FILES['leave_attachment']['tmp_name'], $dir.'/'.$fname)) {
                    $attach_path = 'uploads/leave_attachments/'.$fname;
                }
            }
        }

        if (empty($_SESSION['leave_err'])) {
            $uid = $_SESSION['user']['id'] ?? null;
            $ins = $conn->prepare("INSERT INTO leave_requests
                (employee_id, leave_type_id, date_from, date_to, days, reason, requester_id, attachment_path)
                VALUES (?,?,?,?,?,?,?,?)");
            $ins->execute([$emp['id'],$leave_type_id,$date_from,$date_to,$days,$reason,$uid,$attach_path]);
            $leaveRequestId = (int)$conn->lastInsertId();
            $_SESSION['leave_msg'] = 'Leave request submitted.';
            
            // Log activity
            $leaveTypeName = $conn->query("SELECT name FROM leave_types WHERE id = " . (int)$leave_type_id)->fetchColumn() ?: 'Unknown';
            logEmployeeActivity($conn, $emp['id'], 'leave_request', "Submitted leave request: {$leaveTypeName} from {$date_from} to {$date_to} ({$days} days)", null, null, null, $uid);
            audit_bridge_hr_ops(
                'leave_requested',
                'leave_requests',
                $leaveRequestId > 0 ? $leaveRequestId : (int)$emp['id'],
                'Submitted leave request for ' . ($emp['full_name'] ?: $emp['employee_code'])
                    . ' — ' . $leaveTypeName . ' (' . $date_from . ' → ' . $date_to . ', ' . $days . ' day(s))',
                isset($emp['company_id']) ? (int)$emp['company_id'] : null,
                [
                    'employee_id' => (int)$emp['id'],
                    'leave_type_id' => $leave_type_id,
                    'leave_type' => $leaveTypeName,
                    'date_from' => $date_from,
                    'date_to' => $date_to,
                    'days' => $days,
                    'reason' => $reason !== '' ? $reason : null,
                ],
                'Leave #' . ($leaveRequestId > 0 ? $leaveRequestId : '?'),
                $uid ? (int)$uid : null
            );
            
            // Send email notification to owners (non-blocking)
            require_once __DIR__ . '/../includes/mailer.php';
            $employeeName = htmlspecialchars($emp['full_name'] ?: $emp['employee_code']);
            $employeeCode = htmlspecialchars($emp['employee_code']);
            $subject = "New Leave Request - {$employeeName} ({$employeeCode})";
            $html = "
                <html>
                <body style='font-family: Arial, sans-serif; line-height: 1.6; color: #333;'>
                    <div style='max-width: 600px; margin: 0 auto; padding: 20px;'>
                        <h2 style='color: #2c3e50; border-bottom: 2px solid #3498db; padding-bottom: 10px;'>New Leave Request</h2>
                        <p>A new leave request has been submitted and requires your approval.</p>
                        <div style='background: #f8f9fa; padding: 15px; border-radius: 5px; margin: 20px 0;'>
                            <p><strong>Employee:</strong> {$employeeName} ({$employeeCode})</p>
                            <p><strong>Leave Type:</strong> {$leaveTypeName}</p>
                            <p><strong>Date From:</strong> " . date('M d, Y', strtotime($date_from)) . "</p>
                            <p><strong>Date To:</strong> " . date('M d, Y', strtotime($date_to)) . "</p>
                            <p><strong>Days:</strong> {$days}</p>
                            " . (!empty($reason) ? "<p><strong>Reason:</strong> " . htmlspecialchars($reason) . "</p>" : "") . "
                        </div>
                        <p style='margin-top: 20px;'>
                            <a href='" . (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') . "://{$_SERVER['HTTP_HOST']}" . (get_base_path() ? get_base_path() : '') . "/hr/leave_requests.php?status=pending' style='background: #3498db; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;'>
                                Review Request
                            </a>
                        </p>
                        <p style='color: #7f8c8d; font-size: 12px; margin-top: 30px;'>
                            This is an automated notification from the HR Management System.
                        </p>
                    </div>
                </body>
                </html>
            ";
            // Send email in background (non-blocking)
            send_notification_to_owners_async($conn, $subject, $html);
        }
    }
    // Redirect to prevent resubmission and preserve tab (PRG pattern)
    $redirectUrl = ($isWorkerSelfService ? 'employee_view.php' : 'employee_view.php?id=' . urlencode($emp['id'])) . '#tab-leave';
    header('Location: ' . $redirectUrl);
    exit;
}

// --- Overtime (read-only) ---
$otStmt = $conn->prepare("
  SELECT ot.*, r.name AS rule_name
  FROM overtime_entries ot
  LEFT JOIN overtime_rules r ON r.id = ot.rule_id
  WHERE ot.employee_id = ?
  ORDER BY ot.ot_date DESC, ot.id DESC
");
$otStmt->execute([$emp['id']]);
$otRows = $otStmt->fetchAll(PDO::FETCH_ASSOC);

// Small helper for a status badge
function ot_status_badge(string $st): string {
    $st = strtolower($st);
    $map = ['pending'=>'warning','approved'=>'success','rejected'=>'danger'];
    $cls = $map[$st] ?? 'secondary';
    return '<span class="badge text-bg-'.$cls.'">'.htmlspecialchars($st).'</span>';
}


// "Leave not taken" from profile: an approved leave that was not taken is cancelled and its days go back to the balance.
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['leave_not_taken']) && !$workerReadOnly) {
    csrf_verify();
    $id = (int)$_POST['id'];
    $conn->beginTransaction();
    try {
        $req = hr_leave_withdraw($conn, $id, (int)$emp['id'], isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null);
        $conn->commit();
        $_SESSION['leave_msg'] = "Request #{$id} marked as not taken. " . rtrim(rtrim(number_format((float)$req['days'], 2, '.', ''), '0'), '.') . ' day(s) put back on the balance.';
        audit_bridge_hr_ops(
            'leave_cancelled',
            'leave_requests',
            $id,
            'Leave not taken: cancelled leave request #' . $id . ' for ' . ($req['full_name'] ?? $req['employee_code'])
                . ' — ' . ($req['type_name'] ?? 'Leave') . ' (' . $req['date_from'] . ' → ' . $req['date_to'] . ')',
            isset($emp['company_id']) ? (int)$emp['company_id'] : null,
            [
                'status' => 'cancelled',
                'reason' => 'not_taken',
                'employee_id' => (int)$emp['id'],
                'leave_type' => $req['type_name'] ?? null,
                'date_from' => $req['date_from'] ?? null,
                'date_to' => $req['date_to'] ?? null,
                'days' => $req['days'] ?? null,
            ],
            'Leave #' . $id,
            isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
        );
    } catch (Throwable $ex) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        $_SESSION['leave_err'] = $ex->getMessage();
    }
    header('Location: ' . ($isWorkerSelfService ? 'employee_view.php' : 'employee_view.php?id=' . urlencode($emp['id'])) . '#tab-leave');
    exit;
}

// Approve/Reject from profile
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['leave_change_status'])) {
    csrf_verify();
    $id  = (int)$_POST['id'];
    $new = $_POST['new_status'];
    if (in_array($new,['approved','rejected','cancelled'],true)) {
        $conn->beginTransaction();
        try {
            // Get leave request with employee and leave type info for email
            $q = $conn->prepare("
                SELECT lr.*, e.email, e.full_name, e.employee_code, lt.name AS type_name
                FROM leave_requests lr
                JOIN employees e ON e.id = lr.employee_id
                JOIN leave_types lt ON lt.id = lr.leave_type_id
                WHERE lr.id=? AND lr.employee_id=? FOR UPDATE
            ");
            $q->execute([$id,$emp['id']]);
            $req = $q->fetch(PDO::FETCH_ASSOC);
            if (!$req) throw new Exception('Request not found');
            if ($new === 'approved' && (hr_leave_dates_error((string)$req['date_from'], (string)$req['date_to']) !== null || (float)$req['days'] <= 0)) {
                throw new Exception('Request #' . $id . ' has wrong dates (' . $req['date_from'] . ' → ' . $req['date_to'] . ', ' . (float)$req['days'] . ' days). Reject it and request again.');
            }
            if ($new === 'approved'
                && ($coErr = hr_comp_off_leave_error($conn, (int)$emp['id'], (int)$req['leave_type_id'], (string)$req['date_from'], (float)$req['days'], $id)) !== null) {
                throw new Exception($coErr);
            }
            $u = $conn->prepare("UPDATE leave_requests SET status=?, approver_id=?, decided_at=NOW() WHERE id=?");
            $u->execute([$new, ($_SESSION['user']['id'] ?? null), $id]);

            if ($new === 'approved' && (int)$req['leave_type_id'] === hr_comp_off_type_id($conn)) {
                // Comp off does not lapse: use the oldest days first.
                hr_comp_off_take($conn, (int)$emp['id'], (float)$req['days'], (int)date('Y', strtotime($req['date_from'])));
            } elseif ($new==='approved') {
                $yr = (int)date('Y', strtotime($req['date_from']));
                ensure_balance($conn, $emp['id'], (int)$req['leave_type_id'], $yr);
                $b = $conn->prepare("UPDATE leave_balances
                                     SET taken=taken+?, closing=(opening+accrued+carried)-(taken+0)
                                     WHERE employee_id=? AND leave_type_id=? AND year=?");
                $b->execute([$req['days'], $emp['id'], (int)$req['leave_type_id'], $yr]);
            }
            $conn->commit();
            $_SESSION['leave_msg'] = "Request #{$id} {$new}.";

            $leaveAction = $new === 'approved'
                ? 'leave_approved'
                : ($new === 'rejected' ? 'leave_rejected' : 'leave_cancelled');
            audit_bridge_hr_ops(
                $leaveAction,
                'leave_requests',
                $id,
                ucfirst($new) . ' leave request #' . $id . ' for '
                    . ($req['full_name'] ?? $req['employee_code'])
                    . ' — ' . ($req['type_name'] ?? 'Leave')
                    . ' (' . ($req['date_from'] ?? '') . ' → ' . ($req['date_to'] ?? '') . ')',
                isset($emp['company_id']) ? (int)$emp['company_id'] : null,
                [
                    'status' => $new,
                    'employee_id' => (int)$emp['id'],
                    'leave_type' => $req['type_name'] ?? null,
                    'date_from' => $req['date_from'] ?? null,
                    'date_to' => $req['date_to'] ?? null,
                    'days' => $req['days'] ?? null,
                ],
                'Leave #' . $id,
                isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
            );
            
            // Send email notification to employee (only for approved/rejected, not cancelled)
            if (in_array($new, ['approved', 'rejected']) && !empty($req['email'])) {
                require_once __DIR__ . '/../includes/mailer.php';
                $employeeName = htmlspecialchars($req['full_name'] ?: $req['employee_code']);
                $employeeCode = htmlspecialchars($req['employee_code']);
                $leaveTypeName = htmlspecialchars($req['type_name']);
                $statusText = ucfirst($new);
                $statusColor = $new === 'approved' ? '#27ae60' : '#e74c3c';
                
                $subject = "Leave Request {$statusText} - {$employeeName} ({$employeeCode})";
                $html = "
                    <html>
                    <body style='font-family: Arial, sans-serif; line-height: 1.6; color: #333;'>
                        <div style='max-width: 600px; margin: 0 auto; padding: 20px;'>
                            <h2 style='color: #2c3e50; border-bottom: 2px solid {$statusColor}; padding-bottom: 10px;'>
                                Leave Request {$statusText}
                            </h2>
                            <p>Dear {$employeeName},</p>
                            <p>Your leave request has been <strong style='color: {$statusColor};'>{$statusText}</strong>.</p>
                            <div style='background: #f8f9fa; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid {$statusColor};'>
                                <p><strong>Employee:</strong> {$employeeName} ({$employeeCode})</p>
                                <p><strong>Leave Type:</strong> {$leaveTypeName}</p>
                                <p><strong>Date From:</strong> " . date('M d, Y', strtotime($req['date_from'])) . "</p>
                                <p><strong>Date To:</strong> " . date('M d, Y', strtotime($req['date_to'])) . "</p>
                                <p><strong>Days:</strong> {$req['days']}</p>
                                " . (!empty($req['reason']) ? "<p><strong>Reason:</strong> " . htmlspecialchars($req['reason']) . "</p>" : "") . "
                            </div>
                            <p style='margin-top: 20px;'>
                                <a href='" . (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') . "://{$_SERVER['HTTP_HOST']}" . (get_base_path() ? get_base_path() : '') . "/hr/employee_view.php" . ($isWorkerSelfService ? '' : '?id=' . urlencode($emp['id'])) . "#tab-leave' style='background: {$statusColor}; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;'>
                                    View Request
                                </a>
                            </p>
                            <p style='color: #7f8c8d; font-size: 12px; margin-top: 30px;'>
                                This is an automated notification from the HR Management System.
                            </p>
                        </div>
                    </body>
                    </html>
                ";
                send_notification_to_employee_async($conn, $req['email'], $subject, $html);
            }
        } catch(Exception $ex) {
            $conn->rollBack();
            $_SESSION['leave_err'] = $ex->getMessage();
        }
    }
    // Redirect to prevent resubmission and preserve tab (PRG pattern)
    $redirectUrl = ($isWorkerSelfService ? 'employee_view.php' : 'employee_view.php?id=' . urlencode($emp['id'])) . '#tab-leave';
    header('Location: ' . $redirectUrl);
    exit;
}

/* ------------------------------------
   Fetch data for tabs
------------------------------------- */
// Documents
$docs = $conn->prepare("SELECT * FROM employee_documents WHERE employee_id=? ORDER BY
                        CASE doc_type WHEN 'Passport' THEN 1 WHEN 'Visa' THEN 2 WHEN 'LaborCard' THEN 3 ELSE 9 END,
                        expires_at ASC, id DESC");
$docs->execute([$emp['id']]);
$docs = $docs->fetchAll(PDO::FETCH_ASSOC);

// Next document expiry (for overview)
$nx = $conn->prepare("SELECT MIN(expires_at) AS next_exp
                      FROM employee_documents
                      WHERE employee_id=? AND expires_at IS NOT NULL AND expires_at!='0000-00-00'");
$nx->execute([$emp['id']]);
$next_expiry = $nx->fetchColumn();

// Leave tab data
$leave_types = $conn->query("SELECT id,name FROM leave_types ORDER BY name")
                    ->fetchAll(PDO::FETCH_KEY_PAIR);

if ($leave_types) {
    foreach (array_keys($leave_types) as $typeId) {
        ensure_balance($conn, (int)$emp['id'], (int)$typeId, (int)$year);
    }
}

$balStmt = $conn->prepare("
  SELECT lb.*, lt.name AS type_name
  FROM leave_balances lb
  JOIN leave_types lt ON lt.id=lb.leave_type_id
  WHERE lb.employee_id=? AND lb.year=?
  ORDER BY lt.name
");
$balStmt->execute([$emp['id'], $year]);
$balances = $balStmt->fetchAll(PDO::FETCH_ASSOC);
$totalLeaveBalance = 0.0;
foreach ($balances as $balanceRow) {
    $totalLeaveBalance += (float)($balanceRow['closing'] ?? 0);
}

$reqStmt = $conn->prepare("
  SELECT lr.*, lt.name AS type_name
  FROM leave_requests lr
  JOIN leave_types lt ON lt.id=lr.leave_type_id
  WHERE lr.employee_id=?
  ORDER BY lr.created_at DESC
  LIMIT 20
");
$reqStmt->execute([$emp['id']]);
$leave_rows = $reqStmt->fetchAll(PDO::FETCH_ASSOC);

/* ------------------------------------
   Helpers for UI
------------------------------------- */
function badge_status($expires_at) {
    if (!$expires_at || $expires_at === '0000-00-00') return '<span class="badge bg-secondary">—</span>';
    $d = new DateTime($expires_at);
    $today = new DateTime('today');
    $diff = (int)$today->diff($d)->format('%r%a');
    if ($diff < 0) return '<span class="badge bg-danger">Expired '.abs($diff).'d</span>';
    if ($diff <= 30) return '<span class="badge bg-warning text-dark">In '.$diff.'d</span>';
    return '<span class="badge bg-success">Valid</span>';
}

/* ---------------- Update Contact Info (Email & Phone) ---------------- */

// Initialize messages from session (for PRG pattern)
$contact_msg = $_SESSION['contact_info_msg'] ?? '';
$contact_err = $_SESSION['contact_info_err'] ?? '';
unset($_SESSION['contact_info_msg'], $_SESSION['contact_info_err']);

// Update email and phone (self-service only - employees can only update their own)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_contact_info'])) {
    csrf_verify();
    
    // Only allow employees to update their own contact info
    if ($isWorkerSelfService) {
        $newEmail = trim($_POST['email'] ?? '');
        $newPhone = trim($_POST['phone'] ?? '');
        
        // Basic validation
        if (!empty($newEmail) && !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['contact_info_err'] = 'Invalid email address format.';
        } else {
            try {
                $conn->beginTransaction();
                $updateStmt = $conn->prepare("UPDATE employees SET email = ?, phone = ? WHERE id = ?");
                $updateStmt->execute([$newEmail ?: null, $newPhone ?: null, $emp['id']]);
                
                // Also update workers table if exists
                if (!empty($emp['employee_code'])) {
                    $workerUpdateStmt = $conn->prepare("UPDATE workers SET email = ?, mobile_num = ? WHERE emp_num = ?");
                    $workerUpdateStmt->execute([$newEmail ?: null, $newPhone ?: null, $emp['employee_code']]);
                }
                
                $conn->commit();
                $_SESSION['contact_info_msg'] = 'Contact information updated successfully.';
                
                // Log activity
                logEmployeeActivity($conn, $emp['id'], 'contact_info_updated', "Updated email and phone number");
                $empLabel = trim(($emp['full_name'] ?? '') . ' (' . ($emp['employee_code'] ?? '') . ')');
                audit_bridge_hr_ops(
                    'contact_updated',
                    'employees',
                    (int)$emp['id'],
                    'Updated contact info for ' . $empLabel,
                    isset($emp['company_id']) ? (int)$emp['company_id'] : null,
                    [
                        'email' => $newEmail !== '' ? $newEmail : null,
                        'phone' => $newPhone !== '' ? $newPhone : null,
                    ],
                    $empLabel,
                    isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
                );
                
                // Refresh employee data
                $stmt = $conn->prepare("SELECT e.*, d.name AS dept_name, l.name AS loc_name
                                        FROM employees e
                                        LEFT JOIN departments d ON d.id=e.department_id
                                        LEFT JOIN locations   l ON l.id=e.location_id
                                        WHERE e.id=?");
                $stmt->execute([$emp['id']]);
                $emp = $stmt->fetch(PDO::FETCH_ASSOC);
            } catch (Exception $e) {
                $conn->rollBack();
                $_SESSION['contact_info_err'] = 'Failed to update contact information: ' . $e->getMessage();
            }
        }
    } else {
        $_SESSION['contact_info_err'] = 'Access denied.';
    }
    
    // Redirect to prevent resubmission (PRG pattern)
    $redirectUrl = ($isWorkerSelfService ? 'employee_view.php' : 'employee_view.php?id=' . urlencode($emp['id'])) . '#tab-overview';
    header('Location: ' . $redirectUrl);
    exit;
}

/* ---------------- Cash Advance + Deductions (actions + data) ---------------- */

// Initialize messages from session (for PRG pattern)
$cash_msg = $_SESSION['cash_advance_msg'] ?? '';
$cash_err = $_SESSION['cash_advance_err'] ?? '';
$ded_msg = $_SESSION['deduction_msg'] ?? '';
$bonus_msg = $_SESSION['bonus_msg'] ?? '';
$bonus_err = $_SESSION['bonus_err'] ?? '';
unset($_SESSION['bonus_msg'], $_SESSION['bonus_err']);
$cashReceiptId = (int)($_SESSION['loan_cash_receipt_id'] ?? 0);
unset($_SESSION['cash_advance_msg'], $_SESSION['cash_advance_err'], $_SESSION['deduction_msg'], $_SESSION['loan_cash_receipt_id']);

// Fetch cash advance policy
$cashAdvancePolicy = null;
try {
    $policyStmt = $conn->prepare("SELECT * FROM cash_advance_policy WHERE id = 1 AND is_active = 1");
    $policyStmt->execute();
    $cashAdvancePolicy = $policyStmt->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (Exception $e) {
    $cashAdvancePolicy = null;
}

// Fetch employee-specific limit if exists
$employeeMaxLimit = null;
if ($cashAdvancePolicy) {
    try {
        $limitStmt = $conn->prepare("SELECT max_advance_amount FROM cash_advance_employee_limits WHERE employee_id = ?");
        $limitStmt->execute([$emp['id']]);
        $employeeLimit = $limitStmt->fetch(PDO::FETCH_ASSOC);
        if ($employeeLimit) {
            $employeeMaxLimit = (float)$employeeLimit['max_advance_amount'];
        }
    } catch (Exception $e) {
        // Ignore
    }
}

// Helper function to get current outstanding balance (issued - applied)
function getCurrentOutstandingBalance(PDO $conn, int $employeeId): float {
    if (function_exists('hr_loans_schema_ready') && hr_loans_schema_ready($conn)) {
        return hr_loan_employee_outstanding($conn, $employeeId);
    }
    // Get total issued (approved/open advances, excluding void)
    $issuedStmt = $conn->prepare("
        SELECT COALESCE(SUM(amount), 0) 
        FROM cash_advances 
        WHERE employee_id = ? AND status <> 'void' 
        AND (request_status IS NULL OR request_status = 'approved')
    ");
    $issuedStmt->execute([$employeeId]);
    $issued = (float)$issuedStmt->fetchColumn();
    
    // Get total applied (from payroll)
    $appliedStmt = $conn->prepare("
        SELECT COALESCE(SUM(pi.adv_applied), 0)
        FROM payroll_items pi 
        JOIN payroll_runs pr ON pr.id = pi.payroll_run_id
        WHERE pi.employee_id = ? AND pr.status IN ('open', 'posted', 'finalized', 'paid')
    ");
    $appliedStmt->execute([$employeeId]);
    $applied = (float)$appliedStmt->fetchColumn();
    
    return max(0, $issued - $applied);
}

// Helper function to check cash advance eligibility
function checkCashAdvanceEligibility(PDO $conn, array $emp, $cashAdvancePolicy, $employeeMaxLimit, float $requestedAmount = 0): array {
    $result = ['eligible' => true, 'reasons' => [], 'remaining_limit' => null];
    
    if (!$cashAdvancePolicy) {
        return $result; // No policy = eligible
    }
    
    // Check minimum service months
    if (!empty($emp['date_joined'])) {
        $joinDate = new DateTime($emp['date_joined']);
        $now = new DateTime();
        $monthsOfService = $joinDate->diff($now)->m + ($joinDate->diff($now)->y * 12);
        
        if ($monthsOfService < (int)$cashAdvancePolicy['min_service_months']) {
            $result['eligible'] = false;
            $result['reasons'][] = "Minimum service period of {$cashAdvancePolicy['min_service_months']} months required. You have {$monthsOfService} months.";
        }
    }
    
    // Check pending advances count
    $pendingCountStmt = $conn->prepare("SELECT COUNT(*) FROM cash_advances WHERE employee_id = ? AND request_status = 'pending'");
    $pendingCountStmt->execute([$emp['id']]);
    $pendingCount = (int)$pendingCountStmt->fetchColumn();
    
    if ($pendingCount >= (int)$cashAdvancePolicy['max_pending_advances']) {
        $result['eligible'] = false;
        $result['reasons'][] = "Maximum of {$cashAdvancePolicy['max_pending_advances']} pending advance(s) allowed. You have {$pendingCount} pending.";
    }
    
    // Check maximum total advance amount limit
    if (!empty($cashAdvancePolicy['max_total_advance_amount'])) {
        $maxTotal = (float)$cashAdvancePolicy['max_total_advance_amount'];
        $currentOutstanding = getCurrentOutstandingBalance($conn, (int)$emp['id']);
        $remainingLimit = max(0, $maxTotal - $currentOutstanding);
        $result['remaining_limit'] = $remainingLimit;
        
        if ($currentOutstanding >= $maxTotal) {
            $result['eligible'] = false;
            $result['reasons'][] = "You have reached the maximum total advance limit of " . number_format($maxTotal, 2) . " AED. Current outstanding: " . number_format($currentOutstanding, 2) . " AED.";
        } elseif ($requestedAmount > 0 && ($currentOutstanding + $requestedAmount) > $maxTotal) {
            $result['eligible'] = false;
            $result['reasons'][] = "This request would exceed the maximum total advance limit. Maximum allowed: " . number_format($maxTotal, 2) . " AED. Current outstanding: " . number_format($currentOutstanding, 2) . " AED. Remaining limit: " . number_format($remainingLimit, 2) . " AED.";
        }
    }
    
    return $result;
}

// Helper function to get maximum allowed advance amount
function getMaxAdvanceAmount(PDO $conn, array $emp, $cashAdvancePolicy, $employeeMaxLimit): ?float {
    if (!$cashAdvancePolicy) {
        return null; // No limit
    }
    
    // Employee-specific limit takes precedence
    if ($employeeMaxLimit !== null) {
        return $employeeMaxLimit;
    }
    
    // Global amount limit
    if (!empty($cashAdvancePolicy['max_advance_amount_global'])) {
        return (float)$cashAdvancePolicy['max_advance_amount_global'];
    }
    
    // Percentage of salary (use allowance as monthly salary)
    if (!empty($cashAdvancePolicy['max_advance_percentage_salary']) && !empty($emp['allowance'])) {
        $percentage = (float)$cashAdvancePolicy['max_advance_percentage_salary'];
        $allowance = (float)$emp['allowance'];
        return ($allowance * $percentage) / 100;
    }
    
    return null; // No limit
}

// ADD cash advance / issue loan (Owner, Admin, HR — matches cash_advances.php)
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['add_cash_adv'])) {
    csrf_verify();
    if (!$canManageLoans) {
        http_response_code(403);
        die('Access denied. Only Owner, Admin, or HR can issue loans / advances.');
    }
  $tx_date = $_POST['tx_date'] ?? date('Y-m-d');
  $amount  = (float)($_POST['amount'] ?? 0);
  $desc    = trim($_POST['description'] ?? '');
  $status  = $_POST['status'] ?? 'open'; // enum: open, settled, void
    
    // Policy max: Owner may override; Admin/HR are blocked above the limit when a policy max exists.
    if ($cashAdvancePolicy && $amount > 0) {
        $maxAmount = getMaxAdvanceAmount($conn, $emp, $cashAdvancePolicy, $employeeMaxLimit);
        if ($maxAmount !== null && $amount > $maxAmount && !$isOwner) {
            $cash_err = 'Amount exceeds the policy maximum of ' . number_format($maxAmount, 2) . ' AED.';
            $amount = 0;
        }
    }
    
  // Optional attachments: checked first, so a refused file adds no loan.
  $loanFiles = []; // stored on disk but not yet saved on a row
  if ($amount > 0 && hr_adj_ready($conn, 'loan')) {
    try {
      $loanFiles = hr_adj_save_files('loan_files', 'loan', (int)$emp['id'], HR_ADJ_MAX_FILES);
    } catch (RuntimeException $e) {
      $cash_err = 'Loan not added. ' . $e->getMessage();
      $amount = 0;
    }
  }

  if ($amount > 0) {
    $stmt = $conn->prepare("
      INSERT INTO cash_advances (employee_id, tx_date, amount, description, status, created_by)
      VALUES (?,?,?,?,?,?)
    ");
    $stmt->execute([$emp['id'], $tx_date, $amount, $desc ?: null, $status, (int)($_SESSION['user']['id'] ?? 0)]);
    $newLoanId = (int)$conn->lastInsertId();
    if ($loanFiles) {
      try {
        $conn->prepare("UPDATE cash_advances SET attachments_json = ? WHERE id = ?")->execute([json_encode($loanFiles), $newLoanId]);
      } catch (Throwable $e) {
        // The loan itself is saved; only its files were not, so they go and HR is told.
        hr_adj_delete_files($loanFiles);
        error_log('loan attachments not saved: ' . $e->getMessage());
        $cash_err = 'The loan was added, but its attachments could not be saved. Attach them again from the loan register.';
      }
    }
    if ($status === 'open') {
      hr_loan_initialize_schedule($conn, $newLoanId, $amount, max(1, (int)($_POST['installment_count'] ?? 1)), $tx_date);
    }
    $cash_msg = 'Loan / salary advance added.';
    audit_bridge_hr_ops(
      'loan_issued',
      'cash_advances',
      $newLoanId > 0 ? $newLoanId : (int)$emp['id'],
      'Issued loan / advance #' . ($newLoanId > 0 ? $newLoanId : '?')
        . ' for ' . ($emp['full_name'] ?? $emp['employee_code'])
        . ' — AED ' . number_format($amount, 2),
      isset($emp['company_id']) ? (int)$emp['company_id'] : null,
      [
        'employee_id' => (int)$emp['id'],
        'amount' => $amount,
        'tx_date' => $tx_date,
        'status' => $status,
        'description' => $desc !== '' ? $desc : null,
      ],
      'Loan #' . ($newLoanId > 0 ? $newLoanId : '?'),
      isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
    );
  }
}

// DEL cash advance (Owner only)
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['del_cash_adv'])) {
    csrf_verify();
    if (!$isOwner) {
        http_response_code(403);
        die('Access denied. Only Owner can delete cash advances.');
    }
  $delLoanId = (int)$_POST['del_cash_adv'];
  $prevLoan = $conn->prepare("SELECT * FROM cash_advances WHERE id=? AND employee_id=? LIMIT 1");
  $prevLoan->execute([$delLoanId, $emp['id']]);
  $prevLoanRow = $prevLoan->fetch(PDO::FETCH_ASSOC);
  $stmt = $conn->prepare("DELETE FROM cash_advances WHERE id=? AND employee_id=?");
  $stmt->execute([$delLoanId, $emp['id']]);
  hr_adj_delete_files($prevLoanRow['attachments_json'] ?? null);
  $cash_msg = 'Cash advance removed.';
  if ($prevLoanRow) {
    audit_bridge_hr_ops(
      'loan_deleted',
      'cash_advances',
      $delLoanId,
      'Deleted loan / advance #' . $delLoanId
        . ' for ' . ($emp['full_name'] ?? $emp['employee_code'])
        . ' — AED ' . number_format((float)($prevLoanRow['amount'] ?? 0), 2),
      isset($emp['company_id']) ? (int)$emp['company_id'] : null,
      [
        'employee_id' => (int)$emp['id'],
        'amount' => $prevLoanRow['amount'] ?? null,
        'status' => $prevLoanRow['status'] ?? null,
        'tx_date' => $prevLoanRow['tx_date'] ?? null,
      ],
      'Loan #' . $delLoanId,
      isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
    );
  }
}

// Employee request for cash advance
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['cash_advance_request'])) {
    csrf_verify();
    $requested_amount = (float)($_POST['requested_amount'] ?? 0);
    $reason = trim($_POST['reason'] ?? '');
    $tx_date = $_POST['tx_date'] ?? date('Y-m-d');
    
    // Validate eligibility and limits
    if ($cashAdvancePolicy) {
        $eligibility = checkCashAdvanceEligibility($conn, $emp, $cashAdvancePolicy, $employeeMaxLimit, $requested_amount);
        if (!$eligibility['eligible']) {
            $_SESSION['cash_advance_err'] = 'You are not eligible for a cash advance: ' . implode(' ', $eligibility['reasons']);
            $redirectUrl = ($isWorkerSelfService ? 'employee_view.php' : 'employee_view.php?id=' . urlencode($emp['id'])) . '#tab-cashadv';
            header('Location: ' . $redirectUrl);
            exit;
        }
        
        // Check per-request limit
        $maxAmount = getMaxAdvanceAmount($conn, $emp, $cashAdvancePolicy, $employeeMaxLimit);
        if ($maxAmount !== null && $requested_amount > $maxAmount) {
            $allowanceInfo = !empty($emp['allowance']) ? " (" . number_format((float)$cashAdvancePolicy['max_advance_percentage_salary'], 2) . "% of " . number_format((float)$emp['allowance'], 2) . " AED monthly allowance)" : "";
            $_SESSION['cash_advance_err'] = "Maximum advance amount allowed per request is " . number_format($maxAmount, 2) . " AED{$allowanceInfo}. You requested " . number_format($requested_amount, 2) . " AED.";
            $redirectUrl = ($isWorkerSelfService ? 'employee_view.php' : 'employee_view.php?id=' . urlencode($emp['id'])) . '#tab-cashadv';
            header('Location: ' . $redirectUrl);
            exit;
        }
        
        // Check total advance limit (remaining limit)
        if ($eligibility['remaining_limit'] !== null && $requested_amount > $eligibility['remaining_limit']) {
            $_SESSION['cash_advance_err'] = "Remaining total advance limit is " . number_format($eligibility['remaining_limit'], 2) . " AED. You requested " . number_format($requested_amount, 2) . " AED.";
            $redirectUrl = ($isWorkerSelfService ? 'employee_view.php' : 'employee_view.php?id=' . urlencode($emp['id'])) . '#tab-cashadv';
            header('Location: ' . $redirectUrl);
            exit;
        }
    }
    
    if ($requested_amount > 0) {
        $stmt = $conn->prepare("
            INSERT INTO cash_advances (employee_id, tx_date, amount, requested_amount, description, status, request_status, requested_by, created_by)
            VALUES (?,?,?,?,?,'open','pending',?,?)
        ");
        $stmt->execute([
            $emp['id'], 
            $tx_date, 
            $requested_amount, // amount will be updated when approved
            $requested_amount, 
            $reason ?: null, 
            (int)($_SESSION['user']['id'] ?? 0),
            (int)($_SESSION['user']['id'] ?? 0)
        ]);
        $reqLoanId = (int)$conn->lastInsertId();
        $_SESSION['cash_advance_msg'] = 'Cash advance request submitted successfully.';
        
        // Log activity
        logEmployeeActivity($conn, $emp['id'], 'cash_advance_request', "Requested cash advance of " . number_format($requested_amount, 2) . " AED. Reason: " . ($reason ?: 'N/A'));
        audit_bridge_hr_ops(
            'loan_requested',
            'cash_advances',
            $reqLoanId > 0 ? $reqLoanId : (int)$emp['id'],
            'Requested loan / advance for ' . ($emp['full_name'] ?? $emp['employee_code'])
                . ' — AED ' . number_format($requested_amount, 2),
            isset($emp['company_id']) ? (int)$emp['company_id'] : null,
            [
                'employee_id' => (int)$emp['id'],
                'requested_amount' => $requested_amount,
                'tx_date' => $tx_date,
                'reason' => $reason !== '' ? $reason : null,
            ],
            'Loan #' . ($reqLoanId > 0 ? $reqLoanId : '?'),
            isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
        );
        
        // Send email notification to owners (non-blocking)
        require_once __DIR__ . '/../includes/mailer.php';
        $employeeName = htmlspecialchars($emp['full_name'] ?: $emp['employee_code']);
        $employeeCode = htmlspecialchars($emp['employee_code']);
        $subject = "New Cash Advance Request - {$employeeName} ({$employeeCode})";
        $html = "
            <html>
            <body style='font-family: Arial, sans-serif; line-height: 1.6; color: #333;'>
                <div style='max-width: 600px; margin: 0 auto; padding: 20px;'>
                    <h2 style='color: #2c3e50; border-bottom: 2px solid #f39c12; padding-bottom: 10px;'>New Cash Advance Request</h2>
                    <p>A new cash advance request has been submitted and requires your approval.</p>
                    <div style='background: #f8f9fa; padding: 15px; border-radius: 5px; margin: 20px 0;'>
                        <p><strong>Employee:</strong> {$employeeName} ({$employeeCode})</p>
                        <p><strong>Requested Amount:</strong> " . number_format($requested_amount, 2) . " AED</p>
                        <p><strong>Request Date:</strong> " . date('M d, Y', strtotime($tx_date)) . "</p>
                        " . (!empty($reason) ? "<p><strong>Reason:</strong> " . htmlspecialchars($reason) . "</p>" : "") . "
                    </div>
                    <p style='margin-top: 20px;'>
                        <a href='" . (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') . "://{$_SERVER['HTTP_HOST']}" . (get_base_path() ? get_base_path() : '') . "/hr/cash_advances.php?request_status=pending' style='background: #f39c12; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;'>
                            Review Request
                        </a>
                    </p>
                    <p style='color: #7f8c8d; font-size: 12px; margin-top: 30px;'>
                        This is an automated notification from the HR Management System.
                    </p>
                </div>
            </body>
            </html>
        ";
        // Send email in background (non-blocking)
        send_notification_to_owners_async($conn, $subject, $html);
    } else {
        $_SESSION['cash_advance_msg'] = 'Please enter a valid amount.';
    }
    // Redirect to prevent resubmission and preserve tab (PRG pattern)
    $redirectUrl = ($isWorkerSelfService ? 'employee_view.php' : 'employee_view.php?id=' . urlencode($emp['id'])) . '#tab-cashadv';
    header('Location: ' . $redirectUrl);
    exit;
}

// Approve cash advance request (Owner only)
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['approve_cash_adv'])) {
    csrf_verify();
    if (!$isOwner) {
        http_response_code(403);
        die('Access denied. Only Owner can approve cash advance requests.');
    }
    $id = (int)($_POST['approve_cash_adv'] ?? 0);
    $approved_amount = (float)($_POST['approved_amount'] ?? 0);
    
    if ($id > 0 && $approved_amount > 0) {
        // Get cash advance details and employee email before updating
        $getStmt = $conn->prepare("
            SELECT ca.*, e.email, e.full_name, e.employee_code
            FROM cash_advances ca
            JOIN employees e ON e.id = ca.employee_id
            WHERE ca.id = ? AND ca.employee_id = ? AND ca.request_status = 'pending'
        ");
        $getStmt->execute([$id, $emp['id']]);
        $cashAdvance = $getStmt->fetch(PDO::FETCH_ASSOC);
        
        if ($cashAdvance) {
            $stmt = $conn->prepare("
                UPDATE cash_advances 
                SET request_status = 'approved',
                    amount = ?,
                    approved_amount = ?,
                    approved_by = ?,
                    approved_at = NOW(),
                    status = 'open'
                WHERE id = ? AND employee_id = ? AND request_status = 'pending'
            ");
            $stmt->execute([
                $approved_amount,
                $approved_amount,
                (int)($_SESSION['user']['id'] ?? 0),
                $id,
                $emp['id']
            ]);
            hr_loan_initialize_schedule($conn, (int)$id, $approved_amount, max(1, (int)($_POST['installment_count'] ?? 1)), $cashAdvance['tx_date'] ?? null);
            $_SESSION['cash_advance_msg'] = 'Loan / salary advance approved.';

            try {
                require_once __DIR__ . '/../includes/AuditService.php';
                AuditService::logEvent([
                    'action' => 'loan_issued',
                    'module' => 'hr',
                    'company_id' => isset($emp['company_id']) ? (int)$emp['company_id'] : current_company_id($conn),
                    'object_type' => 'cash_advances',
                    'object_id' => (string)$id,
                    'object_ref' => 'Loan #' . $id,
                    'summary' => 'Issued loan / advance #' . $id . ' for ' . ($emp['full_name'] ?? ('employee #' . $emp['id'])) . ' — AED ' . number_format($approved_amount, 2),
                    'new_data' => ['amount' => $approved_amount],
                    'source' => 'user',
                    'success' => true,
                ]);
            } catch (Throwable $ignored) {}
            
            // Log activity
            logEmployeeActivity($conn, $emp['id'], 'cash_advance_approved', "Cash advance approved: " . number_format($approved_amount, 2) . " AED", 'amount', null, (string)$approved_amount);
            
            // Send email notification to employee
            if (!empty($cashAdvance['email'])) {
                require_once __DIR__ . '/../includes/mailer.php';
                $employeeName = htmlspecialchars($cashAdvance['full_name'] ?: $cashAdvance['employee_code']);
                $employeeCode = htmlspecialchars($cashAdvance['employee_code']);
                $requestedAmount = number_format((float)($cashAdvance['requested_amount'] ?? 0), 2);
                $approvedAmountFormatted = number_format($approved_amount, 2);
                
                $subject = "Cash Advance Request Approved - {$employeeName} ({$employeeCode})";
                $html = "
                    <html>
                    <body style='font-family: Arial, sans-serif; line-height: 1.6; color: #333;'>
                        <div style='max-width: 600px; margin: 0 auto; padding: 20px;'>
                            <h2 style='color: #2c3e50; border-bottom: 2px solid #27ae60; padding-bottom: 10px;'>
                                Cash Advance Request Approved
                            </h2>
                            <p>Dear {$employeeName},</p>
                            <p>Your cash advance request has been <strong style='color: #27ae60;'>approved</strong>.</p>
                            <div style='background: #f8f9fa; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #27ae60;'>
                                <p><strong>Employee:</strong> {$employeeName} ({$employeeCode})</p>
                                <p><strong>Requested Amount:</strong> {$requestedAmount} AED</p>
                                <p><strong>Approved Amount:</strong> {$approvedAmountFormatted} AED</p>
                                <p><strong>Transaction Date:</strong> " . date('M d, Y', strtotime($cashAdvance['tx_date'])) . "</p>
                                " . (!empty($cashAdvance['description']) ? "<p><strong>Description:</strong> " . htmlspecialchars($cashAdvance['description']) . "</p>" : "") . "
                            </div>
                            <p style='margin-top: 20px;'>
                                <a href='" . (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') . "://{$_SERVER['HTTP_HOST']}" . (get_base_path() ? get_base_path() : '') . "/hr/employee_view.php" . ($isWorkerSelfService ? '' : '?id=' . urlencode($emp['id'])) . "#tab-cashadv' style='background: #27ae60; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;'>
                                    View Details
                                </a>
                            </p>
                            <p style='color: #7f8c8d; font-size: 12px; margin-top: 30px;'>
                                This is an automated notification from the HR Management System.
                            </p>
                        </div>
                    </body>
                    </html>
                ";
                send_notification_to_employee_async($conn, $cashAdvance['email'], $subject, $html);
            }
        }
    }
    // Redirect to prevent resubmission and preserve tab
    $redirectUrl = 'employee_view.php?id=' . urlencode($employee_id) . '#tab-cashadv';
    header('Location: ' . $redirectUrl);
    exit;
}

// Reject cash advance request (Owner only)
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['reject_cash_adv'])) {
    csrf_verify();
    if (!$isOwner) {
        http_response_code(403);
        die('Access denied. Only Owner can reject cash advance requests.');
    }
    $id = (int)($_POST['reject_cash_adv'] ?? 0);
    $rejection_reason = trim($_POST['rejection_reason'] ?? '');
    
    if ($id > 0) {
        // Get cash advance details and employee email before updating
        $getStmt = $conn->prepare("
            SELECT ca.*, e.email, e.full_name, e.employee_code
            FROM cash_advances ca
            JOIN employees e ON e.id = ca.employee_id
            WHERE ca.id = ? AND ca.employee_id = ? AND ca.request_status = 'pending'
        ");
        $getStmt->execute([$id, $emp['id']]);
        $cashAdvance = $getStmt->fetch(PDO::FETCH_ASSOC);
        
        if ($cashAdvance) {
            $stmt = $conn->prepare("
                UPDATE cash_advances 
                SET request_status = 'rejected',
                    approved_by = ?,
                    approved_at = NOW(),
                    rejection_reason = ?,
                    status = 'void'
                WHERE id = ? AND employee_id = ? AND request_status = 'pending'
            ");
            $stmt->execute([
                (int)($_SESSION['user']['id'] ?? 0),
                $rejection_reason ?: null,
                $id,
                $emp['id']
            ]);
            $_SESSION['cash_advance_msg'] = 'Cash advance request rejected.';
            
            // Log activity
            logEmployeeActivity($conn, $emp['id'], 'cash_advance_rejected', "Cash advance rejected. Reason: " . ($rejection_reason ?: 'Not specified'));
            audit_bridge_hr_ops(
                'loan_rejected',
                'cash_advances',
                $id,
                'Rejected loan / advance #' . $id . ' for ' . ($emp['full_name'] ?? $emp['employee_code'])
                    . ' — AED ' . number_format((float)($cashAdvance['requested_amount'] ?? 0), 2),
                isset($emp['company_id']) ? (int)$emp['company_id'] : null,
                [
                    'employee_id' => (int)$emp['id'],
                    'requested_amount' => $cashAdvance['requested_amount'] ?? null,
                    'rejection_reason' => $rejection_reason !== '' ? $rejection_reason : null,
                ],
                'Loan #' . $id,
                isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
            );
            
            // Send email notification to employee
            if (!empty($cashAdvance['email'])) {
                require_once __DIR__ . '/../includes/mailer.php';
                $employeeName = htmlspecialchars($cashAdvance['full_name'] ?: $cashAdvance['employee_code']);
                $employeeCode = htmlspecialchars($cashAdvance['employee_code']);
                $requestedAmount = number_format((float)($cashAdvance['requested_amount'] ?? 0), 2);
                
                $subject = "Cash Advance Request Rejected - {$employeeName} ({$employeeCode})";
                $html = "
                    <html>
                    <body style='font-family: Arial, sans-serif; line-height: 1.6; color: #333;'>
                        <div style='max-width: 600px; margin: 0 auto; padding: 20px;'>
                            <h2 style='color: #2c3e50; border-bottom: 2px solid #e74c3c; padding-bottom: 10px;'>
                                Cash Advance Request Rejected
                            </h2>
                            <p>Dear {$employeeName},</p>
                            <p>Your cash advance request has been <strong style='color: #e74c3c;'>rejected</strong>.</p>
                            <div style='background: #f8f9fa; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #e74c3c;'>
                                <p><strong>Employee:</strong> {$employeeName} ({$employeeCode})</p>
                                <p><strong>Requested Amount:</strong> {$requestedAmount} AED</p>
                                <p><strong>Transaction Date:</strong> " . date('M d, Y', strtotime($cashAdvance['tx_date'])) . "</p>
                                " . (!empty($cashAdvance['description']) ? "<p><strong>Description:</strong> " . htmlspecialchars($cashAdvance['description']) . "</p>" : "") . "
                            </div>
                            " . (!empty($rejection_reason) ? 
                                "<div style='background: #fee; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #e74c3c;'>
                                    <p><strong>Rejection Reason:</strong> " . htmlspecialchars($rejection_reason) . "</p>
                                </div>" : "") . "
                            <p style='margin-top: 20px;'>
                                <a href='" . (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') . "://{$_SERVER['HTTP_HOST']}" . (get_base_path() ? get_base_path() : '') . "/hr/employee_view.php" . ($isWorkerSelfService ? '' : '?id=' . urlencode($emp['id'])) . "#tab-cashadv' style='background: #e74c3c; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;'>
                                    View Details
                                </a>
                            </p>
                            <p style='color: #7f8c8d; font-size: 12px; margin-top: 30px;'>
                                This is an automated notification from the HR Management System.
                            </p>
                        </div>
                    </body>
                    </html>
                ";
                send_notification_to_employee_async($conn, $cashAdvance['email'], $subject, $html);
            }
        }
    }
    // Redirect to prevent resubmission and preserve tab
    $redirectUrl = 'employee_view.php?id=' . urlencode($employee_id) . '#tab-cashadv';
    header('Location: ' . $redirectUrl);
    exit;
}

// ADD bonus (payroll_run_build.php pays it in the run that ends in the month picked here, on top of Bonus+)
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['add_bonus'])) {
    csrf_verify();
    if (!$canManageLoans) {
        http_response_code(403);
        die('Access denied. Only Owner, Admin, or HR can add a bonus.');
    }
    $bonusAmount = round((float)($_POST['bonus_amount'] ?? 0), 2);
    $bonusDesc   = trim((string)($_POST['bonus_description'] ?? ''));
    $bonusMonthReady = hr_bonus_month_ready($conn);
    $bonusPayMonth = $bonusMonthReady ? hr_bonus_month_from_input($_POST['bonus_month'] ?? '') : null;
    if ($bonusAmount <= 0) {
        $_SESSION['bonus_err'] = 'Enter a bonus amount greater than zero.';
    } elseif ($bonusDesc === '') {
        $_SESSION['bonus_err'] = 'Enter a description for the bonus.';
    } elseif ($bonusMonthReady && $bonusPayMonth === null) {
        $_SESSION['bonus_err'] = 'Pick the month this bonus is paid in.';
    } else {
        try {
            // Optional attachments: checked first, so a refused file adds no bonus.
            $bonusFiles = hr_adj_ready($conn, 'bonus') ? hr_adj_save_files('bonus_files', 'bonus', (int)$emp['id'], HR_ADJ_MAX_FILES) : [];
            $stmt = $conn->prepare("
                INSERT INTO employee_bonuses (employee_id, bonus_date, amount, description, created_by" . ($bonusMonthReady ? ', pay_month' : '') . ")
                VALUES (?,?,?,?,?" . ($bonusMonthReady ? ',?' : '') . ")
            ");
            $stmt->execute(array_merge(
                [(int)$emp['id'], date('Y-m-d'), $bonusAmount, mb_substr($bonusDesc, 0, 500), (int)($_SESSION['user']['id'] ?? 0) ?: null],
                $bonusMonthReady ? [$bonusPayMonth] : []
            ));
            $bonusId = (int)$conn->lastInsertId();
            if ($bonusFiles) {
                $conn->prepare("UPDATE employee_bonuses SET attachments_json = ? WHERE id = ?")->execute([json_encode($bonusFiles), $bonusId]);
            }
            $_SESSION['bonus_msg'] = 'Bonus added.';
            audit_bridge_hr_ops(
                'bonus_created',
                'employee_bonuses',
                $bonusId > 0 ? $bonusId : (int)$emp['id'],
                'Added bonus for ' . ($emp['full_name'] ?? $emp['employee_code'])
                    . ' — AED ' . number_format($bonusAmount, 2),
                isset($emp['company_id']) ? (int)$emp['company_id'] : null,
                [
                    'employee_id' => (int)$emp['id'],
                    'amount' => $bonusAmount,
                    'description' => $bonusDesc,
                    'pay_month' => $bonusPayMonth,
                ],
                'Bonus #' . ($bonusId > 0 ? $bonusId : '?'),
                isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
            );
        } catch (Throwable $e) {
            error_log('add_bonus failed: ' . $e->getMessage());
            $_SESSION['bonus_err'] = ($e instanceof RuntimeException && !($e instanceof PDOException))
                ? $e->getMessage()
                : 'Could not save the bonus. Please try again.';
        }
    }
    header('Location: employee_view.php?id=' . urlencode($employee_id) . '#tab-bonus');
    exit;
}

// EDIT / DELETE bonus
if ($_SERVER['REQUEST_METHOD']==='POST' && (isset($_POST['edit_bonus']) || isset($_POST['del_bonus']))) {
    csrf_verify();
    if (!$canManageLoans) {
        http_response_code(403);
        die('Access denied. Only Owner, Admin, or HR can change a bonus.');
    }
    $isBonusDelete = isset($_POST['del_bonus']);
    $bonusId = (int)($isBonusDelete ? $_POST['del_bonus'] : $_POST['edit_bonus']);
    try {
        // Scoped to this employee, so an id from another profile does nothing.
        $prevBonus = $conn->prepare("SELECT * FROM employee_bonuses WHERE id=? AND employee_id=? LIMIT 1");
        $prevBonus->execute([$bonusId, (int)$emp['id']]);
        $prevBonusRow = $prevBonus->fetch(PDO::FETCH_ASSOC);
        if (!$prevBonusRow) {
            $_SESSION['bonus_err'] = 'That bonus was not found.';
        } elseif (!empty($prevBonusRow['paid_run_id']) && !$isBonusDelete) {
            // Already paid through a posted payroll run; changing it would not change the payslip.
            $_SESSION['bonus_err'] = 'This bonus was paid in payroll run #' . (int)$prevBonusRow['paid_run_id'] . ' and can no longer be changed.';
        } elseif (!empty($prevBonusRow['paid_run_id'])) {
            // Paid by mistake: take it back out of the posted run. The run's item
            // drops by the bonus, a reversing journal is posted for that amount,
            // and the bonus is deleted. Cash runs only; a WPS run's bank file
            // already went out with it.
            require_once __DIR__ . '/includes/hr_payroll_accounting.php';
            $paidRunId = (int)$prevBonusRow['paid_run_id'];
            $paidAmount = round((float)$prevBonusRow['amount'], 2);
            $conn->beginTransaction();
            try {
                $paidRunStmt = $conn->prepare("SELECT * FROM payroll_runs WHERE id=? LIMIT 1");
                $paidRunStmt->execute([$paidRunId]);
                $paidRun = $paidRunStmt->fetch(PDO::FETCH_ASSOC);
                if (!$paidRun) {
                    throw new RuntimeException('Payroll run #' . $paidRunId . ' was not found.');
                }
                if (($paidRun['payroll_type'] ?? 'wps') !== 'cash') {
                    throw new RuntimeException('This bonus was paid in a WPS run and cannot be deleted here.');
                }
                $paidItemStmt = $conn->prepare("SELECT id, bonus, profile_bonus, notes FROM payroll_items WHERE payroll_run_id=? AND employee_id=? LIMIT 1 FOR UPDATE");
                $paidItemStmt->execute([$paidRunId, (int)$emp['id']]);
                $paidItem = $paidItemStmt->fetch(PDO::FETCH_ASSOC);
                if (!$paidItem || (float)$paidItem['profile_bonus'] + 0.005 < $paidAmount) {
                    throw new RuntimeException('Payroll run #' . $paidRunId . ' does not hold this bonus.');
                }
                $paidNote = 'Bonus -' . number_format($paidAmount, 2) . ' (removed after posting)';
                $paidNotes = trim((string)($paidItem['notes'] ?? ''));
                $paidNotes = $paidNotes !== '' ? $paidNotes . ' | ' . $paidNote : $paidNote;
                $conn->prepare("UPDATE payroll_items SET bonus = bonus - ?, profile_bonus = profile_bonus - ?, net_pay = net_pay - ?, notes = ? WHERE id = ?")
                     ->execute([$paidAmount, $paidAmount, $paidAmount, mb_substr($paidNotes, 0, 255), (int)$paidItem['id']]);
                $conn->prepare("DELETE FROM employee_bonuses WHERE id=? AND employee_id=?")->execute([$bonusId, (int)$emp['id']]);
                $reversalJournalId = hr_payroll_post_bonus_adjustment(
                    $conn, $paidRun, $paidAmount, $bonusId,
                    isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null,
                    true
                );
                $conn->commit();
            } catch (Throwable $e) {
                if ($conn->inTransaction()) {
                    $conn->rollBack();
                }
                throw $e;
            }
            hr_adj_delete_files($prevBonusRow['attachments_json'] ?? null);
            $_SESSION['bonus_msg'] = 'Paid bonus deleted. Payroll run #' . $paidRunId . ' reduced by ' . number_format($paidAmount, 2)
                . ' and reversing journal #' . $reversalJournalId . ' posted.';
            audit_bridge_hr_ops(
                'bonus_paid_deleted',
                'employee_bonuses',
                $bonusId,
                'Deleted paid bonus for ' . ($emp['full_name'] ?? $emp['employee_code'])
                    . ' — AED ' . number_format($paidAmount, 2) . ' taken out of payroll run #' . $paidRunId,
                isset($emp['company_id']) ? (int)$emp['company_id'] : null,
                [
                    'employee_id' => (int)$emp['id'],
                    'bonus_date' => $prevBonusRow['bonus_date'],
                    'amount' => $prevBonusRow['amount'],
                    'description' => $prevBonusRow['description'],
                    'payroll_run_id' => $paidRunId,
                    'reversal_journal_id' => $reversalJournalId,
                ],
                'Bonus #' . $bonusId,
                isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
            );
        } elseif ($isBonusDelete) {
            $conn->prepare("DELETE FROM employee_bonuses WHERE id=? AND employee_id=?")->execute([$bonusId, (int)$emp['id']]);
            hr_adj_delete_files($prevBonusRow['attachments_json'] ?? null);
            $_SESSION['bonus_msg'] = 'Bonus deleted.';
            audit_bridge_hr_ops(
                'bonus_deleted',
                'employee_bonuses',
                $bonusId,
                'Deleted bonus for ' . ($emp['full_name'] ?? $emp['employee_code'])
                    . ' — AED ' . number_format((float)$prevBonusRow['amount'], 2),
                isset($emp['company_id']) ? (int)$emp['company_id'] : null,
                [
                    'employee_id' => (int)$emp['id'],
                    'bonus_date' => $prevBonusRow['bonus_date'],
                    'amount' => $prevBonusRow['amount'],
                    'description' => $prevBonusRow['description'],
                ],
                'Bonus #' . $bonusId,
                isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
            );
        } else {
            $bonusAmount = round((float)($_POST['bonus_amount'] ?? 0), 2);
            $bonusDesc   = trim((string)($_POST['bonus_description'] ?? ''));
            $bonusMonthReady = hr_bonus_month_ready($conn);
            $bonusPayMonth = $bonusMonthReady ? hr_bonus_month_from_input($_POST['bonus_month'] ?? '') : null;
            if ($bonusAmount <= 0) {
                $_SESSION['bonus_err'] = 'Enter a bonus amount greater than zero.';
            } elseif ($bonusDesc === '') {
                $_SESSION['bonus_err'] = 'Enter a description for the bonus.';
            } elseif ($bonusMonthReady && $bonusPayMonth === null) {
                $_SESSION['bonus_err'] = 'Pick the month this bonus is paid in.';
            } else {
                $bonusDesc = mb_substr($bonusDesc, 0, 500);
                // Optional attachments: added to the ones already on this bonus.
                $bonusOldFiles = hr_adj_files($prevBonusRow['attachments_json'] ?? null);
                $bonusFiles = hr_adj_ready($conn, 'bonus') ? hr_adj_save_files('bonus_files', 'bonus', (int)$emp['id'], HR_ADJ_MAX_FILES - count($bonusOldFiles)) : [];
                $conn->prepare("UPDATE employee_bonuses SET amount=?, description=?" . ($bonusMonthReady ? ', pay_month=?' : '') . " WHERE id=? AND employee_id=?")
                     ->execute(array_merge([$bonusAmount, $bonusDesc], $bonusMonthReady ? [$bonusPayMonth] : [], [$bonusId, (int)$emp['id']]));
                if ($bonusFiles) {
                    $conn->prepare("UPDATE employee_bonuses SET attachments_json = ? WHERE id = ? AND employee_id = ?")
                         ->execute([json_encode(array_merge($bonusOldFiles, $bonusFiles)), $bonusId, (int)$emp['id']]);
                }
                $_SESSION['bonus_msg'] = 'Bonus updated.';
                audit_bridge_hr_ops(
                    'bonus_updated',
                    'employee_bonuses',
                    $bonusId,
                    'Updated bonus for ' . ($emp['full_name'] ?? $emp['employee_code'])
                        . ' — AED ' . number_format((float)$prevBonusRow['amount'], 2)
                        . ' to AED ' . number_format($bonusAmount, 2),
                    isset($emp['company_id']) ? (int)$emp['company_id'] : null,
                    [
                        'employee_id' => (int)$emp['id'],
                        'old_amount' => $prevBonusRow['amount'],
                        'old_description' => $prevBonusRow['description'],
                        'old_pay_month' => $prevBonusRow['pay_month'] ?? null,
                        'amount' => $bonusAmount,
                        'description' => $bonusDesc,
                        'pay_month' => $bonusPayMonth,
                    ],
                    'Bonus #' . $bonusId,
                    isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
                );
            }
        }
    } catch (Throwable $e) {
        error_log('bonus change failed: ' . $e->getMessage());
        $_SESSION['bonus_err'] = ($e instanceof RuntimeException && !($e instanceof PDOException))
            ? 'Could not save the change: ' . $e->getMessage()
            : 'Could not save the change. Please try again.';
    }
    header('Location: employee_view.php?id=' . urlencode($employee_id) . '#tab-bonus');
    exit;
}

// ADD other deduction
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['add_deduction'])) {
    csrf_verify();
  $tx_date = $_POST['tx_date'] ?? date('Y-m-d');
  $amount  = (float)($_POST['amount'] ?? 0);
  $dtype   = $_POST['dtype'] ?? 'other'; // enum: fine, charge_duty, uniform, other
  $notes   = trim($_POST['notes'] ?? '');
  // Optional attachments: checked first, so a refused file adds no deduction.
  $dedFiles = [];
  if ($amount > 0 && $canManageLoans && hr_adj_ready($conn, 'deduction')) {
    try {
      $dedFiles = hr_adj_save_files('ded_files', 'deduction', (int)$emp['id'], HR_ADJ_MAX_FILES);
    } catch (RuntimeException $e) {
      $ded_msg = 'Deduction not added. ' . $e->getMessage();
      $amount = 0;
    }
  }
  if ($amount > 0) {
    $hasRem = false;
    try {
      $chk = $conn->query("SHOW COLUMNS FROM employee_deductions LIKE 'remaining_balance'");
      $hasRem = $chk && $chk->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
      $hasRem = false;
    }
    if ($hasRem) {
      $stmt = $conn->prepare("
        INSERT INTO employee_deductions (employee_id, tx_date, amount, remaining_balance, preferred_settle_method, settle_status, dtype, notes, created_by)
        VALUES (?,?,?,?, 'payroll', 'open', ?,?,?)
      ");
      $stmt->execute([$emp['id'], $tx_date, $amount, $amount, $dtype, $notes ?: null, (int)($_SESSION['user']['id'] ?? 0)]);
    } else {
      $stmt = $conn->prepare("
        INSERT INTO employee_deductions (employee_id, tx_date, amount, dtype, notes, created_by)
        VALUES (?,?,?,?,?,?)
      ");
      $stmt->execute([$emp['id'],$tx_date,$amount,$dtype,$notes ?: null,(int)($_SESSION['user']['id'] ?? 0)]);
    }
    $dedId = (int)$conn->lastInsertId();
    if ($dedFiles) {
      $conn->prepare("UPDATE employee_deductions SET attachments_json = ? WHERE id = ?")->execute([json_encode($dedFiles), $dedId]);
    }
    $ded_msg = 'Deduction added.';
    audit_bridge_hr_ops(
      'deduction_created',
      'employee_deductions',
      $dedId > 0 ? $dedId : (int)$emp['id'],
      'Created ' . $dtype . ' deduction for ' . ($emp['full_name'] ?? $emp['employee_code'])
        . ' — AED ' . number_format($amount, 2) . ' on ' . $tx_date,
      isset($emp['company_id']) ? (int)$emp['company_id'] : null,
      [
        'employee_id' => (int)$emp['id'],
        'tx_date' => $tx_date,
        'amount' => $amount,
        'dtype' => $dtype,
        'notes' => $notes !== '' ? $notes : null,
      ],
      'Deduction #' . ($dedId > 0 ? $dedId : '?'),
      isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
    );
  }
  // Reload the page, so refreshing it afterwards cannot add the same deduction again.
  if ($ded_msg !== '') {
    $_SESSION['deduction_msg'] = $ded_msg;
  }
  header('Location: employee_view.php?id=' . urlencode($employee_id) . '#tab-deduct');
  exit;
}

// DEL deduction
// A deduction behind an approved bill entry stays: the bill is final, and payroll may already hold it.
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['del_deduction']) && hr_bills_ready($conn)) {
  $billLock = $conn->prepare("SELECT id FROM employee_bills WHERE deduction_id = ? AND status = 'approved' LIMIT 1");
  $billLock->execute([(int)$_POST['del_deduction']]);
  if ($billLock->fetchColumn()) {
    csrf_verify();
    $ded_msg = 'This deduction comes from an approved bill, so it cannot be deleted.';
    unset($_POST['del_deduction']);
  }
}

if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['del_deduction'])) {
    csrf_verify();
  $delDedId = (int)$_POST['del_deduction'];
  $prevDed = $conn->prepare("SELECT * FROM employee_deductions WHERE id=? AND employee_id=? LIMIT 1");
  $prevDed->execute([$delDedId, $emp['id']]);
  $prevDedRow = $prevDed->fetch(PDO::FETCH_ASSOC);
  $stmt = $conn->prepare("DELETE FROM employee_deductions WHERE id=? AND employee_id=?");
  $stmt->execute([$delDedId, $emp['id']]);
  hr_adj_delete_files($prevDedRow['attachments_json'] ?? null);
  $ded_msg = 'Deduction removed.';
  if ($prevDedRow) {
    audit_bridge_hr_ops(
      'deduction_deleted',
      'employee_deductions',
      $delDedId,
      'Deleted ' . ($prevDedRow['dtype'] ?? 'deduction') . ' for ' . ($emp['full_name'] ?? $emp['employee_code'])
        . ' — AED ' . number_format((float)($prevDedRow['amount'] ?? 0), 2),
      isset($emp['company_id']) ? (int)$emp['company_id'] : null,
      [
        'employee_id' => (int)$emp['id'],
        'tx_date' => $prevDedRow['tx_date'] ?? null,
        'amount' => $prevDedRow['amount'] ?? null,
        'dtype' => $prevDedRow['dtype'] ?? null,
      ],
      'Deduction #' . $delDedId,
      isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
    );
  }
}

// ATTACH more files to a bonus, deduction or loan that is already there, or REMOVE one of its files
if ($_SERVER['REQUEST_METHOD']==='POST' && (isset($_POST['attach_adj']) || isset($_POST['remove_adj']))) {
    csrf_verify();
    if (!$canManageLoans) {
        http_response_code(403);
        die('Access denied. Only Owner, Admin, or HR can change attachments.');
    }
    $adjRemove = isset($_POST['remove_adj']);
    $adjKind = (string)($adjRemove ? $_POST['remove_adj'] : $_POST['attach_adj']);
    $adjKind = in_array($adjKind, ['bonus', 'loan'], true) ? $adjKind : 'deduction';
    $adjId = (int)($_POST['adj_id'] ?? 0);
    try {
        if (!hr_adj_ready($conn, $adjKind)) {
            throw new RuntimeException('Attachments are not set up yet.');
        }
        $adjTable = hr_adj_table($adjKind);
        $adjRow = $conn->prepare("SELECT id, attachments_json FROM {$adjTable} WHERE id = ? AND employee_id = ? LIMIT 1");
        $adjRow->execute([$adjId, (int)$emp['id']]);
        $adjRow = $adjRow->fetch(PDO::FETCH_ASSOC);
        if (!$adjRow) {
            throw new RuntimeException('That entry was not found.');
        }
        $adjFiles = hr_adj_files($adjRow['attachments_json']);
        if ($adjRemove) {
            $adjN = (int)($_POST['adj_n'] ?? -1);
            if (!isset($adjFiles[$adjN])) {
                throw new RuntimeException('That attachment was not found.');
            }
            $adjGone = [$adjFiles[$adjN]];
            unset($adjFiles[$adjN]);
            $adjFiles = array_values($adjFiles);
            $adjDone = 'Attachment removed.';
            $adjSummary = 'Removed an attachment from ';
        } else {
            $adjNew = hr_adj_save_files('adj_files', $adjKind, (int)$emp['id'], HR_ADJ_MAX_FILES - count($adjFiles));
            if (!$adjNew) {
                throw new RuntimeException('Choose a file to attach.');
            }
            $adjGone = [];
            $adjFiles = array_merge($adjFiles, $adjNew);
            $adjDone = count($adjNew) === 1 ? 'Attachment saved.' : count($adjNew) . ' attachments saved.';
            $adjSummary = 'Added ' . count($adjNew) . ' attachment(s) to ';
        }
        $conn->prepare("UPDATE {$adjTable} SET attachments_json = ? WHERE id = ? AND employee_id = ?")
             ->execute([$adjFiles ? json_encode($adjFiles) : null, $adjId, (int)$emp['id']]);
        hr_adj_delete_files($adjGone);
        $_SESSION[['bonus' => 'bonus_msg', 'loan' => 'cash_advance_msg'][$adjKind] ?? 'deduction_msg'] = $adjDone;
        audit_bridge_hr_ops(
            $adjKind . '_attachment',
            $adjTable,
            $adjId,
            $adjSummary . $adjKind . ' for ' . ($emp['full_name'] ?? $emp['employee_code']),
            isset($emp['company_id']) ? (int)$emp['company_id'] : null,
            ['employee_id' => (int)$emp['id'], 'attachments' => count($adjFiles)],
            ucfirst($adjKind) . ' #' . $adjId,
            isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
        );
    } catch (Throwable $e) {
        error_log('attachment change failed: ' . $e->getMessage());
        $adjErr = ($e instanceof RuntimeException && !($e instanceof PDOException)) ? $e->getMessage() : 'Could not save the change. Please try again.';
        if ($adjKind === 'bonus') {
            $_SESSION['bonus_err'] = $adjErr;
        } elseif ($adjKind === 'loan') {
            $_SESSION['cash_advance_err'] = $adjErr;
        } else {
            $_SESSION['deduction_msg'] = 'Attachment not saved. ' . $adjErr;
        }
    }
    header('Location: employee_view.php?id=' . urlencode($employee_id) . (['bonus' => '#tab-bonus', 'loan' => '#tab-cashadv'][$adjKind] ?? '#tab-deduct'));
    exit;
}

// Lists
$cashRows = $conn->prepare("
  SELECT *
  FROM cash_advances
  WHERE employee_id=?
  ORDER BY tx_date DESC, id DESC
");
$cashRows->execute([$emp['id']]);
$cashRows = $cashRows->fetchAll(PDO::FETCH_ASSOC);

$loanHistoryRows = hr_loan_history_rows($conn, (int)$emp['id']);

$cashAppliedRows = $conn->prepare("
  SELECT pr.id AS run_id,
         pr.period_from,
         pr.period_to,
         pr.status,
         ROUND(pi.adv_applied,2) AS adv_applied
  FROM payroll_runs pr
  JOIN payroll_items pi ON pi.payroll_run_id = pr.id
  WHERE pi.employee_id = ? AND pi.adv_applied > 0
  ORDER BY pr.period_from DESC, pr.id DESC
");
$cashAppliedRows->execute([$emp['id']]);
$cashAppliedRows = $cashAppliedRows->fetchAll(PDO::FETCH_ASSOC);

$dedRowsSql = "SELECT * FROM employee_deductions WHERE employee_id=? ORDER BY tx_date DESC, id DESC";
$dedRows = $conn->prepare($dedRowsSql);
$dedRows->execute([$emp['id']]);
$dedRows = $dedRows->fetchAll(PDO::FETCH_ASSOC);

$dedAppliedRows = $conn->prepare("
  SELECT pr.id AS run_id,
         pr.period_from,
         pr.period_to,
         pr.status,
         ROUND(pi.other_applied,2) AS amount_applied
  FROM payroll_runs pr
  JOIN payroll_items pi ON pi.payroll_run_id = pr.id
  WHERE pi.employee_id = ? AND pi.other_applied > 0
  ORDER BY pr.period_from DESC, pr.id DESC
");
$dedAppliedRows->execute([$emp['id']]);
$dedAppliedRows = $dedAppliedRows->fetchAll(PDO::FETCH_ASSOC);

$dedCashSettlements = [];
if (hr_deduction_settlements_table_ready($conn)) {
  $st = $conn->prepare("SELECT * FROM hr_deduction_settlements WHERE employee_id = ? ORDER BY settle_date DESC, id DESC");
  $st->execute([$emp['id']]);
  $dedCashSettlements = $st->fetchAll(PDO::FETCH_ASSOC);
}

// Balances for banners
if (hr_loans_schema_ready($conn)) {
  $cashAvail = hr_loan_employee_outstanding($conn, (int)$emp['id']);
  $cashIssued = (float)$conn->query("
    SELECT COALESCE(SUM(COALESCE(principal, amount)),0) FROM cash_advances
    WHERE employee_id={$emp['id']} AND status<>'void'
    AND (request_status IS NULL OR request_status = 'approved')
  ")->fetchColumn();
  $cashApplied = max(0, $cashIssued - $cashAvail);
} else {
  $cashIssued = (float)$conn->query("
    SELECT COALESCE(SUM(amount),0) FROM cash_advances
    WHERE employee_id={$emp['id']} AND status<>'void'
    AND (request_status IS NULL OR request_status = 'approved' OR request_status = 'rejected')
  ")->fetchColumn();

  $cashApplied = (float)$conn->query("
    SELECT COALESCE(SUM(pi.adv_applied),0)
    FROM payroll_items pi JOIN payroll_runs pr ON pr.id=pi.payroll_run_id
    WHERE pi.employee_id={$emp['id']} AND pr.status IN ('open','posted','finalized','paid')
  ")->fetchColumn();

  $cashAvail = max(0,$cashIssued-$cashApplied);
}

// Bonuses for this employee. Empty if the table is not there yet.
$bonusRows = [];
$bonusTotal = 0.0;
try {
  $bq = $conn->prepare("
    SELECT b.id, b.bonus_date, b.amount, b.description, b.paid_run_id,
           " . (hr_bonus_month_ready($conn) ? 'b.pay_month' : 'NULL AS pay_month') . ",
           " . (hr_adj_ready($conn, 'bonus') ? 'b.attachments_json' : 'NULL AS attachments_json') . ",
           COALESCE(pr.payroll_type, 'wps') AS paid_run_type,
           COALESCE(NULLIF(u.fullname,''), u.username) AS added_by
    FROM employee_bonuses b
    LEFT JOIN user u ON u.id = b.created_by
    LEFT JOIN payroll_runs pr ON pr.id = b.paid_run_id
    WHERE b.employee_id = ?
    ORDER BY b.bonus_date DESC, b.id DESC
  ");
  $bq->execute([(int)$emp['id']]);
  $bonusRows = $bq->fetchAll(PDO::FETCH_ASSOC);
  foreach ($bonusRows as $bonusRow) {
    $bonusTotal += (float)$bonusRow['amount'];
  }
} catch (Throwable $e) {
  $bonusRows = [];
}

// Who last changed each bonus, from the audit log. "Added by" stays the person
// who created it; a later edit by someone else is shown under it.
$bonusUpdatedBy = [];
if ($bonusRows) try {
  $bonusIdList = array_map(static fn($r) => (string)(int)$r['id'], $bonusRows);
  $bu = $conn->prepare("
    SELECT a.object_id, UNIX_TIMESTAMP(a.created_at) AS ts,
           COALESCE(NULLIF(u.fullname,''), u.username, a.user_name) AS by_name
    FROM audit_log a
    LEFT JOIN user u ON u.id = a.user_id
    WHERE a.action = 'bonus_updated' AND a.object_type = 'employee_bonuses'
      AND a.object_id IN (" . implode(',', array_fill(0, count($bonusIdList), '?')) . ")
    ORDER BY a.id ASC
  ");
  $bu->execute($bonusIdList);
  $bonusUpdatedTz = new DateTimeZone('Asia/Dubai');
  foreach ($bu->fetchAll(PDO::FETCH_ASSOC) as $buRow) {
    // Ascending, so the last edit wins.
    $bonusUpdatedBy[(int)$buRow['object_id']] = [
      'by' => trim((string)($buRow['by_name'] ?? '')),
      'when' => (new DateTime('@' . (int)$buRow['ts']))->setTimezone($bonusUpdatedTz)->format('d M Y, h:i A'),
    ];
  }
} catch (Throwable $e) {
  $bonusUpdatedBy = [];
}

// Bonus history for the History button: who added, changed or deleted a bonus,
// read back from the audit log entries the bonus actions write.
$bonusHistory = [];
if ($canManageLoans) try {
  $bh = $conn->prepare("
    SELECT a.action, a.object_id, a.new_data, a.user_name, UNIX_TIMESTAMP(a.created_at) AS ts,
           COALESCE(NULLIF(u.fullname,''), u.username, a.user_name) AS by_name
    FROM audit_log a
    LEFT JOIN user u ON u.id = a.user_id
    WHERE a.action IN ('bonus_created','bonus_updated','bonus_deleted','bonus_paid_deleted','payroll_bonus_added_after_post')
      AND a.new_data LIKE ?
    ORDER BY a.id DESC
    LIMIT 500
  ");
  $bh->execute(['%' . (int)$emp['id'] . '%']);
  $bonusHistoryTz = new DateTimeZone('Asia/Dubai');
  foreach ($bh->fetchAll(PDO::FETCH_ASSOC) as $bhRow) {
    $bhData = json_decode((string)$bhRow['new_data'], true);
    if (!is_array($bhData)) continue;
    $bhMoney = static fn($v): string => number_format((float)$v, 2);
    $bhDesc = rtrim(trim((string)($bhData['description'] ?? '')), '.');
    $bhLabel = '';
    $bhClass = 'secondary';
    $bhText = '';
    if ($bhRow['action'] === 'payroll_bonus_added_after_post') {
      $bhEmpIds = array_map('intval', (array)($bhData['employee_ids'] ?? []));
      if (!in_array((int)$emp['id'], $bhEmpIds, true)) continue;
      $bhLabel = 'Paid';
      $bhClass = 'primary';
      // The amount is the whole press, so only quote it when this employee
      // was the only one. The run is the audited object.
      $bhText = (count($bhEmpIds) === 1 ? 'Bonus ' . $bhMoney($bhData['amount'] ?? 0) : 'Waiting bonus')
        . ' added to posted payroll run #' . (int)$bhRow['object_id']
        . (!empty($bhData['journal_id']) ? ' (journal #' . (int)$bhData['journal_id'] . ')' : '') . '.';
    } else {
      if ((int)($bhData['employee_id'] ?? 0) !== (int)$emp['id']) continue;
      if ($bhRow['action'] === 'bonus_created') {
        $bhLabel = 'Added';
        $bhClass = 'success';
        $bhText = 'Added bonus ' . $bhMoney($bhData['amount'] ?? 0) . ($bhDesc !== '' ? ' — ' . $bhDesc : '') . '.';
      } elseif ($bhRow['action'] === 'bonus_updated') {
        $bhLabel = 'Updated';
        $bhClass = 'warning';
        $bhParts = [];
        if (abs((float)($bhData['old_amount'] ?? 0) - (float)($bhData['amount'] ?? 0)) > 0.005) {
          $bhParts[] = 'amount from ' . $bhMoney($bhData['old_amount'] ?? 0) . ' to ' . $bhMoney($bhData['amount'] ?? 0);
        }
        $bhOldDesc = rtrim(trim((string)($bhData['old_description'] ?? '')), '.');
        if ($bhOldDesc !== $bhDesc) {
          $bhParts[] = 'description from "' . $bhOldDesc . '" to "' . $bhDesc . '"';
        }
        $bhText = $bhParts
          ? 'Changed ' . implode(' and ', $bhParts) . '.'
          : 'Saved bonus ' . $bhMoney($bhData['amount'] ?? 0) . ' with no change.';
      } elseif ($bhRow['action'] === 'bonus_deleted') {
        $bhLabel = 'Deleted';
        $bhClass = 'danger';
        $bhText = 'Deleted bonus ' . $bhMoney($bhData['amount'] ?? 0) . ($bhDesc !== '' ? ' — ' . $bhDesc : '') . '.';
      } else {
        $bhLabel = 'Deleted (paid)';
        $bhClass = 'danger';
        $bhText = 'Deleted paid bonus ' . $bhMoney($bhData['amount'] ?? 0) . ($bhDesc !== '' ? ' — ' . $bhDesc : '')
          . '. Taken out of payroll run #' . (int)($bhData['payroll_run_id'] ?? 0)
          . (!empty($bhData['reversal_journal_id']) ? ' (reversing journal #' . (int)$bhData['reversal_journal_id'] . ')' : '') . '.';
      }
    }
    $bonusHistory[] = [
      'when' => (new DateTime('@' . (int)$bhRow['ts']))->setTimezone($bonusHistoryTz)->format('d M Y, h:i A'),
      'by' => trim((string)($bhRow['by_name'] ?? '')) ?: '—',
      'label' => $bhLabel,
      'class' => $bhClass,
      'text' => $bhText,
    ];
  }
} catch (Throwable $e) {
  $bonusHistory = [];
}

$hasDedRemainingCol = false;
try {
  $chk = $conn->query("SHOW COLUMNS FROM employee_deductions LIKE 'remaining_balance'");
  $hasDedRemainingCol = $chk && $chk->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
  $hasDedRemainingCol = false;
}
if ($hasDedRemainingCol) {
  $dedAvail = (float)$conn->query("
    SELECT COALESCE(SUM(remaining_balance),0) FROM employee_deductions
    WHERE employee_id={$emp['id']} AND COALESCE(settle_status,'open')='open'
  ")->fetchColumn();
  $dedIssued = (float)$conn->query("
    SELECT COALESCE(SUM(amount),0) FROM employee_deductions WHERE employee_id={$emp['id']}
  ")->fetchColumn();
  $dedApplied = max(0, $dedIssued - $dedAvail);
} else {
  $dedIssued = (float)$conn->query("
    SELECT COALESCE(SUM(amount),0) FROM employee_deductions
    WHERE employee_id={$emp['id']}
  ")->fetchColumn();

  $dedApplied = (float)$conn->query("
    SELECT COALESCE(SUM(pi.other_applied),0)
    FROM payroll_items pi JOIN payroll_runs pr ON pr.id=pi.payroll_run_id
    WHERE pi.employee_id={$emp['id']} AND pr.status IN ('open','posted','finalized','paid')
  ")->fetchColumn();

  $dedAvail = max(0,$dedIssued-$dedApplied);
}

// Receipts are one per payment. Payments of each deduction / loan, for the Receipt button on its row.
$dedPaysById = [];
foreach ($dedCashSettlements as $s) {
  $dedPaysById[(int)$s['deduction_id']][] = $s;
}
$loanPaysById = [];
foreach ($loanHistoryRows as $hRow) {
  if (($hRow['type'] ?? '') === 'loan_settlement' && !empty($hRow['meta']['id']) && !empty($hRow['meta']['loan_id'])) {
    $loanPaysById[(int)$hRow['meta']['loan_id']][] = $hRow['meta'];
  }
}
// One payment: a Receipt button. Several: a Receipts list, the combined receipt first, then one line per payment.
$payReceiptBtn = static function (string $type, int $itemId, array $pays): string {
  if (!$pays) {
    return '';
  }
  $url = static fn(array $s) => 'payment_receipt.php?type=' . $type . '&amp;pay=' . (int)$s['id'];
  if (count($pays) === 1) {
    return '<a class="btn btn-sm btn-outline-secondary" href="' . $url($pays[0]) . '" target="_blank" title="Receipt of the payment"><i class="bi bi-receipt me-1"></i>Receipt</a>';
  }
  $html = '<div class="dropdown d-inline-block"><button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle pay-receipts-toggle" data-bs-toggle="dropdown" aria-expanded="false" title="A combined receipt, or one receipt for each payment"><i class="bi bi-receipt me-1"></i>Receipts</button><ul class="dropdown-menu dropdown-menu-end">'
    . '<li><a class="dropdown-item small fw-semibold" href="payment_receipt.php?type=' . $type . '&amp;id=' . $itemId . '" target="_blank">Combined receipt (all ' . count($pays) . ' payments)</a></li>'
    . '<li><hr class="dropdown-divider"></li>';
  foreach ($pays as $s) {
    $html .= '<li><a class="dropdown-item small" href="' . $url($s) . '" target="_blank">'
      . htmlspecialchars($s['settle_date'] . ' · ' . hr_settle_how($s) . ' · ' . number_format((float)$s['amount'], 2)) . '</a></li>';
  }
  return $html . '</ul></div>';
};

// Loans and Deductions: a dot on the tab while anything is still to pay, and one word beside the heading.
$tabPayDot = static function (float $outstanding): string {
  return $outstanding > 0.005
    ? '<span class="tab-pay-dot" title="AED ' . number_format($outstanding, 2) . ' still to pay" style="display:inline-block;width:8px;height:8px;margin-left:6px;border-radius:50%;background:#dc3545;box-shadow:0 0 0 2px #fff;vertical-align:middle;"></span>'
    : '';
};
$payHeadBadge = static function (float $issued, float $outstanding): string {
  if ($outstanding > 0.005) {
    return '<span class="badge text-bg-warning ms-2 align-middle">Pending</span>';
  }
  return $issued > 0.005 ? '<span class="badge text-bg-success ms-2 align-middle">Fully paid</span>' : '';
};

/* ------------------------------------
   POST Handlers for New Features
------------------------------------- */

// Emergency Contacts
$emergency_msg = '';
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['add_emergency_contact'])) {
    csrf_verify();
    $name = trim($_POST['name'] ?? '');
    $relationship = trim($_POST['relationship'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $priority = (int)($_POST['priority'] ?? 1);
    if ($name) {
        $stmt = $conn->prepare("INSERT INTO emergency_contacts (employee_id, name, relationship, phone, email, priority) VALUES (?,?,?,?,?,?)");
        $stmt->execute([$emp['id'], $name, $relationship ?: null, $phone ?: null, $email ?: null, $priority]);
        $contactIdNew = (int)$conn->lastInsertId();
        $_SESSION['emergency_msg'] = 'Emergency contact added.';
        
        // Log activity
        logEmployeeActivity($conn, $emp['id'], 'emergency_contact_added', "Added emergency contact: {$name}" . ($relationship ? " ({$relationship})" : ''));
        audit_bridge_hr_ops(
            'emergency_contact_added',
            'emergency_contacts',
            $contactIdNew > 0 ? $contactIdNew : (int)$emp['id'],
            'Added emergency contact ' . $name
                . ($relationship ? (' (' . $relationship . ')') : '')
                . ' for ' . ($emp['full_name'] ?? $emp['employee_code']),
            isset($emp['company_id']) ? (int)$emp['company_id'] : null,
            [
                'employee_id' => (int)$emp['id'],
                'name' => $name,
                'relationship' => $relationship !== '' ? $relationship : null,
                'phone' => $phone !== '' ? $phone : null,
            ],
            'Contact #' . ($contactIdNew > 0 ? $contactIdNew : '?'),
            isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
        );
        
        // Redirect to prevent resubmission and preserve tab (PRG pattern)
        $redirectUrl = ($isWorkerSelfService ? 'employee_view.php' : 'employee_view.php?id=' . urlencode($emp['id'])) . '#tab-emergency';
        header('Location: ' . $redirectUrl);
        exit;
    }
}
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['del_emergency_contact'])) {
    csrf_verify();
    $contactId = (int)($_POST['del_emergency_contact'] ?? 0);
    
    // Get contact name before deleting for logging
    $contactName = '';
    $nameStmt = $conn->prepare("SELECT name FROM emergency_contacts WHERE id=? AND employee_id=?");
    $nameStmt->execute([$contactId, $emp['id']]);
    $contactRow = $nameStmt->fetch(PDO::FETCH_ASSOC);
    if ($contactRow) {
        $contactName = $contactRow['name'];
    }
    
    $stmt = $conn->prepare("DELETE FROM emergency_contacts WHERE id=? AND employee_id=?");
    $stmt->execute([$contactId, $emp['id']]);
    $_SESSION['emergency_msg'] = 'Emergency contact removed.';
    
    // Log activity
    if ($contactName) {
        logEmployeeActivity($conn, $emp['id'], 'emergency_contact_deleted', "Deleted emergency contact: {$contactName}");
    }
    audit_bridge_hr_ops(
        'emergency_contact_deleted',
        'emergency_contacts',
        $contactId,
        'Deleted emergency contact'
            . ($contactName !== '' ? (' ' . $contactName) : '')
            . ' for ' . ($emp['full_name'] ?? $emp['employee_code']),
        isset($emp['company_id']) ? (int)$emp['company_id'] : null,
        ['employee_id' => (int)$emp['id'], 'name' => $contactName !== '' ? $contactName : null],
        'Contact #' . $contactId,
        isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
    );
    
    // Redirect to prevent resubmission and preserve tab (PRG pattern)
    $redirectUrl = ($isWorkerSelfService ? 'employee_view.php' : 'employee_view.php?id=' . urlencode($emp['id'])) . '#tab-emergency';
    header('Location: ' . $redirectUrl);
    exit;
}
$emergency_msg = $_SESSION['emergency_msg'] ?? '';
unset($_SESSION['emergency_msg']);

// Internal Notes
$note_msg = '';
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['add_note']) && !$workerReadOnly) {
    csrf_verify();
    $note_text = trim($_POST['note_text'] ?? '');
    $note_type = $_POST['note_type'] ?? 'general';
    if ($note_text) {
        $stmt = $conn->prepare("INSERT INTO employee_notes (employee_id, note_text, note_type, created_by) VALUES (?,?,?,?)");
        $stmt->execute([$emp['id'], $note_text, $note_type, (int)($_SESSION['user']['id'] ?? 0)]);
        $noteId = (int)$conn->lastInsertId();
        $_SESSION['note_msg'] = 'Note added.';
        audit_bridge_hr_ops(
            'note_added',
            'employee_notes',
            $noteId > 0 ? $noteId : (int)$emp['id'],
            'Added HR note (' . $note_type . ') for ' . ($emp['full_name'] ?? $emp['employee_code']),
            isset($emp['company_id']) ? (int)$emp['company_id'] : null,
            [
                'employee_id' => (int)$emp['id'],
                'note_type' => $note_type,
                'note_preview' => mb_substr($note_text, 0, 120),
            ],
            'Note #' . ($noteId > 0 ? $noteId : '?'),
            isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
        );
        header('Location: employee_view.php?id=' . urlencode($emp['id']) . '#tab-notes');
        exit;
    }
}
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['del_note']) && !$workerReadOnly) {
    csrf_verify();
    $delNoteId = (int)$_POST['del_note'];
    $stmt = $conn->prepare("DELETE FROM employee_notes WHERE id=? AND employee_id=?");
    $stmt->execute([$delNoteId, $emp['id']]);
    $_SESSION['note_msg'] = 'Note removed.';
    audit_bridge_hr_ops(
        'note_deleted',
        'employee_notes',
        $delNoteId,
        'Deleted HR note #' . $delNoteId . ' for ' . ($emp['full_name'] ?? $emp['employee_code']),
        isset($emp['company_id']) ? (int)$emp['company_id'] : null,
        ['employee_id' => (int)$emp['id']],
        'Note #' . $delNoteId,
        isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
    );
    header('Location: employee_view.php?id=' . urlencode($emp['id']) . '#tab-notes');
    exit;
}
$note_msg = $_SESSION['note_msg'] ?? '';
unset($_SESSION['note_msg']);


// Employment History
$history_msg = '';
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['add_history']) && !$workerReadOnly) {
    csrf_verify();
    $event_type = $_POST['event_type'] ?? 'other';
    $event_date = $_POST['event_date'] ?: date('Y-m-d');
    $title = trim($_POST['title'] ?? '');
    $dept_id = $_POST['department_id'] ? (int)$_POST['department_id'] : null;
    $loc_id = $_POST['location_id'] ? (int)$_POST['location_id'] : null;
    $salary_before = $_POST['salary_before'] ? (float)$_POST['salary_before'] : null;
    $salary_after = $_POST['salary_after'] ? (float)$_POST['salary_after'] : null;
    $notes = trim($_POST['notes'] ?? '');
    $stmt = $conn->prepare("INSERT INTO employment_history (employee_id, event_type, event_date, title, department_id, location_id, salary_before, salary_after, notes, created_by) VALUES (?,?,?,?,?,?,?,?,?,?)");
    $stmt->execute([$emp['id'], $event_type, $event_date, $title ?: null, $dept_id, $loc_id, $salary_before, $salary_after, $notes ?: null, (int)($_SESSION['user']['id'] ?? 0)]);
    $histId = (int)$conn->lastInsertId();
    $_SESSION['history_msg'] = 'History entry added.';
    audit_bridge_hr_ops(
        'history_added',
        'employment_history',
        $histId > 0 ? $histId : (int)$emp['id'],
        'Added employment history (' . $event_type . ')'
            . ($title !== '' ? (': ' . $title) : '')
            . ' for ' . ($emp['full_name'] ?? $emp['employee_code'])
            . ' on ' . $event_date,
        isset($emp['company_id']) ? (int)$emp['company_id'] : null,
        [
            'employee_id' => (int)$emp['id'],
            'event_type' => $event_type,
            'event_date' => $event_date,
            'title' => $title !== '' ? $title : null,
            'salary_before' => $salary_before,
            'salary_after' => $salary_after,
        ],
        'History #' . ($histId > 0 ? $histId : '?'),
        isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
    );
    header('Location: employee_view.php?id=' . urlencode($emp['id']) . '#tab-history');
    exit;
}
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['del_history']) && !$workerReadOnly) {
    csrf_verify();
    $delHistId = (int)$_POST['del_history'];
    $stmt = $conn->prepare("DELETE FROM employment_history WHERE id=? AND employee_id=?");
    $stmt->execute([$delHistId, $emp['id']]);
    $_SESSION['history_msg'] = 'History entry removed.';
    audit_bridge_hr_ops(
        'history_deleted',
        'employment_history',
        $delHistId,
        'Deleted employment history #' . $delHistId . ' for ' . ($emp['full_name'] ?? $emp['employee_code']),
        isset($emp['company_id']) ? (int)$emp['company_id'] : null,
        ['employee_id' => (int)$emp['id']],
        'History #' . $delHistId,
        isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
    );
    header('Location: employee_view.php?id=' . urlencode($emp['id']) . '#tab-history');
    exit;
}
$history_msg = $_SESSION['history_msg'] ?? '';
unset($_SESSION['history_msg']);


// Work Schedule
$schedule_msg = '';
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['save_schedule']) && !$workerReadOnly) {
    csrf_verify();
    // Each day comes from the card editor: duties as start/end time pairs, or Day off.
    // Stored the way schedules always were ("9:00 AM - 5:00 PM", duties joined by ", ").
    $dayValues = [];
    $schedErr = '';
    // Saved exactly as set here. The weekly off is not written into the schedule:
    // screens show it, payroll reads the schedule as saved.
    foreach (hr_schedule_day_columns() as $num => $col) {
        $day = substr($col, 0, -6);
        $in = $_POST['sched'][$day] ?? [];
        if (!empty($in['off'])) {
            $dayValues[$day] = 'Off';
            continue;
        }
        // Flexible: hours any time, stored as the plain number of hours.
        if (isset($in['flex'])) {
            $flexHours = hr_flex_hours($in['flex']);
            if ($flexHours === null) {
                $schedErr = ucfirst($day) . ': give the flexible hours, from 0.5 to 24.';
                break;
            }
            $dayValues[$day] = hr_flex_hours_label($flexHours);
            continue;
        }
        $pairs = [];
        $starts = (array)($in['start'] ?? []);
        $ends = (array)($in['end'] ?? []);
        foreach ($starts as $i => $st) {
            $st = substr(trim((string)$st), 0, 5);
            $en = substr(trim((string)($ends[$i] ?? '')), 0, 5);
            if ($st === '' && $en === '') {
                continue;
            }
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $st) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $en) || $st === $en) {
                $schedErr = ucfirst($day) . ': give each duty a start and an end time.';
                break 2;
            }
            $pairs[] = hr_schedule_time_label($st) . ' - ' . hr_schedule_time_label($en);
        }
        $dayValues[$day] = $pairs ? implode(', ', $pairs) : '';
    }
    if ($schedErr !== '') {
        $_SESSION['schedule_msg'] = $schedErr . ' Nothing was saved.';
        header('Location: employee_view.php?id=' . urlencode($emp['id']) . '#tab-schedule');
        exit;
    }
    $schedule_type = hr_schedule_type_for($dayValues);
    ['monday' => $monday, 'tuesday' => $tuesday, 'wednesday' => $wednesday, 'thursday' => $thursday,
     'friday' => $friday, 'saturday' => $saturday, 'sunday' => $sunday] = $dayValues;
    $effective_from = $_POST['effective_from'] ?: date('Y-m-d');
    $effective_to = $_POST['effective_to'] ?: null;
    $notes = trim($_POST['notes'] ?? '');
    $stmt = $conn->prepare("INSERT INTO employee_work_schedules (employee_id, schedule_type, monday_hours, tuesday_hours, wednesday_hours, thursday_hours, friday_hours, saturday_hours, sunday_hours, effective_from, effective_to, notes) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)");
    $stmt->execute([$emp['id'], $schedule_type, $monday ?: null, $tuesday ?: null, $wednesday ?: null, $thursday ?: null, $friday ?: null, $saturday ?: null, $sunday ?: null, $effective_from, $effective_to ?: null, $notes ?: null]);
    $schedId = (int)$conn->lastInsertId();
    $_SESSION['schedule_msg'] = 'Work schedule saved.';
    audit_bridge_hr_ops(
        'schedule_updated',
        'employee_work_schedules',
        $schedId > 0 ? $schedId : (int)$emp['id'],
        'Updated work schedule for ' . ($emp['full_name'] ?? $emp['employee_code'])
            . ' (' . $schedule_type . ', from ' . $effective_from . ')',
        isset($emp['company_id']) ? (int)$emp['company_id'] : null,
        [
            'employee_id' => (int)$emp['id'],
            'schedule_type' => $schedule_type,
            'effective_from' => $effective_from,
            'effective_to' => $effective_to,
        ],
        'Schedule #' . ($schedId > 0 ? $schedId : '?'),
        isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
    );
    header('Location: employee_view.php?id=' . urlencode($emp['id']) . '#tab-schedule');
    exit;
}
// Copy this employee's current schedule to other active employees from a date
// (Owner, Admin, HR). Each gets a new schedule row, so their old one stays as
// history. The schedule is copied as it is (the weekly off is not written in).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['copy_schedule']) && $canManageOpsPin) {
    csrf_verify();
    $back = 'Location: employee_view.php?id=' . urlencode($emp['id']) . '#tab-schedule';
    $src = $conn->prepare("SELECT * FROM employee_work_schedules WHERE employee_id = ? AND (effective_to IS NULL OR effective_to >= CURDATE()) ORDER BY effective_from DESC, id DESC LIMIT 1");
    $src->execute([(int)$emp['id']]);
    $src = $src->fetch(PDO::FETCH_ASSOC);
    $copyIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['copy_to'] ?? [])), static fn($i) => $i > 0 && $i !== (int)$emp['id'])));
    $copyFrom = (string)($_POST['copy_from'] ?? '');
    $copyDate = DateTime::createFromFormat('!Y-m-d', $copyFrom);
    if (!$copyDate || $copyDate->format('Y-m-d') !== $copyFrom) {
        $copyFrom = date('Y-m-d');
    }
    if (!$src) {
        $_SESSION['schedule_msg'] = 'This employee has no schedule to copy. Nothing was saved.';
        header($back);
        exit;
    }
    $targets = [];
    if ($copyIds) {
        $st = $conn->prepare("SELECT id, company_id, full_name, employee_code FROM employees WHERE status = 'active' AND id IN (" . implode(',', array_fill(0, count($copyIds), '?')) . ")");
        $st->execute($copyIds);
        $targets = $st->fetchAll(PDO::FETCH_ASSOC);
    }
    if (!$targets) {
        $_SESSION['schedule_msg'] = 'Pick at least one active employee. Nothing was saved.';
        header($back);
        exit;
    }
    $ins = $conn->prepare("INSERT INTO employee_work_schedules (employee_id, schedule_type, monday_hours, tuesday_hours, wednesday_hours, thursday_hours, friday_hours, saturday_hours, sunday_hours, effective_from, notes) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
    $copyNote = 'Copied from ' . ($emp['full_name'] ?? $emp['employee_code']);
    $saved = [];
    try {
        $conn->beginTransaction();
        foreach ($targets as $t) {
            $tCompany = $t['company_id'] !== null ? (int)$t['company_id'] : null;
            $vals = [];
            foreach (hr_schedule_day_columns() as $col) {
                $vals[] = $src[$col] ?? null;
            }
            $ins->execute(array_merge([(int)$t['id'], $src['schedule_type'] ?: 'regular'], $vals, [$copyFrom, $copyNote]));
            $saved[] = [$t, (int)$conn->lastInsertId(), $tCompany];
        }
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        error_log('copy_schedule: ' . $e->getMessage());
        $_SESSION['schedule_msg'] = 'The schedule could not be copied. Nothing was saved.';
        header($back);
        exit;
    }
    foreach ($saved as [$t, $schedId, $tCompany]) {
        audit_bridge_hr_ops(
            'schedule_updated',
            'employee_work_schedules',
            $schedId,
            'Work schedule for ' . ($t['full_name'] ?: $t['employee_code']) . ' copied from ' . ($emp['full_name'] ?? $emp['employee_code']) . ' (from ' . $copyFrom . ')',
            $tCompany,
            ['employee_id' => (int)$t['id'], 'copied_from_employee_id' => (int)$emp['id'], 'source_schedule_id' => (int)$src['id'], 'effective_from' => $copyFrom],
            'Schedule #' . $schedId,
            isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
        );
    }
    $_SESSION['schedule_msg'] = 'Schedule applied to ' . count($saved) . ' employee' . (count($saved) === 1 ? '' : 's') . ' from ' . date('j M Y', strtotime($copyFrom)) . '.';
    header($back);
    exit;
}
// Shift templates for the schedule editor (Owner, Admin, HR). Saved from inside
// the editor, so the answer is JSON: the new list, or an error.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['shift_template_save']) || isset($_POST['shift_template_delete'])) && $canManageOpsPin) {
    csrf_verify();
    header('Content-Type: application/json');
    $tplId = (int)($_POST['template_id'] ?? 0);
    $tplOut = ['ok' => false];
    if (isset($_POST['shift_template_delete'])) {
        $tplOld = hr_shift_templates($conn)[$tplId] ?? null;
        if ($tplOld && hr_shift_template_delete($conn, $tplId)) {
            $tplOut['ok'] = true;
            audit_bridge_hr_ops('shift_template_deleted', 'settings', $tplId, 'Deleted shift "' . $tplOld['name'] . '"', null,
                ['template_id' => $tplId, 'name' => $tplOld['name']], 'Shift ' . $tplOld['name'],
                isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null);
        } else {
            $tplOut['error'] = 'That shift no longer exists.';
        }
    } else {
        $tplCheck = hr_shift_template_validate($_POST['name'] ?? '', $_POST['start'] ?? [], $_POST['end'] ?? [], $_POST['flex'] ?? null);
        if (is_string($tplCheck)) {
            $tplOut['error'] = $tplCheck;
        } else {
            [$tplName, $tplDuties, $tplFlex] = $tplCheck;
            $tplSaved = hr_shift_template_save($conn, $tplId > 0 ? $tplId : null, $tplName, $tplDuties, $tplFlex);
            if (is_string($tplSaved)) {
                $tplOut['error'] = $tplSaved;
            } else {
                $tplOut['ok'] = true;
                $tplOut['id'] = $tplSaved;
                audit_bridge_hr_ops('shift_template_saved', 'settings', $tplSaved,
                    ($tplId > 0 ? 'Changed' : 'Added') . ' shift "' . $tplName . '" (' . ($tplFlex ? 'flexible, ' . hr_flex_hours_label($tplFlex) . ' h' : hr_shift_template_label(['duties' => $tplDuties])) . ')', null,
                    ['template_id' => $tplSaved, 'name' => $tplName, 'duties' => $tplDuties, 'flex' => $tplFlex], 'Shift ' . $tplName,
                    isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null);
            }
        }
    }
    $tplOut['templates'] = hr_shift_templates_for_js($conn);
    echo json_encode($tplOut);
    exit;
}
$schedule_msg = $_SESSION['schedule_msg'] ?? '';
unset($_SESSION['schedule_msg']);

// Weekly off: this employee's own day, or back to the company's (Owner, Admin, HR).
// The schedule counts it as Off (hr_schedule_helper.php), so payroll follows it too.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_weekly_off']) && $canManageOpsPin) {
    csrf_verify();
    $woRaw = trim((string)($_POST['weekly_off'] ?? ''));
    $woDay = $woRaw === '' ? null : hr_weekly_off_valid_day($woRaw);
    if ($woRaw !== '' && $woDay === null) {
        $_SESSION['schedule_msg'] = 'Pick a day for the weekly off.';
    } else {
        $woNames = hr_weekly_off_day_names();
        $woCompany = isset($emp['company_id']) ? (int)$emp['company_id'] : null;
        $woBefore = hr_weekly_off_override($conn, (int)$emp['id']);
        hr_weekly_off_save_employee($conn, (int)$emp['id'], $woDay);
        $woNow = hr_weekly_off_for_employee($conn, (int)$emp['id'], $woCompany);
        $woUid = isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null;
        audit_bridge_hr_ops('weekly_off_updated', 'employees', (int)$emp['id'],
            'Weekly off for ' . ($emp['full_name'] ?? $emp['employee_code']) . ': '
                . ($woDay === null ? 'company default (' . $woNames[$woNow] . ')' : $woNames[$woDay])
                . ' (was ' . ($woBefore === null ? 'company default' : $woNames[$woBefore]) . ')',
            $woCompany, ['employee_id' => (int)$emp['id'], 'before' => $woBefore, 'after' => $woDay],
            'Employee #' . (int)$emp['id'], $woUid);
        $_SESSION['schedule_msg'] = 'Weekly off saved: ' . $woNames[$woNow] . ($woDay === null ? ' (company default)' : '') . ', from today.';
    }
    header('Location: employee_view.php?id=' . urlencode($employee_id) . '#tab-schedule');
    exit;
}
$woCompanyDay = hr_weekly_off_company($conn, isset($emp['company_id']) ? (int)$emp['company_id'] : null);
$woOwnDay = hr_weekly_off_override($conn, (int)$emp['id']);
$woDay = $woOwnDay ?? $woCompanyDay;
$woDayNames = hr_weekly_off_day_names();


/* ------------------------------------
   Fetch data for new profile features
------------------------------------- */

// Date range for Overview tab - support custom date ranges
$overviewDateRange = $_GET['overview_range'] ?? 'current_month';
$currentMonthStart = date('Y-m-01');
$currentMonthEnd = date('Y-m-t');
$lastMonthStart = date('Y-m-01', strtotime('first day of last month'));
$lastMonthEnd = date('Y-m-t', strtotime('last day of last month'));

// Determine date range based on selection
$hoursDateStart = $currentMonthStart;
$hoursDateEnd = $currentMonthEnd;
$hoursDateLabel = date('M Y');

switch ($overviewDateRange) {
    case 'last_month':
        $hoursDateStart = $lastMonthStart;
        $hoursDateEnd = $lastMonthEnd;
        $hoursDateLabel = date('M Y', strtotime('first day of last month'));
        break;
    case 'current_month':
    default:
        $hoursDateStart = $currentMonthStart;
        $hoursDateEnd = $currentMonthEnd;
        $hoursDateLabel = date('M Y');
        break;
}

$currentYear = (int)date('Y');

// Hours worked this month (from performance data)
// Use the same worker matching logic as Performance tab to ensure consistency
$hoursThisMonth = 0.0;
$workerCandidatesForHours = [];
if (!empty($emp['employee_code'])) $workerCandidatesForHours[] = ['field' => 'emp_num',     'value' => $emp['employee_code']];
if (!empty($emp['nickname']))      $workerCandidatesForHours[] = ['field' => 'nickname',    'value' => $emp['nickname']];
if (!empty($emp['full_name']))     $workerCandidatesForHours[] = ['field' => 'worker_name', 'value' => $emp['full_name']];

$workerIdForHours = null;
$dailyCapForHours = 8.0; // Default to 8 hours if no cap set
foreach ($workerCandidatesForHours as $candidate) {
    $stmt = $conn->prepare("
        SELECT id, daily_cap_hours
        FROM workers
        WHERE {$candidate['field']} = ?
        LIMIT 1
    ");
    $stmt->execute([$candidate['value']]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $workerIdForHours = (int)$row['id'];
        $dailyCapForHours = isset($row['daily_cap_hours']) && $row['daily_cap_hours'] !== null 
            ? (float)$row['daily_cap_hours'] 
            : 8.0;
        break;
    }
}

if ($workerIdForHours) {
    // Calculate hours with daily cap (exclude overtime)
    // Group by day, sum hours per day, cap at daily_cap_hours (or 8), then sum capped values
    $hoursStmt = $conn->prepare("
        SELECT ROUND(SUM(LEAST(day_hours, ?)), 2)
        FROM (
            SELECT COALESCE(mo.service_date, mo.date) AS work_date,
                   SUM(COALESCE(mo.net_hours, CASE WHEN owc.cnt>0 THEN mo.hours/owc.cnt ELSE mo.hours END)) AS day_hours
            FROM order_workers ow
            JOIN make_order mo ON mo.id = ow.order_id
            JOIN (SELECT order_id, COUNT(*) cnt FROM order_workers GROUP BY order_id) owc ON owc.order_id = mo.id
            WHERE ow.worker_id = ?
              AND mo.status IN ('confirmed','completed')
              AND COALESCE(mo.service_date, mo.date) BETWEEN ? AND ?
            GROUP BY COALESCE(mo.service_date, mo.date)
        ) AS daily_totals
    ");
    $hoursStmt->execute([
        $dailyCapForHours,
        $workerIdForHours,
        $hoursDateStart,
        $hoursDateEnd
    ]);
    $hoursThisMonth = (float)$hoursStmt->fetchColumn();
    
    // Calculate previous period hours for trend comparison
    $previousPeriodStart = date('Y-m-01', strtotime($hoursDateStart . ' -1 month'));
    $previousPeriodEnd = date('Y-m-t', strtotime($hoursDateStart . ' -1 month'));
    $hoursPrevStmt = $conn->prepare("
        SELECT ROUND(SUM(LEAST(day_hours, ?)), 2)
        FROM (
            SELECT COALESCE(mo.service_date, mo.date) AS work_date,
                   SUM(COALESCE(mo.net_hours, CASE WHEN owc.cnt>0 THEN mo.hours/owc.cnt ELSE mo.hours END)) AS day_hours
            FROM order_workers ow
            JOIN make_order mo ON mo.id = ow.order_id
            JOIN (SELECT order_id, COUNT(*) cnt FROM order_workers GROUP BY order_id) owc ON owc.order_id = mo.id
            WHERE ow.worker_id = ?
              AND mo.status IN ('confirmed','completed')
              AND COALESCE(mo.service_date, mo.date) BETWEEN ? AND ?
            GROUP BY COALESCE(mo.service_date, mo.date)
        ) AS daily_totals
    ");
    $hoursPrevStmt->execute([
        $dailyCapForHours,
        $workerIdForHours,
        $previousPeriodStart,
        $previousPeriodEnd
    ]);
    $hoursPreviousPeriod = (float)$hoursPrevStmt->fetchColumn();
    
    // Calculate trend
    $hoursTrend = 0;
    $hoursTrendDirection = '';
    $hoursTrendClass = '';
    if ($hoursPreviousPeriod > 0) {
        $hoursTrend = (($hoursThisMonth - $hoursPreviousPeriod) / $hoursPreviousPeriod) * 100;
        if ($hoursTrend > 0) {
            $hoursTrendDirection = '↑';
            $hoursTrendClass = 'text-success';
        } elseif ($hoursTrend < 0) {
            $hoursTrendDirection = '↓';
            $hoursTrendClass = 'text-danger';
        } else {
            $hoursTrendDirection = '→';
            $hoursTrendClass = 'text-muted';
        }
    }
} else {
    $hoursPreviousPeriod = 0;
    $hoursTrend = 0;
    $hoursTrendDirection = '';
    $hoursTrendClass = '';
}

// Pending requests count (Fixed SQL injection)
$pendingLeaveStmt = $conn->prepare("
  SELECT COUNT(*) FROM leave_requests 
  WHERE employee_id = ? AND status = 'pending'
");
$pendingLeaveStmt->execute([$emp['id']]);
$pendingLeaveRequests = (int)$pendingLeaveStmt->fetchColumn();

$pendingCashAdvanceStmt = $conn->prepare("
  SELECT COUNT(*) FROM cash_advances 
  WHERE employee_id = ? AND request_status = 'pending'
");
$pendingCashAdvanceStmt->execute([$emp['id']]);
$pendingCashAdvanceRequests = (int)$pendingCashAdvanceStmt->fetchColumn();

// Document expiries (next 30 days) - Fixed SQL injection
$expiringDocsStmt = $conn->prepare("
  SELECT COUNT(*) FROM employee_documents 
  WHERE employee_id = ? 
    AND expires_at IS NOT NULL 
    AND expires_at != '0000-00-00'
    AND expires_at BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)
");
$expiringDocsStmt->execute([$emp['id']]);
$expiringDocsCount = (int)$expiringDocsStmt->fetchColumn();

// Attendance streak (consecutive days present, counting backwards from today)
$attendanceStreak = 0;
$bestAttendanceStreak = 0;
$streakStmt = $conn->prepare("
  SELECT work_date, status 
  FROM attendance 
  WHERE employee_id = ? 
    AND status = 'approved' 
    AND work_date <= CURDATE()
  ORDER BY work_date DESC
  LIMIT 365
");
$streakStmt->execute([$emp['id']]);
$attendanceRecords = $streakStmt->fetchAll(PDO::FETCH_ASSOC);

if (!empty($attendanceRecords)) {
  $today = new DateTime('today');
  $consecutiveDays = 0;
  $checkDate = clone $today;
  $bestStreak = 0;
  $currentStreak = 0;
  
  // Calculate current streak
  foreach ($attendanceRecords as $record) {
    $recordDate = new DateTime($record['work_date']);
    if ($recordDate->format('Y-m-d') === $checkDate->format('Y-m-d')) {
      $consecutiveDays++;
      $currentStreak++;
      $checkDate->modify('-1 day');
    } else {
      // If there's a gap, check if this is the best streak
      if ($currentStreak > $bestStreak) {
        $bestStreak = $currentStreak;
      }
      $currentStreak = 0;
      // Continue checking for best streak
      $checkDate = clone $recordDate;
      if ($recordDate->format('Y-m-d') === $checkDate->format('Y-m-d')) {
        $currentStreak = 1;
        $checkDate->modify('-1 day');
      }
    }
  }
  // Check final streak
  if ($currentStreak > $bestStreak) {
    $bestStreak = $currentStreak;
  }
  $attendanceStreak = $consecutiveDays;
  $bestAttendanceStreak = $bestStreak;
}

// Emergency Contacts (needed for profile completion)
$emergencyContacts = [];
try {
    $emergencyContactsStmt = $conn->prepare("
      SELECT * FROM emergency_contacts 
      WHERE employee_id = ? 
      ORDER BY priority ASC, name ASC
    ");
    $emergencyContactsStmt->execute([$emp['id']]);
    $emergencyContacts = $emergencyContactsStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $emergencyContacts = [];
}

// Profile completion calculation
$profileFields = [
    'full_name' => !empty($emp['full_name']),
    'employee_code' => !empty($emp['employee_code']),
    'email' => !empty($emp['email']),
    'phone' => !empty($emp['phone']),
    'address' => !empty($emp['address']),
    'position_title' => !empty($emp['position_title']),
    'department_id' => !empty($emp['department_id']),
    'location_id' => !empty($emp['location_id']),
    'date_joined' => !empty($emp['date_joined']),
    'emergency_contacts' => count($emergencyContacts) > 0,
    'documents' => $expiringDocsCount >= 0, // At least checked
];
$profileCompleted = count(array_filter($profileFields));
$profileTotal = count($profileFields);
$profileCompletionPercent = $profileTotal > 0 ? round(($profileCompleted / $profileTotal) * 100) : 0;

// Upcoming events
$upcomingEvents = [];
$today = new DateTime('today');
$next30Days = clone $today;
$next30Days->modify('+30 days');

// Check for document expirations
$expiringDocsStmt = $conn->prepare("
  SELECT doc_type, expires_at, DATEDIFF(expires_at, CURDATE()) AS days_until
  FROM employee_documents 
  WHERE employee_id = ? 
    AND expires_at IS NOT NULL 
    AND expires_at != '0000-00-00'
    AND expires_at BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)
  ORDER BY expires_at ASC
  LIMIT 5
");
$expiringDocsStmt->execute([$emp['id']]);
$expiringDocs = $expiringDocsStmt->fetchAll(PDO::FETCH_ASSOC);
foreach ($expiringDocs as $doc) {
    $upcomingEvents[] = [
        'type' => 'document_expiry',
        'title' => $doc['doc_type'] . ' expires',
        'date' => $doc['expires_at'],
        'days' => (int)$doc['days_until'],
        'icon' => 'bi-file-earmark-text',
        'color' => $doc['days_until'] <= 7 ? 'danger' : 'warning'
    ];
}

// Check for birthday (if date_of_birth exists)
if (!empty($emp['date_of_birth'])) {
    $birthDate = new DateTime($emp['date_of_birth']);
    $thisYearBirthday = new DateTime(date('Y') . '-' . $birthDate->format('m-d'));
    if ($thisYearBirthday < $today) {
        $thisYearBirthday->modify('+1 year');
    }
    $daysUntilBirthday = $today->diff($thisYearBirthday)->days;
    if ($daysUntilBirthday <= 30) {
        $age = (int)$today->diff($birthDate)->y;
        if ($thisYearBirthday->format('Y-m-d') === $today->format('Y-m-d')) {
            $age++; // Today is their birthday, so they're turning this age
        }
        $upcomingEvents[] = [
            'type' => 'birthday',
            'title' => 'Birthday' . ($daysUntilBirthday === 0 ? ' (Today!)' : ''),
            'date' => $thisYearBirthday->format('Y-m-d'),
            'days' => $daysUntilBirthday,
            'icon' => 'bi-balloon-fill',
            'color' => $daysUntilBirthday === 0 ? 'success' : 'primary'
        ];
    }
}

// Check for employment anniversary (if date_joined exists)
if (!empty($emp['date_joined'])) {
    $joinedDate = new DateTime($emp['date_joined']);
    $thisYearAnniversary = new DateTime(date('Y') . '-' . $joinedDate->format('m-d'));
    if ($thisYearAnniversary < $today) {
        $thisYearAnniversary->modify('+1 year');
    }
    $daysUntilAnniversary = $today->diff($thisYearAnniversary)->days;
    if ($daysUntilAnniversary <= 30) {
        $yearsOfService = (int)$today->diff($joinedDate)->y;
        $upcomingEvents[] = [
            'type' => 'anniversary',
            'title' => ($yearsOfService + 1) . ' Year' . ($yearsOfService + 1 > 1 ? 's' : '') . ' Service Anniversary',
            'date' => $thisYearAnniversary->format('Y-m-d'),
            'days' => $daysUntilAnniversary,
            'icon' => 'bi-calendar-heart',
            'color' => 'info'
        ];
    }
}

// Check for upcoming approved leave requests
$upcomingLeaveStmt = $conn->prepare("
  SELECT lr.date_from, lr.date_to, lr.days, lt.name AS leave_type_name
  FROM leave_requests lr
  JOIN leave_types lt ON lt.id = lr.leave_type_id
  WHERE lr.employee_id = ?
    AND lr.status = 'approved'
    AND (
      (lr.date_from BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY))
      OR (lr.date_to BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY))
      OR (lr.date_from <= CURDATE() AND lr.date_to >= CURDATE())
    )
  ORDER BY lr.date_from ASC
  LIMIT 5
");
$upcomingLeaveStmt->execute([$emp['id']]);
$upcomingLeaves = $upcomingLeaveStmt->fetchAll(PDO::FETCH_ASSOC);
foreach ($upcomingLeaves as $leave) {
    $leaveStart = new DateTime($leave['date_from']);
    $leaveEnd = new DateTime($leave['date_to']);
    
    // Skip if leave has already ended
    if ($leaveEnd < $today) {
        continue;
    }
    
    $daysUntilLeave = $today->diff($leaveStart)->days;
    
    // If leave has already started, show days until it ends
    if ($leaveStart <= $today) {
        $daysUntilLeave = $today->diff($leaveEnd)->days;
        $title = $leave['leave_type_name'] . ' Leave (Ongoing)';
        $eventDate = $leaveEnd->format('Y-m-d');
    } else {
        $title = $leave['leave_type_name'] . ' Leave';
        $eventDate = $leaveStart->format('Y-m-d');
    }
    
    // Only add if within 30 days (or currently ongoing)
    if ($daysUntilLeave <= 30 || $leaveStart <= $today) {
        $upcomingEvents[] = [
            'type' => 'leave',
            'title' => $title,
            'date' => $eventDate,
            'days' => $daysUntilLeave,
            'icon' => 'bi-calendar-event',
            'color' => $leaveStart <= $today ? 'info' : 'primary',
            'date_from' => $leave['date_from'],
            'date_to' => $leave['date_to'],
            'days_count' => (int)$leave['days']
        ];
    }
}

// Sort events by days until (closest first)
usort($upcomingEvents, function($a, $b) {
    return $a['days'] <=> $b['days'];
});

// Emergency Contacts (already fetched above for profile completion)

// Internal Notes (HR only)
$employeeNotes = [];
if (!$workerReadOnly) {
  $notesStmt = $conn->prepare("
    SELECT n.*, u.fullname AS created_by_name, u.username AS created_by_username
    FROM employee_notes n
    LEFT JOIN `user` u ON u.id = n.created_by
    WHERE n.employee_id = ?
    ORDER BY n.created_at DESC
  ");
  $notesStmt->execute([$emp['id']]);
  $employeeNotes = $notesStmt->fetchAll(PDO::FETCH_ASSOC);
}


// Employment History
$employmentHistory = $conn->prepare("
  SELECT h.*, d.name AS dept_name, l.name AS loc_name, u.fullname AS created_by_name
  FROM employment_history h
  LEFT JOIN departments d ON d.id = h.department_id
  LEFT JOIN locations l ON l.id = h.location_id
  LEFT JOIN `user` u ON u.id = h.created_by
  WHERE h.employee_id = ?
  ORDER BY h.event_date DESC, h.created_at DESC
");
$employmentHistory->execute([$emp['id']]);
$employmentHistory = $employmentHistory->fetchAll(PDO::FETCH_ASSOC);


// Work Schedule
$workSchedule = $conn->prepare("
  SELECT * FROM employee_work_schedules 
  WHERE employee_id = ? 
    AND (effective_to IS NULL OR effective_to >= CURDATE())
  ORDER BY effective_from DESC, id DESC
  LIMIT 1
");
$workSchedule->execute([$emp['id']]);
$workSchedule = $workSchedule->fetch(PDO::FETCH_ASSOC);


// Activity Log - combine employee_activity_log and relevant audit_log entries
$activityLog = [];
try {
  // Get from employee_activity_log
  $activityLogStmt = $conn->prepare("
    SELECT a.*, u.fullname AS performed_by_name, u.username AS performed_by_username,
           'employee_activity' AS source
    FROM employee_activity_log a
    LEFT JOIN `user` u ON u.id = a.performed_by
    WHERE a.employee_id = ?
    ORDER BY a.created_at DESC
    LIMIT 100
  ");
  $activityLogStmt->execute([$emp['id']]);
  $employeeActivities = $activityLogStmt->fetchAll(PDO::FETCH_ASSOC);
  
  // Get relevant audit_log entries for this employee (login/logout, profile changes)
  // First, get user_id if employee has a linked user account
  $userId = null;
  if (!empty($emp['user_id'])) {
    $userId = (int)$emp['user_id'];
  }
  
  $auditActivities = [];
  if ($userId) {
    $auditStmt = $conn->prepare("
      SELECT 
        action AS action_type,
        summary AS action_description,
        NULL AS changed_field,
        NULL AS old_value,
        NULL AS new_value,
        user_id AS performed_by,
        user_name AS performed_by_name,
        user_name AS performed_by_username,
        created_at,
        'audit_log' AS source
      FROM audit_log
      WHERE user_id = ? 
        AND action IN ('login', 'logout', 'login_redirect')
        AND object_type = 'auth'
      ORDER BY created_at DESC
      LIMIT 20
    ");
    $auditStmt->execute([$userId]);
    $auditActivities = $auditStmt->fetchAll(PDO::FETCH_ASSOC);
  }
  
  // Merge and sort by date
  $activityLog = array_merge($employeeActivities, $auditActivities);
  usort($activityLog, function($a, $b) {
    return strtotime($b['created_at']) - strtotime($a['created_at']);
  });
  $activityLog = array_slice($activityLog, 0, 100);
  
} catch (Exception $e) {
  // Table might not exist yet, that's okay
  $activityLog = [];
}

// Reporting Manager
$reportingManager = null;
if (!empty($emp['reporting_manager_id'])) {
  $mgrStmt = $conn->prepare("SELECT id, full_name, employee_code, email, phone FROM employees WHERE id = ?");
  $mgrStmt->execute([$emp['reporting_manager_id']]);
  $reportingManager = $mgrStmt->fetch(PDO::FETCH_ASSOC);
}


// Performance Reviews History (if table exists)
$performanceReviews = [];
try {
  $prStmt = $conn->prepare("
    SELECT pr.*, u.fullname AS reviewed_by_name
    FROM performance_reviews pr
    LEFT JOIN `user` u ON u.id = pr.reviewed_by
    WHERE pr.employee_id = ?
    ORDER BY pr.review_date DESC
  ");
  $prStmt->execute([$emp['id']]);
  $performanceReviews = $prStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
  // Table might not exist yet, that's okay
  $performanceReviews = [];
}

/* ---------------- Assets (actions + data) ---------------- */
$asset_msg = '';
$asset_err = '';
// Bills tab and the asset status / monthly-bill fields need migrations/hr_employee_bills.sql.
$billsReady = hr_bills_ready($conn);

if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['add_asset'])) {
    csrf_verify();
  $item_name = trim($_POST['item_name'] ?? '');
  $serial_no = trim($_POST['serial_no'] ?? '');
  $issue_date= $_POST['issue_date'] ?: date('Y-m-d');
  $return_due= $_POST['return_due'] ?: null;
  $notes     = trim($_POST['notes'] ?? '');
  $assetStatus = ($billsReady && ($_POST['asset_status'] ?? '') === 'suspended') ? 'suspended' : 'issued';
  $hasBill   = $billsReady && !empty($_POST['has_bill']);
  $billApproved = $hasBill ? round((float)($_POST['bill_approved'] ?? 0), 2) : null;
  $billFrequency = hr_bills_frequency((string)($_POST['bill_frequency'] ?? 'monthly'));
  if ($hasBill && $billApproved < 0) {
    $asset_err = 'The approved amount cannot be negative.';
  } elseif ($item_name !== '') {
    if ($billsReady) {
      $stmt = $conn->prepare("INSERT INTO employee_assets
        (employee_id,item_name,serial_no,issue_date,return_due,status,has_bill,bill_approved,bill_frequency,notes,created_by)
        VALUES (?,?,?,?,?,?,?,?,?,?,?)");
      $stmt->execute([$emp['id'],$item_name,$serial_no,$issue_date,$return_due,$assetStatus,$hasBill ? 1 : 0,$billApproved,$billFrequency,$notes,($_SESSION['user']['id'] ?? null)]);
    } else {
      $stmt = $conn->prepare("INSERT INTO employee_assets
        (employee_id,item_name,serial_no,issue_date,return_due,status,notes,created_by)
        VALUES (?,?,?,?,?,'issued',?,?)");
      $stmt->execute([$emp['id'],$item_name,$serial_no,$issue_date,$return_due,$notes,($_SESSION['user']['id'] ?? null)]);
    }
    $assetId = (int)$conn->lastInsertId();
    $asset_msg = 'Asset issued' . ($hasBill ? ' — bill approved at ' . number_format((float)$billApproved, 2) . ' ' . hr_bills_per($billFrequency) : '') . '.';
    audit_bridge_hr_ops(
      'asset_issued',
      'employee_assets',
      $assetId > 0 ? $assetId : (int)$emp['id'],
      'Issued asset ' . $item_name . ' to ' . ($emp['full_name'] ?? $emp['employee_code']),
      isset($emp['company_id']) ? (int)$emp['company_id'] : null,
      [
        'employee_id' => (int)$emp['id'],
        'item_name' => $item_name,
        'serial_no' => $serial_no !== '' ? $serial_no : null,
        'issue_date' => $issue_date,
        'status' => $assetStatus,
        'has_bill' => $hasBill,
        'bill_approved' => $billApproved,
        'bill_frequency' => $hasBill ? $billFrequency : null,
      ],
      'Asset #' . ($assetId > 0 ? $assetId : '?'),
      isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
    );
  }
}

// EDIT asset: name, serial, dates, status, monthly bill. Bills already entered keep the approved amount they were saved with.
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['edit_asset']) && $billsReady && $canManageLoans) {
    csrf_verify();
  $id = (int)$_POST['edit_asset'];
  $prevAsset = $conn->prepare("SELECT * FROM employee_assets WHERE id=? AND employee_id=? LIMIT 1");
  $prevAsset->execute([$id, $emp['id']]);
  $prevAssetRow = $prevAsset->fetch(PDO::FETCH_ASSOC);
  $item_name = trim($_POST['item_name'] ?? '');
  $newStatus = (string)($_POST['asset_status'] ?? '');
  $hasBill   = !empty($_POST['has_bill']);
  $billApproved = $hasBill ? round((float)($_POST['bill_approved'] ?? 0), 2) : null;
  $billFrequency = hr_bills_frequency((string)($_POST['bill_frequency'] ?? 'monthly'));
  if (!$prevAssetRow) {
    $asset_err = 'That asset was not found.';
  } elseif ($item_name === '') {
    $asset_err = 'Item name is required.';
  } elseif (!in_array($newStatus, ['issued', 'suspended', 'returned', 'lost'], true)) {
    $asset_err = 'Choose a status.';
  } elseif ($hasBill && $billApproved < 0) {
    $asset_err = 'The approved amount cannot be negative.';
  } else {
    $returnDate = ($_POST['return_date'] ?? '') !== '' ? $_POST['return_date'] : null;
    if ($newStatus === 'returned' && !$returnDate) {
      $returnDate = date('Y-m-d');
    }
    $conn->prepare("UPDATE employee_assets
      SET item_name=?, serial_no=?, issue_date=?, return_due=?, return_date=?, status=?, has_bill=?, bill_approved=?, bill_frequency=?, notes=?
      WHERE id=? AND employee_id=?")
      ->execute([
        $item_name, trim($_POST['serial_no'] ?? ''), ($_POST['issue_date'] ?? '') ?: $prevAssetRow['issue_date'],
        ($_POST['return_due'] ?? '') ?: null, $returnDate, $newStatus, $hasBill ? 1 : 0, $billApproved, $billFrequency,
        trim($_POST['notes'] ?? ''), $id, $emp['id'],
      ]);
    $asset_msg = 'Asset updated.';
    audit_bridge_hr_ops(
      'asset_updated',
      'employee_assets',
      $id,
      'Updated asset ' . $item_name . ' for ' . ($emp['full_name'] ?? $emp['employee_code'])
        . ' — ' . hr_asset_status_label($newStatus)
        . ($hasBill ? ', bill approved ' . number_format((float)$billApproved, 2) . ' ' . hr_bills_per($billFrequency) : ''),
      isset($emp['company_id']) ? (int)$emp['company_id'] : null,
      [
        'employee_id' => (int)$emp['id'],
        'from' => ['status' => $prevAssetRow['status'], 'has_bill' => (int)($prevAssetRow['has_bill'] ?? 0), 'bill_approved' => $prevAssetRow['bill_approved'] ?? null, 'bill_frequency' => $prevAssetRow['bill_frequency'] ?? null],
        'to' => ['status' => $newStatus, 'has_bill' => $hasBill ? 1 : 0, 'bill_approved' => $billApproved, 'bill_frequency' => $billFrequency],
      ],
      'Asset #' . $id,
      isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
    );
  }
}

if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['return_asset'])) {
    csrf_verify();
  $id = (int)$_POST['return_asset'];
  $ret = $_POST['return_date'] ?: date('Y-m-d');
  $prevAsset = $conn->prepare("SELECT item_name FROM employee_assets WHERE id=? AND employee_id=? LIMIT 1");
  $prevAsset->execute([$id, $emp['id']]);
  $assetName = (string)($prevAsset->fetchColumn() ?: '');
  $stmt = $conn->prepare("UPDATE employee_assets SET status='returned', return_date=? WHERE id=? AND employee_id=?");
  $stmt->execute([$ret,$id,$emp['id']]);
  $asset_msg = 'Asset returned.';
  audit_bridge_hr_ops(
    'asset_returned',
    'employee_assets',
    $id,
    'Returned asset' . ($assetName !== '' ? (' ' . $assetName) : '')
      . ' for ' . ($emp['full_name'] ?? $emp['employee_code'])
      . ' on ' . $ret,
    isset($emp['company_id']) ? (int)$emp['company_id'] : null,
    ['employee_id' => (int)$emp['id'], 'item_name' => $assetName !== '' ? $assetName : null, 'return_date' => $ret],
    'Asset #' . $id,
    isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
  );
}

if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['lost_asset'])) {
    csrf_verify();
  $id = (int)$_POST['lost_asset'];
  $prevAsset = $conn->prepare("SELECT item_name FROM employee_assets WHERE id=? AND employee_id=? LIMIT 1");
  $prevAsset->execute([$id, $emp['id']]);
  $assetName = (string)($prevAsset->fetchColumn() ?: '');
  $stmt = $conn->prepare("UPDATE employee_assets SET status='lost' WHERE id=? AND employee_id=?");
  $stmt->execute([$id,$emp['id']]);
  $asset_msg = 'Asset marked lost.';
  audit_bridge_hr_ops(
    'asset_lost',
    'employee_assets',
    $id,
    'Marked asset lost' . ($assetName !== '' ? (' ' . $assetName) : '')
      . ' for ' . ($emp['full_name'] ?? $emp['employee_code']),
    isset($emp['company_id']) ? (int)$emp['company_id'] : null,
    ['employee_id' => (int)$emp['id'], 'item_name' => $assetName !== '' ? $assetName : null],
    'Asset #' . $id,
    isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
  );
}

if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['del_asset'])) {
    csrf_verify();
  $id = (int)$_POST['del_asset'];
  $prevAsset = $conn->prepare("SELECT item_name FROM employee_assets WHERE id=? AND employee_id=? LIMIT 1");
  $prevAsset->execute([$id, $emp['id']]);
  $assetName = (string)($prevAsset->fetchColumn() ?: '');
  $stmt = $conn->prepare("DELETE FROM employee_assets WHERE id=? AND employee_id=?");
  $stmt->execute([$id,$emp['id']]);
  $asset_msg = 'Asset entry deleted.';
  audit_bridge_hr_ops(
    'asset_deleted',
    'employee_assets',
    $id,
    'Deleted asset' . ($assetName !== '' ? (' ' . $assetName) : '')
      . ' for ' . ($emp['full_name'] ?? $emp['employee_code']),
    isset($emp['company_id']) ? (int)$emp['company_id'] : null,
    ['employee_id' => (int)$emp['id'], 'item_name' => $assetName !== '' ? $assetName : null],
    'Asset #' . $id,
    isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
  );
}

$assetRows = $conn->prepare("
  SELECT * FROM employee_assets
  WHERE employee_id=?
  ORDER BY issue_date DESC, id DESC
");
$assetRows->execute([$emp['id']]);
$assetRows = $assetRows->fetchAll(PDO::FETCH_ASSOC);

$assetIssuedCount = (int)$conn->query("
  SELECT COUNT(*) FROM employee_assets WHERE employee_id={$emp['id']} AND status='issued'
")->fetchColumn();

/* ---------------- Bills (actions + data) — hr/includes/hr_employee_bills.php ---------------- */
$bill_msg = $_SESSION['bill_msg'] ?? '';
$bill_err = $_SESSION['bill_err'] ?? '';
unset($_SESSION['bill_msg'], $_SESSION['bill_err']);

if ($billsReady && $_SERVER['REQUEST_METHOD'] === 'POST' && $canManageLoans && (
    isset($_POST['add_bill']) || isset($_POST['edit_bill']) || isset($_POST['del_bill']) || isset($_POST['approve_bill'])
    || isset($_POST['add_bill_item']) || isset($_POST['edit_bill_item']) || isset($_POST['del_bill_item'])
)) {
  csrf_verify();
  $billUid = isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null;
  $billCompany = isset($emp['company_id']) ? (int)$emp['company_id'] : null;
  $billEmpLabel = (string)($emp['full_name'] ?? $emp['employee_code']);
  $result = ['ok' => false, 'message' => 'Nothing was changed.'];

  // Logged only when something was stored: an actual within the approved amount keeps nothing.
  $logBill = static function (array $r) use ($emp, $billEmpLabel, $billCompany, $billUid): void {
    if (!empty($r['bill_id'])) {
      audit_bridge_hr_ops('bill_created', 'employee_bills', (int)$r['bill_id'], $r['message'] . ' (' . $billEmpLabel . ')', $billCompany,
        ['employee_id' => (int)$emp['id'], 'spend' => (float)($_POST['bill_amount'] ?? 0), 'excess' => $r['excess'], 'deduction_id' => $r['deduction_id']],
        'Bill #' . (int)$r['bill_id'], $billUid);
    }
  };

  if (isset($_POST['add_bill'])) {
    $result = hr_bills_create($conn, (int)$emp['id'], (string)($_POST['bill_item'] ?? ''), (string)($_POST['period'] ?? ''),
      $_POST['bill_amount'] ?? '', trim((string)($_POST['bill_notes'] ?? '')), $_FILES['bill_evidence'] ?? null, $billUid);
    if ($result['ok']) {
      $logBill($result);
    }
  } elseif (isset($_POST['edit_bill'])) {
    $billId = (int)$_POST['edit_bill'];
    $result = hr_bills_update($conn, (int)$emp['id'], $billId, $_POST['bill_amount'] ?? '', trim((string)($_POST['bill_notes'] ?? '')),
      $_FILES['bill_evidence'] ?? null, !empty($_POST['remove_evidence']), $billUid);
    if ($result['ok']) {
      audit_bridge_hr_ops('bill_updated', 'employee_bills', $billId, $result['message'] . ' (' . $billEmpLabel . ')', $billCompany,
        ['employee_id' => (int)$emp['id'], 'bill_amount' => (float)($_POST['bill_amount'] ?? 0), 'excess' => $result['excess']],
        'Bill #' . $billId, $billUid);
    }
  } elseif (isset($_POST['approve_bill'])) {
    $billId = (int)$_POST['approve_bill'];
    $result = hr_bills_approve($conn, (int)$emp['id'], $billId, $billUid);
    if ($result['ok']) {
      audit_bridge_hr_ops('bill_approved', 'employee_bills', $billId, $result['message'] . ' (' . $billEmpLabel . ')', $billCompany,
        ['employee_id' => (int)$emp['id']], 'Bill #' . $billId, $billUid);
    }
  } elseif (isset($_POST['del_bill'])) {
    $billId = (int)$_POST['del_bill'];
    $result = hr_bills_delete($conn, (int)$emp['id'], $billId);
    if ($result['ok']) {
      $gone = $result['bill'];
      audit_bridge_hr_ops('bill_deleted', 'employee_bills', $billId,
        'Deleted bill entry ' . $gone['item_name'] . ', ' . $gone['period_label']
          . ' — ' . number_format((float)$gone['bill_amount'], 2) . ' (' . $billEmpLabel . ')', $billCompany,
        ['employee_id' => (int)$emp['id'], 'bill_amount' => (float)$gone['bill_amount'], 'excess' => (float)$gone['excess_amount']],
        'Bill #' . $billId, $billUid);
    }
  } elseif (isset($_POST['add_bill_item']) || isset($_POST['edit_bill_item'])) {
    $itemName = trim((string)($_POST['item_name'] ?? ''));
    $itemApproved = $_POST['approved_amount'] ?? '';
    $itemFrequency = hr_bills_frequency((string)($_POST['frequency'] ?? 'monthly'));
    $itemStatus = ($_POST['item_status'] ?? 'active') === 'suspended' ? 'suspended' : 'active';
    $itemStart = hr_bills_parse_date((string)($_POST['start_date'] ?? '')) ?? date('Y-m-d');
    if ($itemName === '') {
      $result = ['ok' => false, 'message' => 'Item name is required.'];
    } elseif (!is_numeric($itemApproved) || (float)$itemApproved < 0) {
      $result = ['ok' => false, 'message' => 'Enter the approved amount (0 or more).'];
    } elseif (isset($_POST['add_bill_item'])) {
      $conn->prepare("INSERT INTO employee_bill_items (employee_id, item_name, approved_amount, frequency, start_date, status, notes, created_by) VALUES (?,?,?,?,?,?,?,?)")
        ->execute([(int)$emp['id'], mb_substr($itemName, 0, 120), round((float)$itemApproved, 2), $itemFrequency, $itemStart, $itemStatus,
          trim((string)($_POST['item_notes'] ?? '')) ?: null, $billUid]);
      $itemId = (int)$conn->lastInsertId();
      $result = ['ok' => true, 'message' => 'Bill item ' . $itemName . ' added — approved ' . number_format((float)$itemApproved, 2) . ' ' . hr_bills_per($itemFrequency) . '.'];
      audit_bridge_hr_ops('bill_item_created', 'employee_bill_items', $itemId, $result['message'] . ' (' . $billEmpLabel . ')', $billCompany,
        ['employee_id' => (int)$emp['id'], 'item_name' => $itemName, 'approved_amount' => (float)$itemApproved, 'frequency' => $itemFrequency, 'start_date' => $itemStart],
        'Bill item #' . $itemId, $billUid);
      // The same row can carry an actual for the current period, so a new item and its excess are one step.
      if (trim((string)($_POST['bill_amount'] ?? '')) !== '') {
        $billResult = hr_bills_create($conn, (int)$emp['id'], 'i:' . $itemId, '', $_POST['bill_amount'], '', $_FILES['bill_evidence'] ?? null, $billUid);
        if ($billResult['ok']) {
          $result['message'] = 'Bill item ' . $itemName . ' added. ' . $billResult['message'];
          $logBill($billResult);
        } else {
          $result = ['ok' => false, 'message' => 'Item ' . $itemName . ' was added, but the spend amount was not saved: ' . $billResult['message']];
        }
      }
    } else {
      $itemId = (int)$_POST['edit_bill_item'];
      $upd = $conn->prepare("UPDATE employee_bill_items SET item_name=?, approved_amount=?, frequency=?, status=? WHERE id=? AND employee_id=?");
      $upd->execute([mb_substr($itemName, 0, 120), round((float)$itemApproved, 2), $itemFrequency, $itemStatus, $itemId, (int)$emp['id']]);
      $result = ['ok' => true, 'message' => 'Bill item ' . $itemName . ' updated — ' . number_format((float)$itemApproved, 2) . ' ' . hr_bills_per($itemFrequency) . '.'];
      audit_bridge_hr_ops('bill_item_updated', 'employee_bill_items', $itemId, $result['message'] . ' (' . $billEmpLabel . ')', $billCompany,
        ['employee_id' => (int)$emp['id'], 'approved_amount' => (float)$itemApproved, 'frequency' => $itemFrequency, 'status' => $itemStatus],
        'Bill item #' . $itemId, $billUid);
    }
  } elseif (isset($_POST['del_bill_item'])) {
    $itemId = (int)$_POST['del_bill_item'];
    $used = $conn->prepare("SELECT COUNT(*) FROM employee_bills WHERE bill_item_id = ?");
    $used->execute([$itemId]);
    if ((int)$used->fetchColumn() > 0) {
      $result = ['ok' => false, 'message' => 'This item has bills, so it cannot be deleted. Set it to Suspended instead.'];
    } else {
      $conn->prepare("DELETE FROM employee_bill_items WHERE id=? AND employee_id=?")->execute([$itemId, (int)$emp['id']]);
      $result = ['ok' => true, 'message' => 'Bill item deleted.'];
      audit_bridge_hr_ops('bill_item_deleted', 'employee_bill_items', $itemId, 'Deleted bill item #' . $itemId . ' (' . $billEmpLabel . ')', $billCompany,
        ['employee_id' => (int)$emp['id']], 'Bill item #' . $itemId, $billUid);
    }
  }

  $_SESSION[$result['ok'] ? 'bill_msg' : 'bill_err'] = $result['message'];
  header('Location: employee_view.php?id=' . urlencode($employee_id) . '#tab-bills');
  exit;
}

$billItems = $billsReady ? hr_bills_items($conn, (int)$emp['id']) : [];
$billRows = $billsReady ? hr_bills_list($conn, (int)$emp['id']) : [];


/* ---------------- Required documents (Overview card) ---------------- */
$reqdoc_msg = $_SESSION['reqdoc_msg'] ?? '';
$reqdoc_err = $_SESSION['reqdoc_err'] ?? '';
unset($_SESSION['reqdoc_msg'], $_SESSION['reqdoc_err']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_required_doc_reason']) && !$workerReadOnly) {
  csrf_verify();
  $reqdocUid = isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null;
  $reqdocType = (string)($_POST['doc_type'] ?? '');
  $result = hr_required_docs_save_reason($conn, (int)$emp['id'], $reqdocType, (string)($_POST['reason'] ?? ''), $reqdocUid);
  if ($result['ok']) {
    audit_bridge_hr_ops('required_doc_reason_saved', 'employee_required_doc_notes', (int)$emp['id'],
      $result['message'] . ' (' . ($emp['full_name'] ?? $emp['employee_code']) . ')',
      isset($emp['company_id']) ? (int)$emp['company_id'] : null,
      ['employee_id' => (int)$emp['id'], 'doc_type' => $reqdocType, 'reason' => trim((string)($_POST['reason'] ?? ''))],
      'Employee #' . (int)$emp['id'], $reqdocUid);
  }
  $_SESSION[$result['ok'] ? 'reqdoc_msg' : 'reqdoc_err'] = $result['message'];
  header('Location: employee_view.php?id=' . urlencode($employee_id) . '#tab-overview');
  exit;
}

// Check-in reminder: on/off and time for this employee (Owner, Admin, HR; current employees only).
$rem_msg = $_SESSION['rem_msg'] ?? '';
$rem_err = $_SESSION['rem_err'] ?? '';
unset($_SESSION['rem_msg'], $_SESSION['rem_err']);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_reminder']) && $canManageOpsPin) {
  csrf_verify();
  $remEnabled = !empty($_POST['reminder_enabled']);
  // <input type="time"> sends HH:MM, or HH:MM:SS on some browsers.
  $remTime = substr(trim((string)($_POST['reminder_time'] ?? '')), 0, 5);
  if (!ops_reminder_ready($conn)) {
    $_SESSION['rem_err'] = 'Reminders are not set up on this server yet.';
  } elseif (!hr_employee_is_current_status($emp['status'] ?? null)) {
    $_SESSION['rem_err'] = 'Reminders are only for current employees.';
  } elseif ($remEnabled && !ops_reminder_time_ok($remTime)) {
    $_SESSION['rem_err'] = 'Choose a time for the reminder, for example 18:00.';
  } else {
    $remBefore = ops_reminder_settings($conn, (int)$emp['id']);
    // Off with no time keeps the last one, so switching it on again starts from it.
    $remTime = ops_reminder_time_ok($remTime) ? $remTime : $remBefore['time'];
    ops_reminder_save_settings($conn, (int)$emp['id'], $remEnabled, $remTime);
    $remUid = isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null;
    audit_bridge_hr_ops('attendance_reminder_settings_updated', 'employees', (int)$emp['id'],
      'Check-out reminder for ' . ($emp['full_name'] ?? $emp['employee_code']) . ': ' . ($remEnabled ? 'on at ' . $remTime : 'off')
        . ' (was ' . ($remBefore['enabled'] ? 'on at ' . $remBefore['time'] : 'off') . ')',
      isset($emp['company_id']) ? (int)$emp['company_id'] : null,
      ['employee_id' => (int)$emp['id'], 'before' => $remBefore, 'after' => ['time' => $remTime, 'enabled' => $remEnabled]],
      'Employee #' . (int)$emp['id'], $remUid);
    $_SESSION['rem_msg'] = $remEnabled ? 'Saved: reminder at ' . $remTime . ' (Dubai time).' : 'Saved: reminders switched off.';
  }
  header('Location: employee_view.php?id=' . urlencode($employee_id) . '#tab-overview');
  exit;
}

$requiredDocs = hr_required_docs_status($conn, (int)$emp['id']);
$requiredDocsPresent = count(array_filter($requiredDocs, static fn($r) => $r['present']));
// Expiry of each uploaded one (same rules as the Employees list): valid / expiring / expired.
$requiredDocsExpiry = hr_required_docs_details_map($conn, [(int)$emp['id']])[(int)$emp['id']] ?? [];
$requiredDocsNotesReady = hr_required_docs_notes_ready($conn);


/* ---------------- Training (actions + data) ---------------- */
$train_msg = '';
$train_err = '';
$train_upload_dir = __DIR__ . '/../uploads/training_certs';
if (!is_dir($train_upload_dir)) @mkdir($train_upload_dir,0775,true);

if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['add_training'])) {
    csrf_verify();
  $course   = trim($_POST['course_name'] ?? '');
  $provider = trim($_POST['provider'] ?? '');
  $start    = $_POST['start_date'] ?: null;
  $end      = $_POST['end_date'] ?: null;
  $valid    = $_POST['cert_valid_until'] ?: null;
  $status   = $_POST['status'] ?? 'planned';
  $result   = trim($_POST['result'] ?? '');
  $notes    = trim($_POST['notes'] ?? '');

  $cert_path = null;
  if (!empty($_FILES['certificate']['name'])) {
    $ext = hr_upload_safe_ext((string)$_FILES['certificate']['name']);
    if ($ext === null) {
      $train_err = 'Certificate must be a PDF or an image (JPG, PNG, WEBP).';
    } else {
      hr_upload_protect_dir($train_upload_dir);
      $fname = 'cert_'.$emp['id'].'_'.time().'.'.$ext;
      if (move_uploaded_file($_FILES['certificate']['tmp_name'], $train_upload_dir.'/'.$fname)) {
        $cert_path = 'uploads/training_certs/'.$fname;
      }
    }
  }

  if ($course!=='' && $train_err === '') {
    $stmt = $conn->prepare("INSERT INTO employee_training
      (employee_id,course_name,provider,start_date,end_date,cert_valid_until,status,result,certificate_path,notes,created_by)
      VALUES (?,?,?,?,?,?,?,?,?,?,?)");
    $stmt->execute([$emp['id'],$course,$provider,$start,$end,$valid,$status,$result,$cert_path,$notes,($_SESSION['user']['id'] ?? null)]);
    $trainId = (int)$conn->lastInsertId();
    $train_msg = 'Training added.';
    audit_bridge_hr_ops(
      'training_added',
      'employee_training',
      $trainId > 0 ? $trainId : (int)$emp['id'],
      'Added training ' . $course . ' for ' . ($emp['full_name'] ?? $emp['employee_code']),
      isset($emp['company_id']) ? (int)$emp['company_id'] : null,
      [
        'employee_id' => (int)$emp['id'],
        'course_name' => $course,
        'provider' => $provider !== '' ? $provider : null,
        'status' => $status,
      ],
      'Training #' . ($trainId > 0 ? $trainId : '?'),
      isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
    );
  }
}

if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['update_training_status'])) {
    csrf_verify();
  $id = (int)$_POST['id']; $status = $_POST['new_status'] ?? 'completed';
  if (in_array($status,['planned','completed','expired','cancelled'],true)) {
    $prevTrain = $conn->prepare("SELECT course_name FROM employee_training WHERE id=? AND employee_id=? LIMIT 1");
    $prevTrain->execute([$id, $emp['id']]);
    $courseName = (string)($prevTrain->fetchColumn() ?: '');
    $u = $conn->prepare("UPDATE employee_training SET status=? WHERE id=? AND employee_id=?");
    $u->execute([$status,$id,$emp['id']]);
    $train_msg = 'Training status updated.';
    audit_bridge_hr_ops(
      'training_status_updated',
      'employee_training',
      $id,
      'Updated training status to ' . $status
        . ($courseName !== '' ? (' — ' . $courseName) : '')
        . ' for ' . ($emp['full_name'] ?? $emp['employee_code']),
      isset($emp['company_id']) ? (int)$emp['company_id'] : null,
      [
        'employee_id' => (int)$emp['id'],
        'course_name' => $courseName !== '' ? $courseName : null,
        'status' => $status,
      ],
      'Training #' . $id,
      isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
    );
  }
}

if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['del_training'])) {
    csrf_verify();
  $id = (int)$_POST['del_training'];
  $q = $conn->prepare("SELECT certificate_path, course_name FROM employee_training WHERE id=? AND employee_id=?");
  $q->execute([$id,$emp['id']]);
  $row = $q->fetch(PDO::FETCH_ASSOC);
  if ($row) {
    if (!empty($row['certificate_path'])) {
      $p = __DIR__.'/../'.$row['certificate_path'];
      if (is_file($p)) @unlink($p);
    }
  }
  $conn->prepare("DELETE FROM employee_training WHERE id=? AND employee_id=?")->execute([$id,$emp['id']]);
  $train_msg = 'Training deleted.';
  audit_bridge_hr_ops(
    'training_deleted',
    'employee_training',
    $id,
    'Deleted training'
      . (!empty($row['course_name']) ? (' ' . $row['course_name']) : '')
      . ' for ' . ($emp['full_name'] ?? $emp['employee_code']),
    isset($emp['company_id']) ? (int)$emp['company_id'] : null,
    [
      'employee_id' => (int)$emp['id'],
      'course_name' => $row['course_name'] ?? null,
    ],
    'Training #' . $id,
    isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null
  );
}

$trainRows = $conn->prepare("
  SELECT * FROM employee_training
  WHERE employee_id=?
  ORDER BY COALESCE(end_date,start_date) DESC, id DESC
");
$trainRows->execute([$emp['id']]);
$trainRows = $trainRows->fetchAll(PDO::FETCH_ASSOC);

$expiringSoon = (int)$conn->query("
  SELECT COUNT(*) FROM employee_training
  WHERE employee_id={$emp['id']}
    AND cert_valid_until IS NOT NULL
    AND cert_valid_until<> '0000-00-00'
    AND cert_valid_until BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 60 DAY)
")->fetchColumn();

$monthStart = new DateTimeImmutable(date('Y-m-01'));
$monthEnd   = $monthStart->modify('last day of this month');

$workerRow = null;
$workerId  = null;
$workerCandidates = [];
if (!empty($emp['employee_code'])) $workerCandidates[] = ['field' => 'emp_num',     'value' => $emp['employee_code']];
if (!empty($emp['nickname']))      $workerCandidates[] = ['field' => 'nickname',    'value' => $emp['nickname']];
if (!empty($emp['full_name']))     $workerCandidates[] = ['field' => 'worker_name', 'value' => $emp['full_name']];

foreach ($workerCandidates as $candidate) {
    $stmt = $conn->prepare("
        SELECT id, emp_num, worker_name, nickname, daily_cap_hours, weekly_cap_hours, total_salary
        FROM workers
        WHERE {$candidate['field']} = ?
        LIMIT 1
    ");
    $stmt->execute([$candidate['value']]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $workerRow = $row;
        $workerId  = (int)$row['id'];
        break;
    }
}

$dailyCapHours  = isset($workerRow['daily_cap_hours']) && $workerRow['daily_cap_hours'] !== null
    ? (float)$workerRow['daily_cap_hours']
    : (isset($emp['daily_cap_hours']) ? (float)$emp['daily_cap_hours'] : 0.0);
$weeklyCapHours = isset($workerRow['weekly_cap_hours']) && $workerRow['weekly_cap_hours'] !== null
    ? (float)$workerRow['weekly_cap_hours']
    : (isset($emp['weekly_cap_hours']) ? (float)$emp['weekly_cap_hours'] : 0.0);
$otThreshold    = $dailyCapHours > 0 ? $dailyCapHours : 8.0;

$performanceData = [
    'period_start'    => $monthStart->format('Y-m-d'),
    'period_end'      => $monthEnd->format('Y-m-d'),
    'worked_hours'    => 0.0,
    'approved_days'   => 0,
    'overtime_hours'  => 0.0,
    'avg_hours'       => 0.0,
    'target_hours'    => null,
    'achievement_pct' => null,
    'jobs'            => 0,
    'revenue'         => 0.0,
    'has_worker'      => (bool)$workerId,
];

$recentJobs = [];
$attendanceStreakDays = 0;
$attendanceStreakSince = null;
$attendanceRows = [];
$scheduleSummary = [
    'has_schedule' => false,
    'expected_days' => 0,
    'expected_hours' => 0.0,
    'days' => [],
];
$missingScheduledDays = [];
$absenceSummary = [
    'absent_days'   => 0,
    'deduction_amt' => 0.0,
];

if (!function_exists('calculate_absence_daily_rate')) {
    function calculate_absence_daily_rate(array $employee, ?array $worker = null): float {
        $monthlySalary = 0.0;
        if ($worker && isset($worker['total_salary']) && $worker['total_salary'] !== null) {
            $monthlySalary = (float)$worker['total_salary'];
        } elseif (isset($employee['total_salary']) && $employee['total_salary'] !== null) {
            $monthlySalary = (float)$employee['total_salary'];
        } else {
            $monthlySalary = (float)($employee['basic_salary'] ?? 0) + (float)($employee['allowance'] ?? 0);
        }
        if ($monthlySalary <= 0) return 0.0;
        return round($monthlySalary / 30, 2);
    }
}

try {
    $scheduleSummary = hr_schedule_summary(
        $conn,
        (int)$emp['id'],
        $monthStart->format('Y-m-d'),
        $monthEnd->format('Y-m-d')
    );

    $absenceStmt = $conn->prepare("
        SELECT work_date, status, hours
        FROM attendance
        WHERE employee_id = :eid
          AND work_date BETWEEN :start AND :end
        ORDER BY work_date DESC
        LIMIT 20
    ");
    $absenceStmt->execute([
        ':eid'   => $emp['id'],
        ':start' => $monthStart->format('Y-m-d'),
        ':end'   => $monthEnd->format('Y-m-d'),
    ]);

    $attendanceRows = $absenceStmt->fetchAll(PDO::FETCH_ASSOC);
    $attendanceByDate = [];
    foreach ($attendanceRows as $attendanceRow) {
        if (!empty($attendanceRow['work_date'])) {
            $attendanceByDate[$attendanceRow['work_date']] = $attendanceRow;
        }
    }

    if (!empty($scheduleSummary['has_schedule'])) {
        $todayYmd = date('Y-m-d');
        foreach ($scheduleSummary['days'] as $date => $scheduleDay) {
            if ($date > $todayYmd) {
                continue;
            }
            if (!empty($scheduleDay['is_workday']) && empty($attendanceByDate[$date])) {
                $missingScheduledDays[] = $scheduleDay;
            }
        }
    }

    $monthlySalaryForAbsence = 0.0;
    if (($workerRow['total_salary'] ?? null) !== null) {
        $monthlySalaryForAbsence = (float)$workerRow['total_salary'];
    } elseif (($emp['total_salary'] ?? null) !== null) {
        $monthlySalaryForAbsence = (float)$emp['total_salary'];
    } else {
        $monthlySalaryForAbsence = (float)($emp['basic_salary'] ?? 0) + (float)($emp['allowance'] ?? 0);
    }
    $dailyAbsenceRate = !empty($scheduleSummary['has_schedule'])
        ? hr_schedule_salary_daily_rate($monthlySalaryForAbsence, $scheduleSummary)
        : calculate_absence_daily_rate($emp, $workerRow ?? []);

    $absenceSummary['absent_days'] = count(array_filter($attendanceRows, function ($row) use ($scheduleSummary) {
        if (strtolower($row['status'] ?? '') !== 'absent') {
            return false;
        }
        if (empty($scheduleSummary['has_schedule'])) {
            return true;
        }
        $date = $row['work_date'] ?? '';
        return !empty($scheduleSummary['days'][$date]['is_workday']);
    }));
    if ($absenceSummary['absent_days'] > 0) {
        $absenceSummary['deduction_amt'] = round($dailyAbsenceRate * $absenceSummary['absent_days'], 2);
    }
} catch (Throwable $e) {
    $attendanceRows = [];
}

// Attendance tab, Monthly summary: every month with attendance or leave, newest first,
// each opening to its days. Left employees included — their months stay readable after they go.
// Leave taken = days covered by an approved leave request, or marked "On leave" in
// attendance; a day counts once, under its leave type.
$attendanceMonths = [];
$attendanceLeaveByType = [];
$attendanceTotals = ['approved' => 0, 'pending' => 0, 'absent' => 0, 'half' => 0, 'leave' => 0, 'excused_absent' => 0, 'hours' => 0.0];
try {
    $attByDate = [];
    $attMonthStmt = $conn->prepare("SELECT work_date, status, check_in, check_out, hours FROM attendance WHERE employee_id = ? ORDER BY work_date DESC, id DESC");
    $attMonthStmt->execute([(int)$emp['id']]);
    foreach ($attMonthStmt as $attRow) {
        $attByDate[(string)$attRow['work_date']]['att'][] = $attRow;
    }
    $attLeaveStmt = $conn->prepare("
        SELECT lr.date_from, lr.date_to, COALESCE(lt.name, 'Leave') AS type_name
          FROM leave_requests lr
          LEFT JOIN leave_types lt ON lt.id = lr.leave_type_id
         WHERE lr.employee_id = ? AND lr.status = 'approved' AND lr.date_to >= lr.date_from
    ");
    $attLeaveStmt->execute([(int)$emp['id']]);
    foreach ($attLeaveStmt as $lv) {
        $d = new DateTimeImmutable((string)$lv['date_from']);
        $to = new DateTimeImmutable((string)$lv['date_to']);
        for ($n = 0; $d <= $to && $n < 400; $d = $d->modify('+1 day'), $n++) {
            $attByDate[$d->format('Y-m-d')]['leave'] = (string)$lv['type_name'];
        }
    }
    krsort($attByDate);
    foreach ($attByDate as $date => $day) {
        $ym = substr($date, 0, 7);
        if (!isset($attendanceMonths[$ym])) {
            $attendanceMonths[$ym] = ['approved' => 0, 'pending' => 0, 'absent' => 0, 'half' => 0, 'leave' => 0, 'excused_absent' => 0, 'hours' => 0.0, 'days' => []];
        }
        $markedLeave = false;
        foreach ($day['att'] ?? [] as $attRow) {
            $attSt = strtolower((string)$attRow['status']);
            if ($attSt === 'on_leave') {
                $markedLeave = true;
            } elseif (in_array($attSt, ['approved', 'pending', 'absent', 'half', 'excused_absent'], true)) {
                $attendanceMonths[$ym][$attSt]++;
                $attendanceTotals[$attSt]++;
            }
            $attendanceMonths[$ym]['hours'] += (float)($attRow['hours'] ?? 0);
            $attendanceTotals['hours'] += (float)($attRow['hours'] ?? 0);
        }
        $leaveType = $day['leave'] ?? ($markedLeave ? 'On leave (marked in attendance)' : null);
        if ($leaveType !== null) {
            $attendanceMonths[$ym]['leave']++;
            $attendanceTotals['leave']++;
            $attendanceLeaveByType[$leaveType] = ($attendanceLeaveByType[$leaveType] ?? 0) + 1;
        }
        $attendanceMonths[$ym]['days'][] = ['date' => $date, 'att' => $day['att'] ?? [], 'leave' => $leaveType];
    }
    arsort($attendanceLeaveByType);
} catch (Throwable $e) {
    $attendanceMonths = [];
    $attendanceLeaveByType = [];
}

// Download of that summary (?att_export=xlsx|csv): the monthly totals, leave by type, then every day.
if (in_array($_GET['att_export'] ?? '', ['xlsx', 'csv'], true)) {
    $attFmt = $_GET['att_export'];
    $attTitle = 'Attendance — ' . ($emp['full_name'] ?? '') . ' (' . ($emp['employee_code'] ?? '') . ')';
    $attSub = 'All months with attendance or leave · downloaded ' . date('j M Y');
    $attStatus = static fn(string $s): string => ucfirst(str_replace('_', ' ', strtolower($s)));
    $attHours = static fn(float $h): string => number_format($h, 2, '.', '');
    $attSumCols = ['Month', 'Present', 'Pending', 'Absent', 'Half day', 'Leave taken', 'Excused', 'Hours'];
    $attSumRows = [];
    $attDayRows = [];
    foreach ($attendanceMonths as $ym => $am) {
        $label = date('F Y', strtotime($ym . '-01'));
        $attSumRows[] = [$label, $am['approved'], $am['pending'], $am['absent'], $am['half'], $am['leave'], $am['excused_absent'], $attHours($am['hours'])];
        foreach ($am['days'] as $ad) {
            $date = date('D, j M Y', strtotime($ad['date']));
            foreach ($ad['att'] ?: [null] as $i => $ar) {
                $attDayRows[] = [$label, $date,
                    $ar && $ar['check_in'] ? substr($ar['check_in'], 0, 5) : '',
                    $ar && $ar['check_out'] ? substr($ar['check_out'], 0, 5) : '',
                    $ar && $ar['hours'] !== null ? $attHours((float)$ar['hours']) : '',
                    $ar ? $attStatus((string)$ar['status']) : 'On leave',
                    $i === 0 ? (string)$ad['leave'] : ''];
            }
        }
    }
    $t = $attendanceTotals;
    $attSumRows[] = ['Total', $t['approved'], $t['pending'], $t['absent'], $t['half'], $t['leave'], $t['excused_absent'], $attHours($t['hours'])];
    $attTypeCols = ['Leave type', 'Days taken'];
    $attTypeRows = [];
    foreach ($attendanceLeaveByType as $type => $n) {
        $attTypeRows[] = [$type, $n];
    }
    $attTypeRows[] = ['Total', $t['leave']];
    $attDayCols = ['Month', 'Date', 'In', 'Out', 'Hours', 'Status', 'Leave'];
    $attFile = 'attendance_' . preg_replace('/[^A-Za-z0-9_-]/', '', (string)($emp['employee_code'] ?? $emp['id'])) . '.' . $attFmt;
    header('Content-Disposition: attachment; filename="' . $attFile . '"');
    if ($attFmt === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // lets Excel read the CSV as UTF-8
        fputcsv($out, [$attTitle]);
        fputcsv($out, [$attSub]);
        fputcsv($out, []);
        fputcsv($out, ['Monthly summary']);
        fputcsv($out, $attSumCols);
        foreach ($attSumRows as $r) fputcsv($out, $r);
        fputcsv($out, []);
        fputcsv($out, ['Leave taken by type']);
        fputcsv($out, $attTypeCols);
        foreach ($attTypeRows as $r) fputcsv($out, $r);
        fputcsv($out, []);
        fputcsv($out, ['Day by day']);
        fputcsv($out, $attDayCols);
        foreach ($attDayRows as $r) fputcsv($out, $r);
        fclose($out);
        exit;
    }
    // Excel: a Summary sheet, then one sheet per month (its totals, leave by type, every day).
    require_once __DIR__ . '/includes/hr_xlsx.php';
    $head = static fn(array $cols): array => array_map(static fn($c) => [$c, 'head'], $cols);
    $bold = static fn(array $row): array => array_map(static fn($c) => [$c, 'bold'], $row);
    $num = static fn(array $r): array => array_map(static fn($v) => is_string($v) && is_numeric($v) ? (float)$v : $v, $r);
    $summary = [[[$attTitle, 'title']], [$attSub], [], [['Monthly summary', 'bold']], $head($attSumCols)];
    foreach ($attSumRows as $r) {
        $summary[] = $r[0] === 'Total' ? $bold($num($r)) : $num($r);
    }
    $summary[] = [];
    $summary[] = [['Leave taken by type', 'bold']];
    $summary[] = $head($attTypeCols);
    foreach ($attTypeRows as $r) {
        $summary[] = $r[0] === 'Total' ? $bold($r) : $r;
    }
    $sheets = [['name' => 'Summary', 'widths' => [32, 10, 10, 10, 10, 12, 10, 10], 'rows' => $summary]];
    foreach ($attendanceMonths as $ym => $am) {
        $ts = strtotime($ym . '-01');
        $rows = [[[$attTitle . ' — ' . date('F Y', $ts), 'title']], [], [['Totals', 'bold']],
            ['Present', $am['approved']], ['Pending', $am['pending']], ['Absent', $am['absent']], ['Half day', $am['half']],
            ['Leave taken', $am['leave']], ['Excused', $am['excused_absent']], ['Hours', round($am['hours'], 2)]];
        $monthTypes = [];
        foreach ($am['days'] as $ad) {
            if ($ad['leave'] !== null) $monthTypes[$ad['leave']] = ($monthTypes[$ad['leave']] ?? 0) + 1;
        }
        if ($monthTypes) {
            $rows[] = [];
            $rows[] = [['Leave taken by type', 'bold']];
            foreach ($monthTypes as $type => $n) $rows[] = [$type, $n];
        }
        $rows[] = [];
        $rows[] = [['Day by day', 'bold']];
        $rows[] = $head(['Date', 'In', 'Out', 'Hours', 'Status', 'Leave']);
        foreach (array_reverse($am['days']) as $ad) { // 1st of the month first
            foreach ($ad['att'] ?: [null] as $i => $ar) {
                $row = [date('D, j M Y', strtotime($ad['date'])),
                    $ar && $ar['check_in'] ? substr($ar['check_in'], 0, 5) : '',
                    $ar && $ar['check_out'] ? substr($ar['check_out'], 0, 5) : '',
                    $ar && $ar['hours'] !== null ? round((float)$ar['hours'], 2) : '',
                    $ar ? $attStatus((string)$ar['status']) : 'On leave',
                    $i === 0 ? (string)$ad['leave'] : ''];
                // Absent days stand out: the whole row in red.
                $rows[] = $ar && strtolower((string)$ar['status']) === 'absent'
                    ? array_map(static fn($c) => [$c, 'red'], $row) : $row;
            }
        }
        $sheets[] = ['name' => date('M Y', $ts), 'widths' => [20, 8, 8, 8, 14, 30], 'rows' => $rows];
    }
    hr_xlsx_send(preg_replace('/\.\w+$/', '.xlsx', $attFile), $sheets);
}

if ($workerId) {
    try {
        // Calculate hours with daily cap (exclude overtime) - group by day, cap, then sum
        $dailyCapForPerf = $dailyCapHours > 0 ? $dailyCapHours : 8.0;
        
        // First get daily hours grouped by date
        $dailyHoursStmt = $conn->prepare("
            SELECT COALESCE(mo.service_date, mo.date) AS work_date,
                   SUM(COALESCE(mo.net_hours, CASE WHEN owc.cnt>0 THEN mo.hours/owc.cnt ELSE mo.hours END)) AS day_hours
            FROM order_workers ow
            JOIN make_order mo ON mo.id = ow.order_id
            JOIN (SELECT order_id, COUNT(*) cnt FROM order_workers GROUP BY order_id) owc ON owc.order_id = mo.id
            WHERE ow.worker_id = :wid
              AND mo.status IN ('confirmed','completed')
              AND COALESCE(mo.service_date, mo.date) BETWEEN :start AND :end
            GROUP BY COALESCE(mo.service_date, mo.date)
        ");
        $dailyHoursStmt->execute([
            ':wid'   => $workerId,
            ':start' => $monthStart->format('Y-m-d'),
            ':end'   => $monthEnd->format('Y-m-d'),
        ]);
        $dailyHours = $dailyHoursStmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Cap each day and sum
        $cappedHours = 0.0;
        foreach ($dailyHours as $day) {
            $dayHours = (float)($day['day_hours'] ?? 0);
            $cappedHours += min($dayHours, $dailyCapForPerf);
        }
        
        // Get other metrics
        $coreStmt = $conn->prepare("
            SELECT
                COUNT(DISTINCT mo.id) AS jobs,
                ROUND(SUM(CASE WHEN owc.cnt>0 THEN mo.grand_total/owc.cnt ELSE 0 END),2) AS revenue,
                COUNT(DISTINCT COALESCE(mo.service_date, mo.date)) AS working_days
            FROM order_workers ow
            JOIN make_order mo ON mo.id = ow.order_id
            JOIN (SELECT order_id, COUNT(*) cnt FROM order_workers GROUP BY order_id) owc ON owc.order_id = mo.id
            WHERE ow.worker_id = :wid
              AND mo.status IN ('confirmed','completed')
              AND COALESCE(mo.service_date, mo.date) BETWEEN :start AND :end
        ");
        // First get daily hours grouped by date
        $dailyHoursStmt = $conn->prepare("
            SELECT COALESCE(mo.service_date, mo.date) AS work_date,
                   SUM(COALESCE(mo.net_hours, CASE WHEN owc.cnt>0 THEN mo.hours/owc.cnt ELSE mo.hours END)) AS day_hours
            FROM order_workers ow
            JOIN make_order mo ON mo.id = ow.order_id
            JOIN (SELECT order_id, COUNT(*) cnt FROM order_workers GROUP BY order_id) owc ON owc.order_id = mo.id
            WHERE ow.worker_id = :wid
              AND mo.status IN ('confirmed','completed')
              AND COALESCE(mo.service_date, mo.date) BETWEEN :start AND :end
            GROUP BY COALESCE(mo.service_date, mo.date)
        ");
        $dailyHoursStmt->execute([
            ':wid'   => $workerId,
            ':start' => $monthStart->format('Y-m-d'),
            ':end'   => $monthEnd->format('Y-m-d'),
        ]);
        $dailyHours = $dailyHoursStmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Cap each day and sum
        $cappedHours = 0.0;
        foreach ($dailyHours as $day) {
            $dayHours = (float)($day['day_hours'] ?? 0);
            $cappedHours += min($dayHours, $dailyCapForPerf);
        }
        
        $coreStmt->execute([
            ':wid'   => $workerId,
            ':start' => $monthStart->format('Y-m-d'),
            ':end'   => $monthEnd->format('Y-m-d'),
        ]);
        $core = $coreStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $performanceData['jobs']          = (int)($core['jobs'] ?? 0);
        $performanceData['worked_hours']  = round($cappedHours, 2); // Use capped hours (overtime excluded)
        $performanceData['revenue']       = round((float)($core['revenue'] ?? 0), 2);
        $performanceData['approved_days'] = (int)($core['working_days'] ?? 0);
        if ($performanceData['approved_days'] > 0) {
            $performanceData['avg_hours'] = round($performanceData['worked_hours'] / $performanceData['approved_days'], 2);
        }

        $dayStmt = $conn->prepare("
            SELECT COALESCE(mo.service_date, mo.date) AS work_date,
                   ROUND(SUM(COALESCE(mo.net_hours, CASE WHEN owc.cnt>0 THEN mo.hours/owc.cnt ELSE mo.hours END)),2) AS day_hours
            FROM order_workers ow
            JOIN make_order mo ON mo.id = ow.order_id
            JOIN (SELECT order_id, COUNT(*) cnt FROM order_workers GROUP BY order_id) owc ON owc.order_id = mo.id
            WHERE ow.worker_id = :wid
              AND mo.status IN ('confirmed','completed')
              AND COALESCE(mo.service_date, mo.date) BETWEEN :start AND :end
            GROUP BY COALESCE(mo.service_date, mo.date)
        ");
        $dayStmt->execute([
            ':wid'   => $workerId,
            ':start' => $monthStart->format('Y-m-d'),
            ':end'   => $monthEnd->format('Y-m-d'),
        ]);
        $days = $dayStmt->fetchAll(PDO::FETCH_ASSOC);
        $overtimeHours = 0.0;
        foreach ($days as $day) {
            $dayHours = (float)($day['day_hours'] ?? 0);
            if ($dayHours > $otThreshold) {
                $overtimeHours += ($dayHours - $otThreshold);
            }
        }
        $performanceData['overtime_hours'] = round($overtimeHours, 2);

        $recentJobsStmt = $conn->prepare("
            SELECT mo.id,
                   COALESCE(mo.service_date, mo.date) AS date,
                   mo.client_name,
                   ROUND(COALESCE(mo.net_hours, CASE WHEN owc.cnt>0 THEN mo.hours/owc.cnt ELSE 0 END),2) AS hours_worked,
                   ROUND(CASE WHEN owc.cnt>0 THEN mo.grand_total/owc.cnt ELSE 0 END,2) AS revenue
            FROM order_workers ow
            JOIN make_order mo ON mo.id = ow.order_id
            JOIN (SELECT order_id, COUNT(*) cnt FROM order_workers GROUP BY order_id) owc ON owc.order_id = mo.id
            WHERE ow.worker_id = :wid
              AND mo.status IN ('confirmed','completed')
              AND COALESCE(mo.service_date, mo.date) BETWEEN :start AND :end
            ORDER BY COALESCE(mo.service_date, mo.date) DESC, mo.id DESC
            LIMIT 5
        ");
        $recentJobsStmt->execute([
            ':wid'   => $workerId,
            ':start' => $monthStart->format('Y-m-d'),
            ':end'   => $monthEnd->format('Y-m-d'),
        ]);
    $recentJobs = $recentJobsStmt->fetchAll(PDO::FETCH_ASSOC);

    $absenceStmt = $conn->prepare("
        SELECT work_date, status, hours
        FROM attendance
        WHERE employee_id = :eid
          AND work_date BETWEEN :start AND :end
        ORDER BY work_date DESC
        LIMIT 20
    ");
    $absenceStmt->execute([
        ':eid'   => $emp['id'],
        ':start' => $monthStart->format('Y-m-d'),
        ':end'   => $monthEnd->format('Y-m-d'),
    ]);

    $attendanceRows = $absenceStmt->fetchAll(PDO::FETCH_ASSOC);
    $absenceSummary = [
        'absent_days'   => 0,
        'deduction_amt' => 0.0,
    ];

    if (!function_exists('calculate_absence_daily_rate')) {
        function calculate_absence_daily_rate(array $employee, ?array $worker = null): float {
            $monthlySalary = 0.0;
            if ($worker && isset($worker['total_salary']) && $worker['total_salary'] !== null) {
                $monthlySalary = (float)$worker['total_salary'];
            } elseif (isset($employee['total_salary']) && $employee['total_salary'] !== null) {
                $monthlySalary = (float)$employee['total_salary'];
            } else {
                $monthlySalary = (float)($employee['basic_salary'] ?? 0) + (float)($employee['allowance'] ?? 0);
            }
            if ($monthlySalary <= 0) return 0.0;
            return round($monthlySalary / 30, 2);
        }
    }

    $dailyAbsenceRate = calculate_absence_daily_rate($emp, $workerRow ?? []);

    $absenceSummary['absent_days'] = count(array_filter($attendanceRows, fn($row) => strtolower($row['status'] ?? '') === 'absent'));
    if ($absenceSummary['absent_days'] > 0) {
        $absenceSummary['deduction_amt'] = round($dailyAbsenceRate * $absenceSummary['absent_days'], 2);
    }

    $streakStmt = $conn->prepare("
        SELECT work_date, status
        FROM attendance
        WHERE employee_id = :eid
          AND work_date <= CURDATE()
        ORDER BY work_date DESC
        LIMIT 60
    ");
    $streakStmt->execute([':eid' => $emp['id']]);
    $streakRows = $streakStmt->fetchAll(PDO::FETCH_ASSOC);
    $presentStatuses = ['present','attendance','worked','late','ontime','on time','halfday','half-day'];
    $neutralStatuses = ['off','holiday','rest','weekend','leave'];
    foreach ($streakRows as $row) {
        $status = strtolower(trim($row['status'] ?? ''));
        if (in_array($status, $neutralStatuses, true)) {
            continue;
        }
        if (in_array($status, $presentStatuses, true)) {
            $attendanceStreakDays++;
            if ($attendanceStreakSince === null) {
                $attendanceStreakSince = $row['work_date'];
            }
        } else {
            break;
        }
    }
    } catch (Throwable $e) {
        // silently fail – cards will remain zero
    }
}

// Get per-worker target from perf_worker_targets table for the current period
// This matches the logic in perf_settings.php and performance.php
$targetHours = null;
if ($workerId) {
    try {
        $targetStmt = $conn->prepare("
            SELECT hours_target
            FROM perf_worker_targets
            WHERE worker_id = :wid
              AND period_from <= :end
              AND period_to >= :start
            ORDER BY period_from DESC
            LIMIT 1
        ");
        $targetStmt->execute([
            ':wid'   => $workerId,
            ':start' => $monthStart->format('Y-m-d'),
            ':end'   => $monthEnd->format('Y-m-d'),
        ]);
        $targetRow = $targetStmt->fetch(PDO::FETCH_ASSOC);
        if ($targetRow && $targetRow['hours_target'] !== null) {
            $targetHours = (float)$targetRow['hours_target'];
        }
    } catch (Throwable $e) {
        // Silently fail, will fall back to capacity calculation
    }
}

// Fall back to capacity calculation if no per-worker target is set
if ($targetHours === null) {
    if ($weeklyCapHours > 0) {
        $targetHours = $weeklyCapHours * 4.33;
    } elseif ($dailyCapHours > 0) {
        $targetHours = $dailyCapHours * 26;
    }
}

if ($targetHours !== null) {
    $performanceData['target_hours'] = round($targetHours, 2);
    if ($targetHours > 0) {
        $performanceData['achievement_pct'] = round(($performanceData['worked_hours'] / $targetHours) * 100, 1);
    }
}

$progressTargetHours = $employeeOfMonthTargetHoursSetting > 0 ? $employeeOfMonthTargetHoursSetting : null;
$progressActualHours = (float)$performanceData['worked_hours'];
$progressPercent = null;
if ($progressTargetHours && $progressTargetHours > 0) {
    $progressPercent = min(100, round(($progressActualHours / $progressTargetHours) * 100, 1));
}

$showProgressCard = $profileFeatureFlags['progress'] && $progressTargetHours;
$showRewardsCard = $profileFeatureFlags['rewards'] && $latestAwardForEmployee;
$showHistoryCard = $profileFeatureFlags['history'] && !empty($awardHistory);
$showKudosCard = $profileFeatureFlags['kudos'];
$showStatsColumn = $profileFeatureFlags['stats'];
$showRecognitionRow = ($employeeOfMonthBanner && $employeeOfMonthData)
    || $showProgressCard
    || $showKudosCard
    || $showRewardsCard
    || $showHistoryCard
    || $showStatsColumn;

$payslipRows = [];
try {
    $payslipRows = employee_view_load_payslips($conn, (int)$emp['id']);
} catch (Throwable $e) {
    $payslipRows = [];
}

$topWorkers = [];
try {
    $topStmt = $conn->prepare("
        SELECT
            w.id,
            COALESCE(NULLIF(w.nickname,''), w.worker_name) AS worker_name,
            COALESCE(e.employee_code, w.emp_num) AS employee_code,
            ROUND(SUM(COALESCE(mo.net_hours,0)),2) AS hours_worked
        FROM order_workers ow
        JOIN workers w ON w.id = ow.worker_id
        JOIN make_order mo ON mo.id = ow.order_id
        LEFT JOIN employees e ON e.employee_code = w.emp_num
        JOIN (SELECT order_id, COUNT(*) cnt FROM order_workers GROUP BY order_id) owc ON owc.order_id = mo.id
        WHERE mo.status IN ('confirmed','completed')
          AND mo.date BETWEEN :start AND :end
        GROUP BY w.id, worker_name, employee_code
        ORDER BY hours_worked DESC, worker_name
        LIMIT 5
    ");
    $topStmt->execute([
        ':start' => $monthStart->format('Y-m-d'),
        ':end'   => $monthEnd->format('Y-m-d'),
    ]);
    $topWorkers = $topStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $topWorkers = [];
}

// The top bar stays in view while scrolling, so it names the employee: "Name (E00072)".
$empTitle = trim((string)($emp['full_name'] ?? ''));
$empTitle = ($empTitle !== '' ? $empTitle : 'Employee profile')
    . (!empty($emp['employee_code']) ? ' (' . $emp['employee_code'] . ')' : '');
// The browser tab keeps a plain title; only the top bar names the employee.
$pageTitle = 'Employee profile';
// Workers on their own profile cannot open the HR list, so they keep the plain title.
if (!$isWorkerSelfService) {
    $hrTopbarCrumbs = [
        ['label' => 'HR', 'href' => 'dashboard'],
        ['label' => 'Employees', 'href' => 'employees'],
        ['label' => $empTitle],
    ];
}
$pageStyles = <<<'HR_EMP_VIEW_CSS'
.employee-page{
        --primary:#b8860b;
        --hr-primary:#b8860b;
        --hr-primary-dark:#9a7209;
        --hr-surface:#ffffff;
        --hr-surface-soft:#f8fafc;
        --hr-page:#f6f7f9;
        --hr-border:#e2e8f0;
        --hr-text:#0f172a;
        --hr-muted:#64748b;
        --hr-radius:20px;
        --hr-radius-sm:14px;
        --hr-shadow:0 18px 45px rgba(15,23,42,.08);
        --hr-shadow-sm:0 10px 25px rgba(15,23,42,.06);
    }
    .employee-page{font-size:.94rem;width:100%;max-width:none}
    .card{border:1px solid rgba(226,232,240,.9);border-radius:var(--hr-radius);box-shadow:var(--hr-shadow-sm);overflow:hidden}
    .card-header{background:var(--hr-surface-soft);border-bottom:1px solid var(--hr-border);padding:.95rem 1.1rem}
    .card-body{padding:1.1rem}
    .min-w-0{min-width:0}
    .btn{border-radius:999px;font-weight:650;letter-spacing:-.01em}
    .btn-sm{padding:.35rem .72rem;font-size:.78rem}
    .btn-primary{background:var(--hr-primary);border-color:var(--hr-primary)}
    .btn-primary:hover{background:var(--hr-primary-dark);border-color:var(--hr-primary-dark)}
    .badge{border-radius:999px;font-weight:650;padding:.42em .65em}
    .form-control,.form-select{border-color:#dbe4f0;border-radius:12px}
    .form-control:focus,.form-select:focus{border-color:#d4af37;box-shadow:0 0 0 .2rem rgba(184,134,11,.12)}
    .employee-actions{display:flex;align-items:center;gap:.5rem;flex-wrap:wrap;justify-content:flex-end}
    .employee-hero{position:relative;border:0;background:linear-gradient(135deg,#ffffff 0,#fffef9 58%,#eef6ff 100%);box-shadow:var(--hr-shadow)}
    .employee-hero-toolbar{position:relative;z-index:1;padding:1rem 1.35rem 0}
    .employee-hero-toolbar + .employee-hero-body{padding-top:.75rem}
    .employee-hero::before{content:"";position:absolute;inset:0 0 auto 0;height:5px;background:linear-gradient(90deg,#b8860b,#d4af37,#059669)}
    .employee-hero-body{display:grid;grid-template-columns:auto minmax(0,1fr) auto;gap:1.25rem;align-items:center;padding:1.35rem}
    .avatar{width:82px;height:82px;border-radius:24px;background:linear-gradient(135deg,#f5ecd0,#faf3d9);display:inline-flex;align-items:center;justify-content:center;font-size:1.8rem;font-weight:800;color:#9a7209;overflow:hidden;position:relative;box-shadow:inset 0 0 0 1px rgba(184,134,11,.12)}
    .avatar.has-photo{background:#fff;padding:0}
    .avatar img{width:100%;height:100%;object-fit:cover;border-radius:inherit;display:block}
    .avatar-actions{position:absolute;right:-4px;bottom:-4px;display:flex;gap:2px}
    .avatar-action-btn{width:28px;height:28px;border-radius:50%;border:2px solid #fff;background:var(--hr-primary);color:#fff;display:flex;align-items:center;justify-content:center;cursor:pointer;font-size:12px;box-shadow:0 6px 14px rgba(184,134,11,.25);transition:all .18s ease}
    .avatar-action-btn:hover{transform:translateY(-1px) scale(1.04)}
    .avatar-action-btn.danger{background:#dc3545}
    .avatar-upload-input{display:none}
    .employee-name{font-size:1.32rem;font-weight:800;letter-spacing:-.035em;margin:0}
    .employee-code-pill{display:inline-flex;align-items:center;gap:.35rem;border-radius:999px;background:rgba(184,134,11,0.12);color:#9a7209;padding:.28rem .62rem;font-size:.78rem;font-weight:750}
    .employee-subtitle{color:var(--hr-muted);font-size:.9rem;margin-top:.28rem}
    .info-chip-row{display:flex;flex-wrap:wrap;gap:.45rem;margin-top:.75rem}
    .info-chip{display:inline-flex;align-items:center;gap:.4rem;border:1px solid var(--hr-border);background:rgba(255,255,255,.78);border-radius:999px;padding:.42rem .68rem;color:#334155;font-size:.82rem;line-height:1.2}
    .info-chip a{color:inherit}
    .employee-hero-side{min-width:190px;text-align:right}
    .joined-card{border-radius:16px;background:rgba(255,255,255,.8);border:1px solid rgba(226,232,240,.9);padding:.85rem}
    .profile-progress-card{margin-top:.75rem}
    .profile-progress-card .progress{height:10px;border-radius:999px;background:#e2e8f0;overflow:hidden}
    .profile-progress-card .progress-bar{font-size:0}
    .inactive-employee-alert{border:1px solid #cbd5e1;background:#f8fafc;border-radius:14px;padding:.65rem .85rem}
    .employee-tabs-wrap{position:sticky;top:0;z-index:20;margin-top:1rem;background:rgba(248,250,252,.92);backdrop-filter:blur(14px);border:1px solid rgba(226,232,240,.9);border-radius:18px;padding:.45rem;box-shadow:var(--hr-shadow-sm);display:flex;align-items:center;gap:.4rem}
    .employee-tabs-scroll{flex:1 1 auto;min-width:0;overflow-x:auto;-webkit-overflow-scrolling:touch}
    .employee-tabs-scroll::-webkit-scrollbar{height:6px}
    .employee-tabs-scroll::-webkit-scrollbar-thumb{background:#cbd5e1;border-radius:999px}
    .employee-tabs-more{flex:0 0 auto}
    .employee-tabs-more > .btn{border-radius:999px;white-space:nowrap;font-weight:700}
    .employee-tabs-more > .btn.active{background:var(--hr-primary);border-color:var(--hr-primary);color:#fff}
    #empTabsMore{min-width:240px;max-height:65vh;overflow-y:auto}
    #empTabsMore .tab-row{display:flex;align-items:center;gap:.5rem;padding:.15rem .25rem;border-radius:8px}
    #empTabsMore .tab-row:hover{background:var(--hr-surface-soft,#f8fafc)}
    #empTabsMore .tab-row.current .tab-open{color:var(--hr-primary);font-weight:700}
    #empTabsMore .tab-row .form-check-input{margin:0;flex:0 0 auto;cursor:pointer}
    #empTabsMore .tab-open{flex:1 1 auto;text-align:left;border:0;background:none;padding:.3rem .25rem;color:inherit}
    .employee-tabs{border:0;display:flex;flex-wrap:nowrap;gap:.4rem;min-width:max-content}
    .employee-tabs .nav-link{border:0;border-radius:999px;color:#475569;font-weight:750;white-space:nowrap;padding:.58rem .92rem}
    .employee-tabs .nav-link:hover{background:rgba(184,134,11,0.10);color:var(--hr-primary)}
    .employee-tabs .nav-link.active{background:var(--hr-primary);color:#fff;box-shadow:0 10px 24px rgba(184,134,11,.22)}
    .tab-pane{padding-top:1rem}
    .section-toolbar{display:flex;align-items:center;justify-content:space-between;gap:.75rem;margin:1rem 0 .65rem}
    .section-toolbar h6,.card-title{font-weight:800;letter-spacing:-.02em}
    .tab-pane > .d-flex.justify-content-between.align-items-center.mt-3,
    .tab-pane > .d-flex.align-items-center.mt-3{background:#fff;border:1px solid var(--hr-border);border-radius:16px;padding:.8rem 1rem;box-shadow:var(--hr-shadow-sm)}
    .stat-card{height:100%;border:0;background:linear-gradient(180deg,#fff,#fffef9)}
    .stat-card .card-body{display:flex;flex-direction:column;min-height:190px}
    .stat-icon{width:42px;height:42px;border-radius:14px;display:inline-flex;align-items:center;justify-content:center;background:rgba(184,134,11,0.12);color:var(--hr-primary);font-size:1.2rem;margin-bottom:.75rem}
    .stat-label{color:var(--hr-muted);font-size:.78rem;font-weight:800;text-transform:uppercase;letter-spacing:.06em}
    .stat-value{font-size:1.85rem;font-weight:850;letter-spacing:-.05em;line-height:1.1}
    .stat-meta{color:var(--hr-muted);font-size:.82rem}
    .panel-card{height:100%}
    .panel-list{display:flex;flex-direction:column;gap:.6rem}
    .panel-list-item{border:1px solid var(--hr-border);border-radius:14px;background:#fff;padding:.72rem}
    .empty-state{border:1px dashed #cbd5e1;background:#f8fafc;border-radius:16px;padding:1.1rem;text-align:center;color:var(--hr-muted)}
    .empty-state i{display:block;font-size:1.4rem;margin-bottom:.35rem;color:#94a3b8}
    .list-group .text-center.text-muted.py-3,
    .card-body > .text-center.text-muted.py-3{border:1px dashed #cbd5e1;background:#f8fafc;border-radius:16px;padding:1.15rem!important}
    .table-responsive{border:1px solid var(--hr-border);border-radius:16px;background:#fff;box-shadow:0 1px 0 rgba(15,23,42,.03);overflow:auto}
    .table{margin-bottom:0}
    .table td,.table th{vertical-align:middle}
    .table thead th{background:#f8fafc!important;color:#475569;font-size:.76rem;text-transform:uppercase;letter-spacing:.055em;border-bottom:1px solid var(--hr-border);white-space:nowrap}
    .table tbody tr:hover{background:#fffef9}
    .table td{border-color:#eef2f7}
    .table td.text-center.text-muted{padding:1.15rem!important;background:#fbfdff}
    .list-group-item{border-color:#eef2f7}
    .timeline-item{position:relative;padding-left:20px;border-radius:14px}
    .timeline-item::before{content:'';position:absolute;left:0;top:0;bottom:0;width:3px;background:var(--primary);border-radius:999px}
    .timeline-item:last-child::before{display:none}
    .celebration-banner{background:linear-gradient(120deg,#fff7ed,#fff1f2);border-radius:var(--hr-radius);padding:1rem 1.15rem;box-shadow:var(--hr-shadow-sm);border:1px solid rgba(251,146,60,.25);display:flex;align-items:center;gap:1rem;margin-bottom:1rem;position:relative;overflow:hidden}
    .celebration-banner::after{content:"";position:absolute;right:-28px;bottom:-42px;width:120px;height:120px;border-radius:50%;background:rgba(251,146,60,.14);pointer-events:none}
    .celebration-avatar{width:60px;height:60px;border-radius:20px;background:#fff;display:flex;align-items:center;justify-content:center;font-size:1.5rem;color:#ea580c;box-shadow:0 8px 18px rgba(15,23,42,.08);flex-shrink:0;overflow:hidden;font-weight:800}
    .celebration-avatar img{width:100%;height:100%;object-fit:cover;border-radius:inherit}
    .celebration-title{font-weight:800;font-size:1.08rem;margin:0;color:#9a3412}
    .celebration-text{margin:.25rem 0 0;font-size:.93rem;color:#7c2d12}
    .celebration-badge{display:inline-flex;align-items:center;gap:.4rem;background:#fff;border-radius:999px;padding:.35rem .65rem;font-size:.78rem;font-weight:800;color:#ea580c;margin-bottom:.35rem;box-shadow:0 6px 14px rgba(234,88,12,.13)}
    .recognition-row{display:flex;flex-direction:column;gap:1rem;margin-bottom:1rem}
    @media (min-width:1200px){.recognition-row{flex-direction:row;align-items:stretch}}
    .recognition-main{flex:1;min-width:0;display:flex;flex-direction:column;gap:.75rem}
    .recognition-side{width:100%;display:flex;flex-direction:row;gap:.75rem;flex-wrap:wrap}
    @media (min-width:1200px){.recognition-side{flex-direction:column;width:270px}}
    .snapshot-card{flex:1 1 150px;border-radius:16px;padding:1rem;background:linear-gradient(135deg,#ffffff,#f5f8ff);box-shadow:var(--hr-shadow-sm);border:1px solid #e7edff}
    .snapshot-label{font-size:.72rem;color:var(--hr-muted);font-weight:800;text-transform:uppercase;letter-spacing:.06em;margin-bottom:.35rem}
    .snapshot-value{font-size:1.65rem;font-weight:850;color:var(--hr-text);line-height:1.15;letter-spacing:-.04em}
    .snapshot-value small{font-size:.86rem;font-weight:600;color:#475569;margin-left:.25rem}
    .snapshot-meta{font-size:.8rem;color:#94a3b8}
    .progress-card,.kudos-card,.reward-card{border-radius:16px;padding:1rem;box-shadow:var(--hr-shadow-sm)}
    .progress-card{background:#fffbea;border:1px solid #fde68a}
    .progress-card .progress{height:8px;border-radius:999px;background:rgba(245,158,11,.22)}
    .kudos-card{background:#f5f7ff;border:1px solid #dbe4ff}
    .kudos-entry{display:flex;flex-direction:column;gap:.25rem;border-radius:12px;padding:.75rem;background:#fff;box-shadow:0 1px 8px rgba(15,23,42,.06);margin-bottom:.5rem}
    .kudos-entry:last-child{margin-bottom:0}
    .kudos-entry small{color:var(--hr-muted);font-size:.8rem}
    .reward-card{background:#ecfdf3;border:1px solid #bbf7d0}
    .reward-list{list-style:none;padding-left:0;margin:0}
    .reward-list li{display:flex;align-items:center;gap:.55rem;padding:.55rem 0;border-bottom:1px solid rgba(15,23,42,.08)}
    .reward-list li:last-child{border-bottom:0}
    .history-strip{display:flex;gap:.65rem;overflow-x:auto;padding-bottom:.25rem}
    .history-item{min-width:170px;border-radius:14px;padding:.8rem;background:#fff;border:1px solid var(--hr-border);box-shadow:var(--hr-shadow-sm)}
    @media (max-width:767.98px){
        body{font-size:.9rem}
        /* gutters come from .hr-content */
        .employee-actions{width:100%;justify-content:flex-start}
        .employee-actions .btn,.employee-actions form{flex:1 1 auto}
        .employee-actions .btn{width:100%}
        .employee-hero-body{grid-template-columns:1fr;gap:1rem;text-align:center;padding:1rem}
        .avatar{width:76px;height:76px;margin:0 auto;border-radius:22px}
        .employee-hero-side{text-align:center;min-width:0}
        .info-chip-row{justify-content:center}
        .joined-card{display:inline-block;min-width:220px}
        .employee-tabs-wrap{border-radius:16px;margin-left:-.1rem;margin-right:-.1rem}
        .employee-tabs .nav-link{padding:.55rem .82rem}
        .section-toolbar{align-items:flex-start;flex-direction:column}
        .stat-value{font-size:1.55rem}
        .table-responsive{border-radius:14px}
    }
    @media print {
      .employee-tabs-wrap,.btn,.modal,aside,.page-header-label,.employee-actions{display:none!important}
      .tab-content > .tab-pane{display:block!important;opacity:1!important}
      .card{break-inside:avoid;page-break-inside:avoid;box-shadow:none}
      body{background:#fff}
    }
HR_EMP_VIEW_CSS;
require_once __DIR__ . '/includes/hr_layout_header.php';
?>
<div class="employee-page">

    <?php if ($avatarErr): ?>
        <div class="alert alert-danger"><?= htmlspecialchars($avatarErr) ?></div>
    <?php elseif ($avatarMsg): ?>
        <div class="alert alert-success"><?= htmlspecialchars($avatarMsg) ?></div>
    <?php endif; ?>
    <?php if ($showRecognitionRow): ?>
    <div class="recognition-row">
        <div class="recognition-main">
            <?php if ($employeeOfMonthBanner && $employeeOfMonthData): ?>
            <div class="celebration-banner">
                <div class="celebration-avatar">
                    <?php if (!empty($employeeOfMonthData['avatar_path']) && file_exists(__DIR__ . '/../' . $employeeOfMonthData['avatar_path'])): ?>
                        <img src="../<?= htmlspecialchars($employeeOfMonthData['avatar_path']) ?>" alt="<?= htmlspecialchars($employeeOfMonthData['full_name'] ?? '') ?>">
                    <?php else: ?>
                        <?= htmlspecialchars($employeeOfMonthInitial ?: '⭐') ?>
                    <?php endif; ?>
                </div>
                <div class="flex-grow-1">
                    <div class="celebration-badge">
                        <i class="bi bi-trophy-fill"></i>
                        <?= htmlspecialchars($employeeOfMonthHeadline) ?>
                        <?php if ($isEmployeeOfMonthSelf): ?>
                            <span class="ms-1 badge bg-warning text-dark">That's you!</span>
                        <?php endif; ?>
                    </div>
                    <p class="celebration-title mb-1"><?= htmlspecialchars($employeeOfMonthData['full_name'] ?? '') ?></p>
                    <p class="celebration-text mb-0"><?= nl2br(htmlspecialchars($employeeOfMonthBanner)) ?></p>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($showProgressCard): ?>
            <div class="progress-card">
                <div class="d-flex justify-content-between align-items-center">
                    <strong><i class="bi bi-graph-up-arrow me-2"></i>Next Award Progress</strong>
                    <?php if ($progressPercent !== null): ?>
                        <span class="fw-semibold"><?= number_format($progressPercent, 1) ?>%</span>
                    <?php endif; ?>
                </div>
                <div class="progress my-2">
                    <div class="progress-bar bg-warning" role="progressbar"
                         style="width: <?= $progressPercent !== null ? $progressPercent : 0 ?>%"
                         aria-valuenow="<?= $progressPercent !== null ? $progressPercent : 0 ?>"
                         aria-valuemin="0" aria-valuemax="100"></div>
                </div>
                <div class="small text-muted">
                    Target <?= number_format($progressTargetHours, 2) ?> hrs • Current <?= number_format($progressActualHours, 2) ?> hrs
                </div>
            </div>
            <?php endif; ?>

            <?php if ($showKudosCard): ?>
            <div class="kudos-card">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h6 class="mb-0"><i class="bi bi-chat-heart-fill me-2"></i>Peer Kudos</h6>
                    <?php if (!$workerReadOnly): ?>
                        <a href="../settings" class="small text-decoration-none" data-tab="emp_profile">Manage</a>
                    <?php endif; ?>
                </div>
                <?php if ($kudosFeed): ?>
                    <?php foreach (array_slice($kudosFeed, 0, 3) as $kudos): ?>
                    <div class="kudos-entry">
                        <div class="fw-semibold"><?= nl2br(htmlspecialchars($kudos['message'])) ?></div>
                        <small>
                            <?= htmlspecialchars(date('M j, g:i A', strtotime($kudos['created_at']))) ?>
                            • <?= htmlspecialchars($kudos['author_name'] ?: $kudos['author_username'] ?: 'Team') ?>
                            <?php if (($kudos['visibility'] ?? 'public') === 'private' && !$workerReadOnly): ?>
                                <span class="badge bg-secondary ms-2">Private</span>
                            <?php endif; ?>
                        </small>
                    </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p class="text-muted mb-0">No kudos yet. Celebrate a teammate from the settings page.</p>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <?php if ($showRewardsCard): ?>
            <div class="reward-card">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h6 class="mb-0"><i class="bi bi-gift-fill me-2"></i>Reward Tracker</h6>
                    <span class="badge bg-success-subtle text-success"><?= htmlspecialchars(date('M Y', strtotime($latestAwardForEmployee['award_month']))) ?></span>
                </div>
                <?php if ($latestAwardChecklists): ?>
                <ul class="reward-list">
                    <?php foreach ($latestAwardChecklists as $item): ?>
                    <?php $done = ((int)$item['is_done'] === 1); ?>
                    <li>
                        <i class="bi <?= $done ? 'bi-check-circle-fill text-success' : 'bi-hourglass-split text-muted' ?>"></i>
                        <div class="flex-grow-1">
                            <strong><?= htmlspecialchars($item['item_label']) ?></strong>
                            <div class="small text-muted">
                                <?= $done ? 'Completed' : 'Pending' ?>
                            </div>
                        </div>
                        <span class="badge <?= $done ? 'bg-success-subtle text-success' : 'bg-secondary-subtle text-secondary' ?>">
                            <?= $done ? 'Done' : 'Next up' ?>
                        </span>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php else: ?>
                    <p class="text-muted mb-0">Checklist coming soon. Admins can set it up from Emp Profile Settings.</p>
                <?php endif; ?>
                <?php if (!$workerReadOnly): ?>
                    <div class="text-end mt-2">
                        <a href="../settings" class="small text-decoration-none" data-tab="emp_profile">Update checklist</a>
                    </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <?php if ($showHistoryCard): ?>
            <div class="card border-0 shadow-sm p-3">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h6 class="mb-0"><i class="bi bi-clock-history me-2"></i>Award History</h6>
                    <?php if (!$workerReadOnly): ?>
                        <a href="../settings" class="small text-decoration-none" data-tab="emp_profile">Manage</a>
                    <?php endif; ?>
                </div>
                <div class="history-strip">
                    <?php foreach ($awardHistory as $history): ?>
                    <div class="history-item">
                        <span class="badge bg-warning-subtle text-warning-emphasis mb-2"><?= htmlspecialchars(date('M Y', strtotime($history['award_month']))) ?></span>
                        <strong><?= htmlspecialchars($history['full_name']) ?></strong>
                        <?php if (!empty($history['headline'])): ?>
                            <div class="small text-muted"><?= htmlspecialchars($history['headline']) ?></div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <?php if ($showStatsColumn): ?>
        <div class="recognition-side">
            <div class="snapshot-card">
                <div class="snapshot-label">Hours Completed</div>
                <div class="snapshot-value">
                    <?= number_format($performanceData['worked_hours'], 2) ?><small>hrs</small>
                </div>
                <div class="snapshot-meta">
                    <?= $progressTargetHours ? 'Target ' . number_format($progressTargetHours, 0) . ' hrs' : 'This month' ?>
                </div>
            </div>
            <div class="snapshot-card">
                <div class="snapshot-label">Leave Balance</div>
                <div class="snapshot-value">
                    <?= number_format($totalLeaveBalance, 1) ?><small>days</small>
                </div>
                <div class="snapshot-meta">Across all leave types</div>
            </div>
            <div class="snapshot-card">
                <div class="snapshot-label">Attendance Streak</div>
                <div class="snapshot-value">
                    <?= $attendanceStreakDays > 0 ? (int)$attendanceStreakDays : 0 ?><small>days</small>
                </div>
                <div class="snapshot-meta">
                    <?= $attendanceStreakDays > 0 && $attendanceStreakSince
                        ? 'Since ' . htmlspecialchars(date('M j', strtotime($attendanceStreakSince)))
                        : 'Start logging shifts' ?>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if (!empty($_SESSION['flash_success'])): ?>
      <div class="alert alert-success mb-2"><?= htmlspecialchars($_SESSION['flash_success']) ?></div>
      <?php unset($_SESSION['flash_success']); ?>
    <?php endif; ?>
    <?php if (!empty($_SESSION['flash_error'])): ?>
      <div class="alert alert-danger mb-2"><?= htmlspecialchars($_SESSION['flash_error']) ?></div>
      <?php unset($_SESSION['flash_error']); ?>
    <?php endif; ?>

    <?php if ($contact_msg): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <?= htmlspecialchars($contact_msg) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    <?php if ($contact_err): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <?= htmlspecialchars($contact_err) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="card employee-hero mb-4">
        <!-- The page's actions sit in the profile card; the top bar carries the page name. -->
        <div class="employee-actions employee-hero-toolbar">
            <?php if (!$isWorkerSelfService): ?>
            <a class="btn btn-sm btn-outline-secondary" href="employees">
                <i class="bi bi-arrow-left me-1"></i>Back
            </a>
            <?php endif; ?>
            <a href="../profile.php?tab=security" class="btn btn-sm btn-outline-primary">
                <i class="bi bi-shield-lock me-1"></i>Change Password
            </a>
            <a href="../logout.php" class="btn btn-sm btn-danger">
                <i class="bi bi-box-arrow-right me-1"></i>Logout
            </a>
            <?php if (!$workerReadOnly): ?>
                <a class="btn btn-sm btn-primary" href="employee_edit?id=<?= urlencode($emp['id']) ?>">
                    <i class="bi bi-pencil-square me-1"></i>Edit
                </a>
                <a class="btn btn-sm btn-outline-primary" href="final_settlement.php?employee_id=<?= (int)$emp['id'] ?>">
                    <i class="bi bi-file-earmark-text me-1"></i>Final settlement
                </a>
            <?php if (empty($emp['user_id'])): ?>
              <form action="user_create_for_employee" method="post" class="d-inline m-0">
                <?php csrf_field(); ?>
                <input type="hidden" name="employee_id" value="<?= (int)$emp['id'] ?>">
                <button class="btn btn-sm btn-outline-primary">
                    <i class="bi bi-person-plus me-1"></i>Create Login
                </button>
              </form>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <div class="employee-hero-body">
            <div class="avatar<?= $employeeAvatarPath ? ' has-photo' : '' ?>">
                <?php if ($employeeAvatarPath): ?>
                    <img src="../<?= htmlspecialchars($employeeAvatarPath) ?>" alt="<?= htmlspecialchars($emp['full_name'] ?: $emp['employee_code']) ?>">
                <?php else: ?>
                    <?= htmlspecialchars($empInitial) ?>
                <?php endif; ?>
                <?php if ($canManageAvatar && !empty($emp['user_id'])): ?>
                    <div class="avatar-actions">
                        <form method="post" enctype="multipart/form-data" class="d-inline" id="avatarUploadForm" style="display:inline;">
                            <?php csrf_field(); ?>
                            <input type="hidden" name="employee_avatar_upload" value="1">
                            <input type="file" name="employee_avatar" accept="image/png,image/jpeg" class="avatar-upload-input" id="avatarFileInput" required>
                            <button type="button" class="avatar-action-btn" onclick="document.getElementById('avatarFileInput').click()" title="Upload/Change Photo">
                                <i class="bi bi-camera-fill"></i>
                            </button>
                        </form>
                        <?php if ($employeeAvatarPath): ?>
                            <form method="post" class="d-inline" id="avatarDeleteForm" style="display:inline;" onsubmit="return confirm('Remove this photo?')">
                                <?php csrf_field(); ?>
                                <input type="hidden" name="employee_avatar_delete" value="1">
                                <button type="submit" class="avatar-action-btn danger" title="Remove Photo">
                                    <i class="bi bi-x-lg"></i>
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php elseif ($canManageAvatar && empty($emp['user_id'])): ?>
                    <div class="avatar-actions">
                        <span class="avatar-action-btn" style="background:#6c757d; cursor:default;" title="Create a login to enable photo uploads" data-bs-toggle="tooltip">
                            <i class="bi bi-lock-fill"></i>
                        </span>
                    </div>
                <?php endif; ?>
            </div>
            <div class="min-w-0">
                <div class="d-flex align-items-center gap-2 flex-wrap mb-1">
                    <h5 class="employee-name"><?= htmlspecialchars($emp['full_name'] ?: $emp['employee_code']) ?></h5>
                    <span class="employee-code-pill">
                        <i class="bi bi-person-vcard"></i><?= htmlspecialchars($emp['employee_code']) ?>
                    </span>
                </div>
                <div class="employee-subtitle">
                    <?= htmlspecialchars($emp['position_title'] ?: 'No position') ?>
                    <span class="mx-1">/</span><?= htmlspecialchars($emp['dept_name'] ?: 'No department') ?>
                    <span class="mx-1">/</span><?= htmlspecialchars($emp['company_name'] ?: 'No company') ?>
                </div>

                <?php if (!hr_employee_is_current_status($emp['status'] ?? '')): ?>
                <div class="inactive-employee-alert mt-3 small">
                    This employee is marked as <strong><?= htmlspecialchars(hr_employee_status_label($emp['status'] ?? 'inactive')) ?></strong>.
                    <?php if (!empty($emp['last_working_day']) || !empty($emp['exit_date'])): ?>
                        Last day: <?= htmlspecialchars($emp['last_working_day'] ?: $emp['exit_date']) ?>.
                    <?php endif; ?>
                    <?php if (!empty($emp['final_settlement_status'])): ?>
                        Final settlement: <?= htmlspecialchars(hr_employee_settlement_options()[$emp['final_settlement_status']] ?? $emp['final_settlement_status']) ?>.
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <div class="info-chip-row">
                    <span class="info-chip"><i class="bi bi-building"></i><?= htmlspecialchars($emp['loc_name'] ?: 'No location') ?></span>
                    <?php if (!empty($emp['email'])): ?>
                        <span class="info-chip">
                            <i class="bi bi-envelope"></i>
                            <?php if ($isWorkerSelfService): ?>
                                <?= htmlspecialchars($emp['email']) ?>
                            <?php else: ?>
                                <a href="mailto:<?= htmlspecialchars($emp['email']) ?>" class="text-decoration-none"><?= htmlspecialchars($emp['email']) ?></a>
                            <?php endif; ?>
                        </span>
                    <?php else: ?>
                        <span class="info-chip text-muted"><i class="bi bi-envelope-slash"></i>No email</span>
                    <?php endif; ?>
                    <?php if (!empty($emp['phone'])): ?>
                        <span class="info-chip">
                            <i class="bi bi-phone"></i>
                            <?php if ($isWorkerSelfService): ?>
                                <?= htmlspecialchars($emp['phone']) ?>
                            <?php else: ?>
                                <a href="tel:<?= htmlspecialchars(preg_replace('/[^0-9+]/', '', $emp['phone'])) ?>" class="text-decoration-none"><?= htmlspecialchars($emp['phone']) ?></a>
                            <?php endif; ?>
                        </span>
                    <?php else: ?>
                        <span class="info-chip text-muted"><i class="bi bi-telephone-x"></i>No phone</span>
                    <?php endif; ?>
                    <?php if ($isWorkerSelfService): ?>
                        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#editContactInfoModal" title="Edit Email & Phone">
                            <i class="bi bi-pencil-square me-1"></i>Edit Contact
                        </button>
                    <?php endif; ?>
                    <?php if (!empty($emp['phone_work'])): ?>
                        <span class="info-chip" title="Work Phone"><i class="bi bi-telephone"></i><?= htmlspecialchars($emp['phone_work']) ?></span>
                    <?php endif; ?>
                    <?php if (!empty($emp['phone_personal'])): ?>
                        <span class="info-chip" title="Personal Phone"><i class="bi bi-person-lines-fill"></i><?= htmlspecialchars($emp['phone_personal']) ?></span>
                    <?php endif; ?>
                    <?php if ($reportingManager): ?>
                        <span class="info-chip">
                            <i class="bi bi-person-badge"></i>Reports to:
                            <a href="employee_view.php?id=<?= (int)$reportingManager['id'] ?>" class="text-decoration-none">
                                <?= htmlspecialchars($reportingManager['full_name']) ?>
                            </a>
                        </span>
                    <?php endif; ?>
                    <?php if (!empty($emp['address'])): ?>
                        <span class="info-chip"><i class="bi bi-geo-alt"></i><?= nl2br(htmlspecialchars($emp['address'])) ?></span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="employee-hero-side">
                <?php
                  $st = strtolower($emp['status'] ?? 'inactive');
                  $badgeClass = hr_employee_status_badge($st);
                ?>
                <div class="joined-card">
                    <div class="small text-muted">Joined</div>
                    <div class="fw-bold"><?= htmlspecialchars($emp['date_joined'] ?: '—') ?></div>
                    <div class="mt-2">
                      <span class="badge text-bg-<?= $badgeClass ?>"><?= htmlspecialchars(hr_employee_status_label($st)) ?></span>
                    </div>
                    <div class="profile-progress-card">
                        <div class="d-flex justify-content-between align-items-center small text-muted mb-1">
                            <span>Profile Completion</span>
                            <strong><?= $profileCompletionPercent ?>%</strong>
                        </div>
                        <div class="progress">
                            <div class="progress-bar <?= $profileCompletionPercent >= 100 ? 'bg-success' : ($profileCompletionPercent >= 75 ? 'bg-info' : ($profileCompletionPercent >= 50 ? 'bg-warning' : 'bg-danger')) ?>"
                                 role="progressbar"
                                 style="width: <?= $profileCompletionPercent ?>%"
                                 aria-valuenow="<?= $profileCompletionPercent ?>"
                                 aria-valuemin="0"
                                 aria-valuemax="100"
                                 data-bs-toggle="tooltip"
                                 data-bs-placement="left"
                                 title="<?= $profileCompleted ?>/<?= $profileTotal ?> fields completed"></div>
                        </div>
                        <?php if ($profileCompletionPercent < 100 && !$workerReadOnly): ?>
                        <div class="mt-2">
                            <a href="employee_edit.php?id=<?= (int)$emp['id'] ?>" class="btn btn-sm btn-outline-primary">Complete Profile</a>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Mobile friendly horizontal tab bar. Tab IDs remain unchanged for existing JS/hash links. -->
    <div class="employee-tabs-wrap">
    <div class="employee-tabs-scroll">
    <ul class="nav nav-tabs employee-tabs" id="empTabs" role="tablist">
        <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-overview" type="button">Overview</button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-docs" type="button">Documents</button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-leave" type="button">Leave</button></li>
        <?php if (!$workerReadOnly): ?>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-overtime" type="button">Overtime</button></li>
        <?php endif; ?>
        <li class="nav-item">
          <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-cashadv" type="button">Loans / Advances<?= $tabPayDot((float)$cashAvail) ?></button>
        </li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-bonus" type="button">Bonus</button></li>
        <?php if (!$workerReadOnly): ?>
        <?php if ($billsReady): ?>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-bills" type="button">Bills</button></li>
        <?php endif; ?>
        <li class="nav-item">
          <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-deduct" type="button">Deductions<?= $tabPayDot((float)$dedAvail) ?></button>
        </li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-assets" type="button">Assets</button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-training" type="button">Training</button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-performance" type="button">Performance</button></li>
        <?php endif; ?>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-attendance" type="button">Attendance</button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-payslips" type="button">Payslips</button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-emergency" type="button">Emergency Contacts</button></li>
        <?php if (!$workerReadOnly): ?>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-notes" type="button">Notes</button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-history" type="button">Employment History</button></li>
        <?php endif; ?>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-schedule" type="button">Schedule</button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-activity" type="button">Activity Log</button></li>
        <?php if (!$workerReadOnly): ?>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-topworkers" type="button">Top Workers</button></li>
        <?php endif; ?>
    </ul>
    </div>
    <!-- More: every tab, to open it; the tick keeps it on the bar. A view choice kept
         in this browser only; it changes nothing about who can open what. -->
    <div class="dropdown employee-tabs-more">
        <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" id="empTabsMoreBtn" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">
            <span id="empTabsMoreLabel">More</span>
        </button>
        <div class="dropdown-menu dropdown-menu-end p-2" id="empTabsMore">
            <div class="small text-muted px-1 mb-1">Tick to keep on the bar</div>
            <div id="empTabsMoreList"></div>
            <hr class="dropdown-divider">
            <div class="d-flex justify-content-between px-1">
                <button type="button" class="btn btn-sm btn-link p-0 text-decoration-none" id="empTabsAll">Show all</button>
                <button type="button" class="btn btn-sm btn-link p-0 text-decoration-none" id="empTabsReset">Default</button>
            </div>
        </div>
    </div>
    </div>

    <div class="tab-content">
        <!-- Overview -->
        <div class="tab-pane fade show active" id="tab-overview">
            <?php 
            $overviewLeaveBalance = 0;
            if (isset($balances) && is_array($balances)) {
                foreach ($balances as $lb) {
                    $typeName = strtolower(trim($lb['type_name'] ?? ''));
                    if (strpos($typeName, 'annual') !== false && strpos($typeName, 'sick') === false) {
                        $overviewLeaveBalance += (float)($lb['closing'] ?? 0);
                    }
                }
            }
            ?>
            <div class="row g-3 mt-1">
                <div class="col-sm-6 col-xl-3">
                    <div class="card stat-card">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-start">
                                <div class="stat-icon"><i class="bi bi-clock-history"></i></div>
                                <div class="btn-group btn-group-sm" role="group" aria-label="Date range selector">
                                    <input type="radio" class="btn-check" name="hoursDateRange" id="hoursCurrentMonth" value="current_month" <?= $overviewDateRange === 'current_month' ? 'checked' : '' ?> onchange="changeOverviewDateRange(this.value)">
                                    <label class="btn btn-outline-primary" for="hoursCurrentMonth">This</label>
                                    <input type="radio" class="btn-check" name="hoursDateRange" id="hoursLastMonth" value="last_month" <?= $overviewDateRange === 'last_month' ? 'checked' : '' ?> onchange="changeOverviewDateRange(this.value)">
                                    <label class="btn btn-outline-primary" for="hoursLastMonth">Last</label>
                                </div>
                            </div>
                            <div class="stat-label">Hours Worked</div>
                            <div class="stat-value text-primary">
                                <?= number_format($hoursThisMonth, 1) ?>
                                <?php if ($hoursTrendDirection && $hoursPreviousPeriod > 0): ?>
                                    <span class="<?= $hoursTrendClass ?> fs-6" title="Compared to previous period: <?= number_format($hoursPreviousPeriod, 1) ?> hours">
                                        <?= $hoursTrendDirection ?> <?= number_format(abs($hoursTrend), 1) ?>%
                                    </span>
                                <?php endif; ?>
                            </div>
                            <div class="stat-meta">
                                <?= htmlspecialchars($hoursDateLabel) ?>
                                <?php if ($hoursPreviousPeriod > 0): ?>
                                    <br>Previous: <?= number_format($hoursPreviousPeriod, 1) ?> hrs
                                <?php endif; ?>
                            </div>
                            <div class="mt-auto pt-3">
                                <button type="button" class="btn btn-sm btn-outline-primary" onclick="switchToTab('tab-performance')">View Details</button>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-sm-6 col-xl-3">
                    <div class="card stat-card">
                        <div class="card-body">
                            <div class="stat-icon"><i class="bi bi-calendar2-check"></i></div>
                            <div class="stat-label">
                                Leave Balance
                                <i class="bi bi-info-circle ms-1" data-bs-toggle="tooltip" data-bs-placement="top" title="Annual Leave balance only (Sick Leave excluded)"></i>
                            </div>
                            <div class="stat-value text-info"><?= number_format($overviewLeaveBalance, 1) ?><span class="fs-6"> days</span></div>
                            <div class="stat-meta">Available annual leave balance</div>
                            <div class="mt-auto pt-3">
                                <button type="button" class="btn btn-sm btn-outline-info" onclick="switchToTab('tab-leave')">View Details</button>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-sm-6 col-xl-3">
                    <div class="card stat-card">
                        <div class="card-body">
                            <div class="stat-icon"><i class="bi bi-hourglass-split"></i></div>
                            <div class="stat-label">
                                Pending Requests
                                <i class="bi bi-info-circle ms-1" data-bs-toggle="tooltip" data-bs-placement="top" title="Total pending leave and cash advance requests awaiting approval"></i>
                            </div>
                            <div class="stat-value text-warning"><?= $pendingLeaveRequests + $pendingCashAdvanceRequests ?></div>
                            <div class="stat-meta">
                                <a href="#" onclick="event.preventDefault(); switchToTab('tab-leave'); return false;" class="text-decoration-none text-warning"><?= $pendingLeaveRequests ?> Leave</a>
                                <span class="text-muted mx-1">/</span>
                                <a href="#" onclick="event.preventDefault(); switchToTab('tab-cashadv'); return false;" class="text-decoration-none text-warning"><?= $pendingCashAdvanceRequests ?> Cash Advance</a>
                            </div>
                            <div class="mt-auto pt-3">
                                <button type="button" class="btn btn-sm btn-outline-warning" onclick="switchToTab('tab-leave')">Review Requests</button>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-sm-6 col-xl-3">
                    <div class="card stat-card">
                        <div class="card-body">
                            <div class="stat-icon"><i class="bi bi-file-earmark-medical"></i></div>
                            <div class="stat-label">
                                Docs Expiring Soon
                                <i class="bi bi-info-circle ms-1" data-bs-toggle="tooltip" data-bs-placement="top" title="Documents expiring within the next 30 days"></i>
                            </div>
                            <div class="stat-value <?= $expiringDocsCount > 0 ? 'text-danger' : 'text-success' ?>"><?= $expiringDocsCount ?></div>
                            <div class="stat-meta"><?= $expiringDocsCount > 0 ? 'Next 30 days' : 'All documents up to date' ?></div>
                            <div class="mt-auto pt-3">
                                <button type="button" class="btn btn-sm <?= $expiringDocsCount > 0 ? 'btn-outline-danger' : 'btn-outline-secondary' ?>" onclick="switchToTab('tab-docs')">
                                    <?= $expiringDocsCount > 0 ? 'Review' : 'View Docs' ?>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <?php
            /* Required documents: at least one of each type in Documents, any date. */
            $requiredDocsTotal = count($requiredDocs);
            $requiredDocsComplete = $requiredDocsPresent === $requiredDocsTotal;
            // Green: all present. Orange: the rest have a reason. Red: one is missing with no reason.
            $requiredDocsUnexplained = count(array_filter($requiredDocs, static fn($r) => $r['state'] === 'missing'));
            $requiredDocsBadge = $requiredDocsComplete ? 'success' : ($requiredDocsUnexplained ? 'danger' : 'warning');
            ?>
            <div class="row g-3 mt-1">
                <div class="col-12">
                    <div class="card panel-card" id="required-docs">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-start mb-3">
                                <div>
                                    <h6 class="card-title mb-1">Required documents</h6>
                                    <div class="stat-meta">Quick check if Passport, Visa, Labor Card, Contract and National ID are found, and when they expire.</div>
                                </div>
                                <div class="d-flex align-items-center gap-2">
                                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="switchToTab('tab-docs')">
                                        <i class="bi bi-folder2-open me-1"></i>View documents
                                    </button>
                                    <span class="badge px-3 py-2 bg-<?= $requiredDocsBadge ?>-subtle text-<?= $requiredDocsBadge ?>-emphasis border border-<?= $requiredDocsBadge ?>-subtle">
                                        <?= (int)$requiredDocsPresent ?> / <?= (int)$requiredDocsTotal ?>
                                    </span>
                                </div>
                            </div>

                            <?php if ($reqdoc_msg): ?><div class="alert alert-success py-2 small"><?= htmlspecialchars($reqdoc_msg) ?></div><?php endif; ?>
                            <?php if ($reqdoc_err): ?><div class="alert alert-danger py-2 small"><?= htmlspecialchars($reqdoc_err) ?></div><?php endif; ?>

                            <?php
                              // Uploaded documents that need renewing: expired first, then expiring soon.
                              $renewDocs = [];
                              foreach (['expired', 'expiring'] as $renewState) {
                                foreach ($requiredDocsExpiry as $rType => $rCell) {
                                  if ($rCell['state'] === $renewState) { $renewDocs[$rType] = $rCell; }
                                }
                              }
                            ?>
                            <?php if ($requiredDocsComplete && !$renewDocs): ?>
                                <div class="text-success"><i class="bi bi-check-circle me-1"></i>All required documents present and valid.</div>
                            <?php elseif ($requiredDocsComplete): ?>
                                <div class="text-success mb-2"><i class="bi bi-check-circle me-1"></i>All required documents uploaded. <?= count($renewDocs) ?> need<?= count($renewDocs) === 1 ? 's' : '' ?> renewing:</div>
                            <?php endif; ?>

                            <?php foreach ($renewDocs as $rType => $rCell):
                              $rLabel = HR_REQUIRED_DOC_LABELS[$rType];
                              $rDate = date('d M Y', strtotime($rCell['expires_at']));
                              $rExpired = $rCell['state'] === 'expired';
                              $rDays = (int)(new DateTime('today'))->diff(new DateTime($rCell['expires_at']))->format('%r%a');
                              $rWhen = $rExpired
                                ? ($rDays === -1 ? '1 day ago' : abs($rDays) . ' days ago')
                                : ($rDays === 0 ? 'today' : ($rDays === 1 ? 'in 1 day' : 'in ' . $rDays . ' days'));
                            ?>
                                <div class="border rounded p-2 mb-2 <?= $rExpired ? 'border-danger bg-danger-subtle' : 'border-warning bg-warning-subtle' ?>">
                                    <div class="d-flex flex-wrap align-items-center gap-2">
                                        <i class="bi <?= $rExpired ? 'bi-exclamation-triangle-fill text-danger' : 'bi-clock-history text-warning-emphasis' ?>"></i>
                                        <strong><?= htmlspecialchars($rLabel) ?></strong>
                                        <span class="<?= $rExpired ? 'text-danger fw-semibold' : 'text-warning-emphasis fw-semibold' ?>">
                                            <?= $rExpired ? 'EXPIRED on ' . $rDate : 'expires on ' . $rDate ?> (<?= $rWhen ?>)
                                        </span>
                                        <span class="flex-grow-1 small text-muted">
                                            —
                                            <?php if ($workerReadOnly): ?>
                                                <?= $rExpired ? 'please renew it and hand the new copy to HR.' : 'please start the renewal and hand the new copy to HR.' ?>
                                            <?php else: ?>
                                                <?= $rExpired ? 'renew it and upload the new copy.' : 'start the renewal and upload the new copy when ready.' ?>
                                            <?php endif; ?>
                                        </span>
                                        <?php if (!$workerReadOnly): ?>
                                            <button type="button" class="btn btn-sm <?= $rExpired ? 'btn-danger' : 'btn-outline-primary' ?>" data-bs-toggle="modal" data-bs-target="#docModal"
                                                    title="Adds the renewed <?= htmlspecialchars($rLabel) ?> as a new copy. The current one stays on file."
                                                    onclick="newDoc(); document.getElementById('doc_type').value = <?= htmlspecialchars(json_encode($rType), ENT_QUOTES) ?>; if (window.hrExpiryRuleSync) hrExpiryRuleSync();">
                                                <i class="bi bi-plus-lg me-1"></i>Add renewed <?= htmlspecialchars($rLabel) ?>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>

                            <?php if (!$requiredDocsComplete): ?>
                                <?php foreach ($requiredDocs as $rd): if ($rd['present']) continue;
                                    $rdKey = 'reqdoc-' . preg_replace('/[^a-z0-9]/', '', strtolower($rd['type'])); ?>
                                    <?php $rdExplained = $rd['state'] === 'explained'; ?>
                                    <div class="border rounded p-2 mb-2 <?= $rdExplained ? 'border-warning-subtle bg-warning-subtle' : 'border-danger-subtle' ?>">
                                        <div class="d-flex flex-wrap align-items-center gap-2">
                                            <?php if ($rdExplained): ?>
                                                <i class="bi bi-exclamation-circle-fill text-warning"></i>
                                                <strong><?= htmlspecialchars(HR_REQUIRED_DOC_LABELS[$rd['type']] ?? $rd['type']) ?></strong>
                                                <span class="text-muted">not on file, reason given</span>
                                            <?php else: ?>
                                                <i class="bi bi-x-circle-fill text-danger"></i>
                                                <strong><?= htmlspecialchars(HR_REQUIRED_DOC_LABELS[$rd['type']] ?? $rd['type']) ?></strong>
                                                <span class="text-danger">missing</span>
                                            <?php endif; ?>
                                            <span class="flex-grow-1 small">
                                                <?php if ($rd['reason'] !== ''): ?>
                                                    — <?= htmlspecialchars($rd['reason']) ?>
                                                    <span class="text-muted">
                                                        (<?= $rd['updated_by_name'] !== '' ? htmlspecialchars($rd['updated_by_name']) . ', ' : '' ?><?= htmlspecialchars(date('d M Y', strtotime($rd['updated_at']))) ?>)
                                                    </span>
                                                <?php else: ?>
                                                    <span class="text-muted fst-italic">— no reason given</span>
                                                <?php endif; ?>
                                            </span>
                                            <?php if (!$workerReadOnly): ?>
                                                <?php if ($requiredDocsNotesReady): ?>
                                                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#<?= $rdKey ?>">
                                                        <?= $rd['reason'] !== '' ? 'Edit reason' : 'Add reason' ?>
                                                    </button>
                                                <?php endif; ?>
                                                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#docModal"
                                                        onclick="newDoc(); document.getElementById('doc_type').value = <?= htmlspecialchars(json_encode($rd['type']), ENT_QUOTES) ?>; if (window.hrExpiryRuleSync) hrExpiryRuleSync();">
                                                    <i class="bi bi-upload me-1"></i>Upload
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                        <?php if (!$workerReadOnly && $requiredDocsNotesReady): ?>
                                            <form method="post" class="collapse mt-2" id="<?= $rdKey ?>">
                                                <?php csrf_field(); ?>
                                                <input type="hidden" name="save_required_doc_reason" value="1">
                                                <input type="hidden" name="doc_type" value="<?= htmlspecialchars($rd['type']) ?>">
                                                <div class="input-group input-group-sm">
                                                    <input type="text" name="reason" class="form-control" maxlength="<?= (int)HR_REQUIRED_DOC_REASON_MAX ?>"
                                                           value="<?= htmlspecialchars($rd['reason']) ?>" placeholder="Why is the <?= htmlspecialchars(HR_REQUIRED_DOC_LABELS[$rd['type']] ?? $rd['type']) ?> missing? Leave empty to remove the reason.">
                                                    <button class="btn btn-primary">Save</button>
                                                </div>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>

                            <div class="d-flex flex-wrap gap-2 mt-2">
                                <?php foreach ($requiredDocs as $rd):
                                    // Valid ones only; expired and expiring are listed above with what to do.
                                    $vCell = $requiredDocsExpiry[$rd['type']] ?? null;
                                    if (!$rd['present'] || ($vCell && $vCell['state'] !== 'valid')) continue; ?>
                                    <button type="button" class="badge bg-success-subtle text-success-emphasis border border-success-subtle px-2 py-1"
                                            onclick="switchToTab('tab-docs')" title="Open Documents">
                                        <i class="bi bi-check-circle me-1"></i><?= htmlspecialchars(HR_REQUIRED_DOC_LABELS[$rd['type']] ?? $rd['type']) ?>
                                        <span class="fw-normal">· <?= !empty($vCell['expires_at']) ? 'Valid Till ' . htmlspecialchars(date('d M Y', strtotime($vCell['expires_at']))) : 'Uploaded' ?></span>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <?php if ($canManageOpsPin): ?>
            <?php
            /* The staff app PIN. Read-only about the PIN itself — the value is
               never recoverable, only replaceable. */
            $opsPinUserId  = (int)($emp['user_id'] ?? 0);
            $opsPinReady   = ops_pin_table_ready($conn);
            $opsPinStatus  = ($opsPinReady && $opsPinUserId > 0) ? ops_pin_status($conn, $opsPinUserId) : null;
            // No login is not a blocker: saving a PIN creates one. Say so, so
            // the extra account in the flash message is expected rather than a
            // surprise. A user_id pointing at a deleted account counts as none.
            $opsPinNeedsLogin = !hr_employee_has_login($conn, $opsPinUserId);
            ?>
            <div class="row g-3 mt-1">
                <div class="col-12">
                    <div class="card panel-card">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-start mb-3">
                                <div>
                                    <h6 class="card-title mb-1">Mobile App PIN</h6>
                                    <div class="stat-meta">The <?= (int)ops_pin_length() ?> digits this employee types to sign in to the company mobile apps — one PIN for all of them.</div>
                                </div>
                                <span class="stat-icon mb-0"><i class="bi bi-phone"></i></span>
                            </div>

                            <?php if (!$opsPinReady): ?>
                                <div class="alert alert-warning mb-0 py-2 small">
                                    Staff app PINs are not set up on this server yet. Run <code>migrations/ops_staff_pin.sql</code>.
                                </div>
                            <?php elseif (!ops_pin_configured()): ?>
                                <div class="alert alert-warning mb-0 py-2 small">
                                    Staff app PINs are switched off. Ask IT to set <code>OPS_MOBILE_PIN_SECRET</code> before handing any out.
                                </div>
                            <?php elseif ($opsPinStatus): ?>
                                <div class="d-flex flex-wrap align-items-center gap-3">
                                    <span class="badge bg-success-subtle text-success-emphasis border border-success-subtle px-3 py-2">
                                        <i class="bi bi-check-circle me-1"></i>PIN active
                                    </span>
                                    <span class="stat-meta">
                                        Set <?= htmlspecialchars(date('d M Y', strtotime((string)$opsPinStatus['set_at']))) ?>
                                        <?php if (!empty($opsPinStatus['set_by_name'])): ?>
                                            by <?= htmlspecialchars((string)$opsPinStatus['set_by_name']) ?>
                                        <?php endif; ?>
                                    </span>
                                    <div class="ms-auto d-flex gap-2">
                                        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#opsPinModal">
                                            <i class="bi bi-arrow-repeat me-1"></i>Change PIN
                                        </button>
                                        <form method="post" action="employee_pin_save" class="d-inline m-0"
                                              onsubmit="return confirm('Remove this PIN? Their phone will be signed out and they will not be able to open the app until a new PIN is set.');">
                                            <?php csrf_field(); ?>
                                            <input type="hidden" name="employee_id" value="<?= (int)$emp['id'] ?>">
                                            <input type="hidden" name="remove_pin" value="1">
                                            <button class="btn btn-sm btn-outline-danger"><i class="bi bi-x-circle me-1"></i>Remove</button>
                                        </form>
                                    </div>
                                </div>
                                <div class="stat-meta mt-2">
                                    A PIN cannot be looked up — if it is forgotten, set a new one.
                                </div>
                            <?php else: ?>
                                <div class="d-flex flex-wrap align-items-center gap-3">
                                    <span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle px-3 py-2">
                                        <i class="bi bi-dash-circle me-1"></i>No PIN yet
                                    </span>
                                    <span class="stat-meta">This employee cannot sign in to the company mobile apps.</span>
                                    <div class="ms-auto">
                                        <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#opsPinModal">
                                            <i class="bi bi-key me-1"></i>Set PIN
                                        </button>
                                    </div>
                                </div>
                                <?php if ($opsPinNeedsLogin): ?>
                                <div class="stat-meta mt-2">
                                    They have no system login yet — saving a PIN creates one for them, and its
                                    username and temporary password are shown once here afterwards.
                                </div>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php if (fleet_tables_ready($conn)):
                                /* Which apps the PIN opens. Both are open to anyone with
                                   a PIN (Driver since 2026-09-28). */ ?>
                                <hr class="my-3">
                                <div class="d-flex flex-wrap align-items-center gap-3">
                                    <div>
                                        <div class="fw-semibold">Driver app
                                            <span class="badge bg-success-subtle text-success-emphasis border border-success-subtle ms-1">Everyone with a PIN</span>
                                        </div>
                                        <div class="stat-meta">Anyone with a PIN can sign in to the Driver app and record vehicle trips.</div>
                                    </div>
                                </div>
                                <?php
                                /* Purchase and Store, in the staff app (api/mobile/purchase,
                                   api/mobile/store). Off until switched on here. */
                                $staffAppSwitches = [
                                    'purchase' => ['Purchase', 'bi-cart-check', 'The Purchase button in the staff app: they record what they buy, cash at a shop or ordered from a supplier, with a photo of the bill.'],
                                    'store' => ['Store', 'bi-box-seam', 'The Store button in the staff app: the store keeper records goods in, goods out, moves between stores and count corrections.'],
                                    'bills' => ['Bills', 'bi-receipt', 'The Bills button in the staff app: they hand bills or money to each other, accept or reject them, and keep them. On for everyone with a PIN unless turned off here; only people with Bills on can be given a bill.'],
                                    'moves' => ['ARS', 'bi-building', 'The ARS button in the staff app: add a new booking with the guest ID, and do the move-in / move-out checklist with photos and videos. All of it is saved in saifsys. Off for everyone until switched on here.'],
                                    'moves_confirm' => ['ARS · Confirm bookings', 'bi-check2-circle', 'Lets them confirm a pending booking in the ARS part of the staff app. Confirming posts the booking to accounting, the same as the Confirm button on the booking page. Needs ARS above to be on. Off until switched on here.'],
                                ];
                                foreach ($staffAppSwitches as $switchApp => [$switchLabel, $switchIcon, $switchHint]):
                                    $switchOn = $opsPinUserId > 0 && fleet_app_access_has($conn, $opsPinUserId, $switchApp);
                                ?>
                                <div class="d-flex flex-wrap align-items-center gap-3 mt-3">
                                    <div>
                                        <div class="fw-semibold"><?= htmlspecialchars($switchLabel) ?>
                                            <?php if ($switchOn): ?>
                                                <span class="badge bg-success-subtle text-success-emphasis border border-success-subtle ms-1">On</span>
                                            <?php else: ?>
                                                <span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle ms-1">Off</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="stat-meta"><?= htmlspecialchars($switchHint) ?></div>
                                    </div>
                                    <?php if ($opsPinUserId > 0): ?>
                                    <form method="post" action="employee_app_access_save.php" class="ms-auto m-0">
                                        <?php csrf_field(); ?>
                                        <input type="hidden" name="employee_id" value="<?= (int)$emp['id'] ?>">
                                        <input type="hidden" name="app" value="<?= htmlspecialchars($switchApp) ?>">
                                        <input type="hidden" name="allowed" value="<?= $switchOn ? '0' : '1' ?>">
                                        <button class="btn btn-sm <?= $switchOn ? 'btn-outline-danger' : 'btn-outline-primary' ?>">
                                            <i class="bi <?= $switchOn ? 'bi-x-circle' : htmlspecialchars($switchIcon) ?> me-1"></i><?= $switchOn ? 'Turn off' : 'Turn on' ?>
                                        </button>
                                    </form>
                                    <?php else: ?>
                                    <span class="stat-meta ms-auto">Set a PIN first.</span>
                                    <?php endif; ?>
                                </div>
                                <?php endforeach; ?>
                            <?php endif; ?>

                            <?php
                            /* Check-in reminders (web push, see ops_attendance_reminder.php).
                               Off until someone turns it on: the person in the staff app
                               (Settings), or Owner, Admin and HR here. Both change the same
                               setting. The phone
                               itself must still allow notifications in the staff app. */
                            $remReady   = ops_reminder_ready($conn);
                            $remCurrent = hr_employee_is_current_status($emp['status'] ?? null);
                            $remSet     = ops_reminder_settings($conn, (int)$emp['id']);
                            $remStatus  = ($remReady && $opsPinUserId > 0) ? ops_reminder_status($conn, $opsPinUserId) : null;
                            $remKinds   = ['not_checked_in' => 'Attendance not recorded', 'no_check_out' => 'Check-out missing'];
                            ?>
                            <hr class="my-3">
                            <div id="checkin-reminders">
                                <div class="fw-semibold"><i class="bi bi-bell me-1"></i>Check-out reminder
                                    <?php if (!$remReady): ?>
                                        <span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle ms-1">Not available yet</span>
                                    <?php elseif (!$remCurrent): ?>
                                        <span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle ms-1">Not a current employee</span>
                                    <?php elseif ($remSet['enabled']): ?>
                                        <span class="badge bg-success-subtle text-success-emphasis border border-success-subtle ms-1">On at <?= htmlspecialchars($remSet['time']) ?></span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle ms-1">Off</span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($rem_msg !== ''): ?><div class="small text-success mt-1"><?= htmlspecialchars($rem_msg) ?></div><?php endif; ?>
                                <?php if ($rem_err !== ''): ?><div class="small text-danger mt-1"><?= htmlspecialchars($rem_err) ?></div><?php endif; ?>
                                <?php if (!$remReady): ?>
                                    <div class="stat-meta">Reminders are not set up on this server yet.</div>
                                <?php elseif (!$remCurrent): ?>
                                    <div class="stat-meta">Reminders are only sent to current employees.</div>
                                <?php else: ?>
                                    <?php if ($canManageOpsPin): ?>
                                        <form method="post" class="d-flex flex-wrap align-items-center gap-2 mt-2">
                                            <?php csrf_field(); ?>
                                            <input type="hidden" name="save_reminder" value="1">
                                            <div class="form-check form-switch m-0">
                                                <input class="form-check-input" type="checkbox" role="switch" id="remEnabled" name="reminder_enabled" value="1" <?= $remSet['enabled'] ? 'checked' : '' ?>>
                                                <label class="form-check-label small" for="remEnabled">On</label>
                                            </div>
                                            <input type="time" name="reminder_time" class="form-control form-control-sm" style="width:auto" value="<?= htmlspecialchars($remSet['time']) ?>">
                                            <button type="submit" class="btn btn-sm btn-primary">Save</button>
                                            <span class="stat-meta">Dubai time. The employee can also set this in the staff app (Settings).</span>
                                        </form>
                                    <?php endif; ?>
                                    <?php if (!$opsPinStatus): ?>
                                        <div class="stat-meta mt-1">Sent through the staff app, which needs a PIN to sign in.</div>
                                    <?php elseif (empty($remStatus['phones'])): ?>
                                        <div class="stat-meta mt-1">No phone yet: it arrives once they turn the reminder on in the staff app (Settings).</div>
                                    <?php else: ?>
                                        <?php foreach ($remStatus['phones'] as $ph): ?>
                                            <div class="stat-meta mt-1">
                                                Phone: <?= htmlspecialchars($ph['device']) ?>
                                                <?php if ($ph['last_seen']): ?> · last opened <?= htmlspecialchars(date('j M', strtotime((string)$ph['last_seen']))) ?><?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <?php if ($remStatus && $remStatus['last']): $rl = $remStatus['last']; ?>
                                    <div class="stat-meta mt-1">
                                        Last reminder: <?= htmlspecialchars(date('j M', strtotime((string)$rl['work_date']))) ?>,
                                        "<?= htmlspecialchars($remKinds[$rl['kind']] ?? $rl['kind']) ?>" —
                                        <?php if ((int)$rl['delivered'] > 0): ?>
                                            <span class="text-success">delivered</span>
                                        <?php elseif ((int)$rl['phones'] > 0): ?>
                                            <span class="text-danger">not delivered</span>
                                        <?php else: ?>
                                            <span class="text-muted">no phone to send to</span>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <?php if ($opsPinReady && ops_pin_configured()): ?>
            <div class="modal fade" id="opsPinModal" tabindex="-1" aria-hidden="true">
              <div class="modal-dialog modal-dialog-centered">
                <form class="modal-content" method="post" action="employee_pin_save" autocomplete="off">
                  <?php csrf_field(); ?>
                  <input type="hidden" name="employee_id" value="<?= (int)$emp['id'] ?>">
                  <div class="modal-header">
                    <h5 class="modal-title"><?= $opsPinStatus ? 'Change' : 'Set' ?> Mobile App PIN</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                  </div>
                  <div class="modal-body">
                    <p class="text-muted small">
                      For <strong><?= htmlspecialchars($emp['full_name'] ?: $emp['employee_code']) ?></strong>.
                      <?php if ($opsPinStatus): ?>
                        Saving replaces the old PIN and signs their phone out.
                      <?php elseif ($opsPinNeedsLogin): ?>
                        Saving also creates their system login — you will see the username and a
                        temporary password once, on the next screen.
                      <?php endif; ?>
                    </p>
                    <div class="mb-3">
                      <label class="form-label" for="opsPinInput">New PIN</label>
                      <input class="form-control form-control-lg text-center" id="opsPinInput" name="pin"
                             type="text" inputmode="numeric" pattern="\d{<?= (int)ops_pin_length() ?>}"
                             maxlength="<?= (int)ops_pin_length() ?>" required autocomplete="off"
                             style="letter-spacing:.7rem; font-weight:700;">
                    </div>
                    <div class="mb-3">
                      <label class="form-label" for="opsPinConfirm">Type it again</label>
                      <input class="form-control form-control-lg text-center" id="opsPinConfirm" name="pin_confirm"
                             type="text" inputmode="numeric" pattern="\d{<?= (int)ops_pin_length() ?>}"
                             maxlength="<?= (int)ops_pin_length() ?>" required autocomplete="off"
                             style="letter-spacing:.7rem; font-weight:700;">
                    </div>
                    <div class="alert alert-info py-2 small mb-0">
                      No two employees may share a PIN. Write it down before you save —
                      it cannot be looked up again, only replaced.
                    </div>
                  </div>
                  <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button class="btn btn-primary">Save PIN</button>
                  </div>
                </form>
              </div>
            </div>
            <script>
            (function () {
              // Digits only, and nothing to correct after the fact — a stray
              // letter here becomes a PIN the person cannot type on a phone
              // keypad, and they find that out standing in a stairwell.
              document.querySelectorAll('#opsPinInput, #opsPinConfirm').forEach(function (input) {
                input.addEventListener('input', function () {
                  this.value = this.value.replace(/\D/g, '').slice(0, <?= (int)ops_pin_length() ?>);
                });
              });
            })();
            </script>
            <?php endif; ?>
            <?php endif; ?>

            <div class="row g-3 mt-1">
                <div class="col-lg-4">
                    <div class="card panel-card">
                        <div class="card-body d-flex flex-column">
                            <div class="d-flex justify-content-between align-items-start mb-3">
                                <h6 class="card-title mb-0">Attendance Streak</h6>
                                <span class="stat-icon mb-0"><i class="bi bi-calendar-check"></i></span>
                            </div>
                            <div class="stat-value"><?= $attendanceStreak ?><span class="fs-6"> days</span></div>
                            <div class="stat-meta">Consecutive days present</div>
                            <?php if ($bestAttendanceStreak > $attendanceStreak): ?>
                            <div class="stat-meta mt-2"><i class="bi bi-trophy me-1"></i>Best streak: <?= $bestAttendanceStreak ?> days</div>
                            <?php endif; ?>
                            <div class="mt-auto pt-3">
                                <button type="button" class="btn btn-sm btn-outline-primary" onclick="switchToTab('tab-attendance')">View Attendance</button>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-lg-4">
                    <div class="card panel-card">
                        <div class="card-body d-flex flex-column">
                            <h6 class="card-title mb-3">Upcoming Events</h6>
                            <?php if (empty($upcomingEvents)): ?>
                                <div class="empty-state">
                                    <i class="bi bi-calendar2"></i>
                                    No upcoming events
                                </div>
                            <?php else: ?>
                            <div class="panel-list">
                                <?php foreach (array_slice($upcomingEvents, 0, 3) as $event): 
                                    $eventDate = new DateTime($event['date']);
                                    $daysText = $event['days'] == 0 ? 'Today' : ($event['days'] == 1 ? 'Tomorrow' : $event['days'] . ' days');
                                ?>
                                <div class="panel-list-item">
                                    <div class="d-flex align-items-start gap-2">
                                        <i class="bi <?= $event['icon'] ?> text-<?= $event['color'] ?> mt-1"></i>
                                        <div class="min-w-0">
                                            <div class="fw-semibold small"><?= htmlspecialchars($event['title']) ?></div>
                                            <div class="text-muted small">
                                                <?php if ($event['type'] === 'leave' && isset($event['date_from']) && isset($event['date_to'])): ?>
                                                    <?php 
                                                    $fromDate = new DateTime($event['date_from']);
                                                    $toDate = new DateTime($event['date_to']);
                                                    echo $fromDate->format('M j') . ' - ' . $toDate->format('M j, Y');
                                                    if (isset($event['days_count']) && $event['days_count'] > 0) {
                                                        echo ' (' . $event['days_count'] . ' day' . ($event['days_count'] > 1 ? 's' : '') . ')';
                                                    }
                                                    ?> &middot; <?= $daysText ?>
                                                <?php else: ?>
                                                    <?= $eventDate->format('M j, Y') ?> &middot; <?= $daysText ?>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                            <?php endif; ?>
                            <?php if (count($upcomingEvents) > 3): ?>
                            <div class="mt-auto pt-3">
                                <button type="button" class="btn btn-sm btn-outline-info" onclick="switchToTab('tab-leave')">View All</button>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="col-lg-4">
                    <div class="card panel-card">
                        <div class="card-body d-flex flex-column">
                            <h6 class="card-title mb-3">Recent Activity</h6>
                            <?php 
                            $recentActivities = array_slice($activityLog, 0, 3);
                            if (empty($recentActivities)): ?>
                                <div class="empty-state">
                                    <i class="bi bi-activity"></i>
                                    No recent activity
                                </div>
                            <?php else: ?>
                            <div class="panel-list">
                                <?php foreach ($recentActivities as $act): 
                                    $actTime = new DateTime($act['created_at']);
                                    $now = new DateTime();
                                    $diff = $now->diff($actTime);
                                    $timeAgo = '';
                                    if ($diff->days > 7) {
                                        $timeAgo = $actTime->format('M j');
                                    } elseif ($diff->days > 0) {
                                        $timeAgo = $diff->days . ' day' . ($diff->days > 1 ? 's' : '') . ' ago';
                                    } elseif ($diff->h > 0) {
                                        $timeAgo = $diff->h . ' hour' . ($diff->h > 1 ? 's' : '') . ' ago';
                                    } elseif ($diff->i > 0) {
                                        $timeAgo = $diff->i . ' minute' . ($diff->i > 1 ? 's' : '') . ' ago';
                                    } else {
                                        $timeAgo = 'Just now';
                                    }

                                    $actionIcon = 'bi-circle';
                                    $actionColor = 'secondary';
                                    $actionTypeLower = strtolower($act['action_type'] ?? '');
                                    if (strpos($actionTypeLower, 'login') !== false) {
                                        $actionIcon = 'bi-box-arrow-in-right';
                                        $actionColor = 'success';
                                    } elseif (strpos($actionTypeLower, 'logout') !== false) {
                                        $actionIcon = 'bi-box-arrow-right';
                                        $actionColor = 'secondary';
                                    } elseif (strpos($actionTypeLower, 'leave') !== false) {
                                        $actionIcon = 'bi-calendar-event';
                                        $actionColor = 'info';
                                    } elseif (strpos($actionTypeLower, 'cash') !== false) {
                                        $actionIcon = 'bi-cash-coin';
                                        $actionColor = 'warning';
                                    } elseif (strpos($actionTypeLower, 'contact') !== false) {
                                        $actionIcon = 'bi-person-plus';
                                        $actionColor = 'primary';
                                    } elseif (strpos($actionTypeLower, 'document') !== false) {
                                        $actionIcon = 'bi-file-earmark';
                                        $actionColor = 'info';
                                    }
                                ?>
                                <div class="panel-list-item">
                                    <div class="d-flex align-items-start gap-2">
                                        <i class="bi <?= $actionIcon ?> text-<?= $actionColor ?> mt-1"></i>
                                        <div class="flex-grow-1 min-w-0">
                                            <div class="fw-semibold small"><?= htmlspecialchars($act['action_type']) ?></div>
                                            <div class="text-muted small"><?= htmlspecialchars($act['action_description'] ?: '—') ?></div>
                                        </div>
                                        <div class="text-muted small text-nowrap"><?= $timeAgo ?></div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                            <?php endif; ?>
                            <div class="mt-auto pt-3">
                                <button type="button" class="btn btn-sm btn-outline-primary" onclick="switchToTab('tab-activity')">View Full Log</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card mt-3">
                <div class="card-body">
                    <div class="section-toolbar mt-0">
                        <h6 class="mb-0">Quick Actions</h6>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <button type="button" class="btn btn-outline-primary btn-sm" onclick="switchToTab('tab-leave')">
                            <i class="bi bi-calendar-event me-1"></i>Request Leave
                        </button>
                        <button type="button" class="btn btn-outline-primary btn-sm" onclick="switchToTab('tab-cashadv')">
                            <i class="bi bi-cash-coin me-1"></i>Request Cash Advance
                        </button>
                        <?php if (!empty($payslipRows)): ?>
                        <button type="button" class="btn btn-outline-success btn-sm" onclick="switchToTab('tab-payslips')">
                            <i class="bi bi-receipt me-1"></i>View Latest Payslip
                        </button>
                        <?php endif; ?>
                        <button type="button" class="btn btn-outline-info btn-sm" onclick="switchToTab('tab-schedule')">
                            <i class="bi bi-calendar-week me-1"></i>View Schedule
                        </button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="switchToTab('tab-docs')">
                            <i class="bi bi-file-earmark-text me-1"></i>View Documents
                        </button>
                        <?php if (!$workerReadOnly): ?>
                        <a href="employee_edit.php?id=<?= (int)$emp['id'] ?>" class="btn btn-outline-warning btn-sm">
                            <i class="bi bi-pencil me-1"></i>Edit Profile
                        </a>
                        <?php endif; ?>
                        <button type="button" class="btn btn-outline-dark btn-sm" onclick="window.print()">
                            <i class="bi bi-printer me-1"></i>Print Profile
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Documents -->
        <div class="tab-pane fade" id="tab-docs">
            <div class="d-flex justify-content-between align-items-center mt-3">
                <h6 class="mb-0">Documents</h6>
                <div class="d-flex align-items-center gap-2">
                    <div class="btn-group btn-group-sm dv-view-toggle" role="group" aria-label="Documents view">
                        <button type="button" class="btn btn-outline-secondary active" data-dv-view="cards"><i class="bi bi-grid-3x2-gap me-1"></i>Cards</button>
                        <button type="button" class="btn btn-outline-secondary" data-dv-view="list"><i class="bi bi-list-ul me-1"></i>List</button>
                    </div>
                    <?php if (!$workerReadOnly): ?>
                    <button class="btn btn-success btn-sm" data-bs-toggle="modal" data-bs-target="#docModal" onclick="newDoc()">+ Add Document</button>
                    <?php else: ?>
                        <span class="text-muted small">View only</span>
                    <?php endif; ?>
                </div>
            </div>

            <?php
            /* Documents as cards: the five required types first (always shown,
               missing ones as dashed cards), then any other documents. Copies of a
               type sit together (an ID's front and back). Copies replaced by a
               newer dated one go under "Previous copies". Status uses the same
               rules as the Employees list and the Overview card. */
            $dvTypeNames = [];
            try {
                foreach ($conn->query("SELECT id, name FROM document_types") as $dvT) {
                    $dvTypeNames[(int)$dvT['id']] = (string)$dvT['name'];
                }
            } catch (Throwable $e) {
                $dvTypeNames = [];
            }
            $dvIdToReq = array_flip(HR_REQUIRED_DOC_TYPES);
            $dvGroups = [];                       // key => list of docs (newest first)
            foreach (array_keys(HR_REQUIRED_DOC_TYPES) as $dvReq) { $dvGroups[$dvReq] = []; }
            foreach ($docs as $d) {
                $dvName = trim((string)$d['doc_type']);
                if (!isset(HR_REQUIRED_DOC_TYPES[$dvName]) && isset($dvIdToReq[(int)($d['doc_type_id'] ?? 0)])) {
                    $dvName = $dvIdToReq[(int)$d['doc_type_id']];
                }
                if ($dvName === '') {
                    $dvName = $dvTypeNames[(int)($d['doc_type_id'] ?? 0)] ?? 'Other';
                }
                $dvGroups[$dvName][] = $d;
            }
            // Upload order, so a front comes before its back and page 1 before page 2.
            foreach ($dvGroups as &$dvList) {
                usort($dvList, static fn($a, $b) => strcmp((string)$a['created_at'], (string)$b['created_at']) ?: ((int)$a['id'] <=> (int)$b['id']));
            }
            unset($dvList);
            $dvToday = date('Y-m-d');
            $dvSoon  = date('Y-m-d', strtotime('+' . HR_REQUIRED_DOC_EXPIRING_DAYS . ' days'));
            $dvState = static function (?string $exp) use ($dvToday, $dvSoon): string {
                if (!$exp || $exp === '0000-00-00') return 'valid';
                return $exp < $dvToday ? 'expired' : ($exp <= $dvSoon ? 'expiring' : 'valid');
            };
            $dvDate = static fn(?string $v) => ($v && $v !== '0000-00-00') ? date('j M Y', strtotime($v)) : '';
            $dvStatusChip = static function (string $state, ?string $exp) use ($dvDate): string {
                $exp = ($exp && $exp !== '0000-00-00') ? $exp : null;
                if ($state === 'expired') {
                    return '<span class="dv-status dv-expired"><i class="bi bi-exclamation-triangle-fill"></i> EXPIRED ' . htmlspecialchars($dvDate($exp)) . '</span>';
                }
                if ($state === 'expiring') {
                    $n = (int)(new DateTime('today'))->diff(new DateTime($exp))->format('%r%a');
                    return '<span class="dv-status dv-expiring"><i class="bi bi-clock-history"></i> Expires in ' . ($n === 0 ? 'today' : $n . ' day' . ($n === 1 ? '' : 's')) . '</span>';
                }
                return '<span class="dv-status dv-valid"><i class="bi bi-check-circle-fill"></i> ' . ($exp ? 'Valid till ' . htmlspecialchars($dvDate($exp)) : 'Uploaded') . '</span>';
            };
            $dvIsImage = static fn(array $d) => in_array(strtolower(pathinfo((string)($d['file_path'] ?? ''), PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp', 'gif'], true);
            ?>

            <style>
              .dv-section-title { font-size: .74rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: #6b7280; margin: 14px 0 8px; }
              /* ID-card face: landscape, light, a coloured edge with a barcode strip,
                 label/value lines on the left, the scan as the photo on the right, and
                 the document number along the bottom like a card number. */
              .dv-id { position: relative; display: flex; height: 100%; border-radius: 12px; overflow: hidden; background: #fff; border: 1px solid #dbe2ea; box-shadow: 0 2px 6px rgba(15, 23, 42, .07); }
              .dv-id-edge { flex: 0 0 18px; background: color-mix(in srgb, var(--t) 18%, #eef2f6); border-right: 1px solid #e2e8f0; position: relative; }
              .dv-id-edge::after { content: ""; position: absolute; inset: 12px 4px; background: repeating-linear-gradient(to bottom, rgba(51,65,85,.28) 0 2px, transparent 2px 4px, rgba(51,65,85,.28) 4px 5px, transparent 5px 8px, rgba(51,65,85,.28) 8px 11px, transparent 11px 13px); }
              .dv-id-main { flex: 1 1 auto; min-width: 0; display: flex; flex-direction: column; padding: 8px 12px 8px; }
              .dv-id-top { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin: -8px -12px 8px; padding: 6px 12px; background: color-mix(in srgb, var(--t) 7%, #f1f5f9); border-bottom: 1px solid #e2e8f0; }
              .dv-id-type { display: inline-flex; align-items: center; gap: 6px; color: #334155; font-weight: 700; letter-spacing: .1em; font-size: .78rem; text-transform: uppercase; }
              .dv-id-mid { display: flex; gap: 12px; flex: 1 1 auto; }
              .dv-id-lines { flex: 1 1 auto; min-width: 0; display: grid; grid-template-columns: 1fr 1fr; gap: 6px 10px; align-content: start; }
              .dv-id-lines > .dv-wide { grid-column: 1 / -1; }
              .dv-id-lines strong.dv-id-note { font-weight: 500; font-size: .78rem; color: #334155; }
              .dv-id-lines label { display: block; font-size: .58rem; font-weight: 600; letter-spacing: .08em; text-transform: uppercase; color: #64748b; margin: 0; }
              .dv-id-lines strong { display: block; font-size: .82rem; color: #0f172a; line-height: 1.2; word-break: break-word; }
              .dv-id-lines strong.dv-id-no { font-size: .9rem; font-weight: 800; letter-spacing: .03em; }
              .dv-id-photo { flex: 0 0 auto; width: 70px; height: 84px; padding: 0; border: 1px solid #cbd5e1; border-radius: 6px; background: #fff; overflow: hidden; display: flex; align-items: center; justify-content: center; cursor: zoom-in; box-shadow: 0 1px 2px rgba(0,0,0,.06); }
              .dv-id-photo img { width: 100%; height: 100%; object-fit: cover; }
              .dv-id-photo .dv-ph { display: flex; flex-direction: column; align-items: center; color: #64748b; font-size: 1.5rem; line-height: 1.1; text-align: center; }
              .dv-id-photo .dv-ph small { font-size: .56rem; margin-top: 2px; }
              .dv-id-photo .bi-file-earmark-pdf { color: #dc3545; }
              .dv-id-photo.dv-id-photo-empty { cursor: default; border-style: dashed; background: transparent; box-shadow: none; }
              .dv-chip { font-size: .66rem; font-weight: 700; padding: 2px 7px; border-radius: 4px; white-space: nowrap; letter-spacing: .02em; }
              .dv-id-type i { color: #64748b; }
              .dv-chip-valid { background: #f0f5f2; color: #2f6b4f; }
              .dv-chip-expiring { background: #fbf5e4; color: #7a5a00; }
              .dv-chip-expired { background: #fdecee; color: #b02a37; }
              .dv-id.dv-id-expired { border-color: #f1aeb5; }
              .dv-id-foot { margin-top: 8px; padding-top: 6px; border-top: 1px dashed #dbe2ea; }
              .dv-id-foot .dv-files { margin-top: 0; }
              /* Files of the document, under the card. */
              .dv-files { margin-top: 6px; display: flex; flex-direction: column; gap: 4px; }
              .dv-file { display: flex; align-items: center; gap: 8px; padding: 4px 8px; border: 1px solid #e2e8f0; border-radius: 6px; background: #fff; font-size: .74rem; }
              .dv-file-name { flex: 1 1 auto; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; color: #334155; cursor: zoom-in; }
              .dv-file-name.dv-nofile { cursor: default; color: #94a3b8; }
              .dv-file-name i { margin-right: 4px; }
              .dv-file.dv-file-prev { background: #f8fafc; }
              .dv-file.dv-file-prev .dv-file-name { color: #94a3b8; }
              .dv-actions { display: flex; flex-wrap: nowrap; gap: 3px; flex: 0 0 auto; }
              .dv-btn { display: inline-flex; align-items: center; gap: 3px; padding: 1px 6px; white-space: nowrap; font-size: .66rem; font-weight: 600; line-height: 1.5; border-radius: 4px; border: 1px solid; background: #fff; text-decoration: none; cursor: pointer; }
              .dv-btn i { font-size: .68rem; }
              .dv-btn-open { color: #475569; border-color: #cbd5e1; }
              .dv-btn-open:hover { background: #f1f5f9; color: #1e293b; }
              .dv-btn-edit { color: #1d4ed8; border-color: #93c5fd; }
              .dv-btn-edit:hover { background: #eff6ff; }
              .dv-btn-delete { color: #b91c1c; border-color: #fca5a5; }
              .dv-btn-delete:hover { background: #fef2f2; }
              .dv-prev summary { font-size: .72rem; color: #2563eb; cursor: pointer; margin-top: 4px; }
              .dv-view-toggle .btn { font-size: .78rem; }
            </style>

            <?php
            // Colour and icon of each document type.
            $dvTheme = static function (string $type): array {
                $themes = [
                    'Passport'    => ['#1e3a5f', 'bi-passport'],
                    'Visa'        => ['#6d28d9', 'bi-airplane'],
                    'LaborCard'   => ['#9a4d0b', 'bi-person-badge'],
                    'Contract'    => ['#334155', 'bi-file-earmark-text'],
                    'National ID' => ['#9f1239', 'bi-person-vcard'],
                ];
                return $themes[$type] ?? ['#475569', 'bi-file-earmark'];
            };
            // Status text, shared by the card strip and the list pill.
            $dvStatusText = static function (string $state, ?string $exp): string {
                $exp = ($exp && $exp !== '0000-00-00') ? $exp : null;
                $date = $exp ? date('j M Y', strtotime($exp)) : '';
                if ($state === 'expired') return 'Expired · ' . $date;
                if ($state === 'expiring') {
                    $n = (int)(new DateTime('today'))->diff(new DateTime($exp))->format('%r%a');
                    return 'Expires ' . ($n === 0 ? 'today' : 'in ' . $n . ' day' . ($n === 1 ? '' : 's')) . ' · ' . $date;
                }
                return $exp ? 'Valid till ' . $date : 'Uploaded · no expiry date';
            };
            $dvStatusIcon = ['valid' => 'bi-check-circle-fill', 'expiring' => 'bi-clock-history', 'expired' => 'bi-exclamation-triangle-fill'];
            // Copies of a required type: the one that decides the expiry is the newest
            // with a date (same rule as the list); copies uploaded more than a day before
            // it were replaced, ones from the same upload (a back side) stay with it.
            $dvSplit = static function (array $list): array {
                $main = null;
                foreach ($list as $d) {
                    if ($d['expires_at'] && $d['expires_at'] !== '0000-00-00') { $main = $d; }
                }
                $main = $main ?? end($list);
                $cutoff = strtotime((string)$main['created_at']) - 86400;
                $current = [];
                $previous = [];
                foreach ($list as $d) {
                    if (strtotime((string)$d['created_at']) < $cutoff) { $previous[] = $d; } else { $current[] = $d; }
                }
                return [$main, $current, $previous];
            };
            $dvOthers = array_diff_key($dvGroups, HR_REQUIRED_DOC_TYPES);
            ?>

            <!-- Cards view -->
            <?php
            // The scan shown as the card's photo (click to preview).
            $dvPhoto = static function (?array $d) use ($dvIsImage): string {
                $url = ($d && !empty($d['file_path'])) ? hr_document_file_url($d['file_path']) : '';
                if ($url === '') {
                    return '<div class="dv-id-photo dv-id-photo-empty"><span class="dv-ph"><i class="bi bi-person-bounding-box"></i><small>No file</small></span></div>';
                }
                $isImg = $dvIsImage($d);
                $title = htmlspecialchars(($d['doc_type'] ?: 'Document') . ($d['doc_number'] ? ' · ' . $d['doc_number'] : ''));
                $inner = $isImg
                    ? '<img src="' . htmlspecialchars($url) . '" alt="" loading="lazy" onerror="this.replaceWith(Object.assign(document.createElement(\'span\'),{className:\'dv-ph\',innerHTML:\'<i class=&quot;bi bi-file-earmark-image&quot;></i><small>No preview</small>\'}))">'
                    : '<span class="dv-ph"><i class="bi bi-file-earmark-pdf"></i><small>PDF</small></span>';
                return '<button type="button" class="dv-id-photo" data-dv-preview="' . htmlspecialchars($url) . '" data-dv-kind="' . ($isImg ? 'image' : 'pdf') . '" data-dv-title="' . $title . '" title="Click to preview">' . $inner . '</button>';
            };
            // One file of the document: its name (click to preview) and Open / Edit / Delete.
            $dvFileRow = static function (array $d, bool $workerReadOnly, bool $isPrev = false) use ($dvIsImage, $dvDate): string {
                $url = !empty($d['file_path']) ? hr_document_file_url($d['file_path']) : '';
                $isImg = $url !== '' && $dvIsImage($d);
                $name = trim((string)($d['notes'] ?? '')) !== '' ? (string)$d['notes'] : ('Added ' . $dvDate(substr((string)$d['created_at'], 0, 10)));
                $icon = $url === '' ? 'bi-file-earmark' : ($isImg ? 'bi-file-earmark-image' : 'bi-file-earmark-pdf text-danger');
                ob_start(); ?>
                <div class="dv-file<?= $isPrev ? ' dv-file-prev' : '' ?>">
                    <?php if ($url !== ''): ?>
                        <span class="dv-file-name" data-dv-preview="<?= htmlspecialchars($url) ?>" data-dv-kind="<?= $isImg ? 'image' : 'pdf' ?>"
                              data-dv-title="<?= htmlspecialchars(($d['doc_type'] ?: 'Document') . ($d['doc_number'] ? ' · ' . $d['doc_number'] : '')) ?>" title="<?= htmlspecialchars($name) ?> — click to preview"><i class="bi <?= $icon ?>"></i><?= htmlspecialchars($name) ?></span>
                    <?php else: ?>
                        <span class="dv-file-name dv-nofile"><i class="bi <?= $icon ?>"></i><?= htmlspecialchars($name) ?> · no file</span>
                    <?php endif; ?>
                    <div class="dv-actions">
                        <?php if ($url !== ''): ?>
                            <a class="dv-btn dv-btn-open" href="<?= htmlspecialchars($url) ?>" target="_blank" title="Open in a new tab"><i class="bi bi-box-arrow-up-right"></i>Open</a>
                        <?php endif; ?>
                        <?php if (!$workerReadOnly): ?>
                            <button type="button" class="dv-btn dv-btn-edit" data-bs-toggle="modal" data-bs-target="#docModal" title="Edit this document"
                                    onclick='editDoc(<?= json_encode($d, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>)'><i class="bi bi-pencil"></i>Edit</button>
                            <form method="post" class="d-inline m-0" onsubmit="return confirm('Delete this document?')">
                                <?php csrf_field(); ?>
                                <input type="hidden" name="delete_doc_id" value="<?= (int)$d['id'] ?>">
                                <button class="dv-btn dv-btn-delete" title="Delete this document"><i class="bi bi-trash"></i>Delete</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
                <?php return (string)ob_get_clean();
            };
            $dvChip = static function (string $state, ?string $exp) use ($dvStatusText, $dvStatusIcon): string {
                return '<span class="dv-chip dv-chip-' . $state . '"><i class="bi ' . $dvStatusIcon[$state] . ' me-1"></i>' . htmlspecialchars($dvStatusText($state, $exp)) . '</span>';
            };
            ?>
            <div id="dvCards">
            <div class="dv-section-title">Required documents</div>
            <?php $dvUploaded = array_filter(array_keys(HR_REQUIRED_DOC_TYPES), static fn($t) => !empty($dvGroups[$t])); ?>
            <?php if (!$dvUploaded): ?>
                <div class="text-muted small">No required documents uploaded yet.</div>
            <?php endif; ?>
            <div class="row g-3">
                <?php foreach ($dvUploaded as $dvReq):
                    $dvList = $dvGroups[$dvReq];
                    $dvLabel = HR_REQUIRED_DOC_LABELS[$dvReq];
                    $dvCell = $requiredDocsExpiry[$dvReq] ?? null;
                    [$dvColor, $dvIcon] = $dvTheme($dvReq);
                    [$dvMain, $dvCurrent, $dvPrevious] = $dvSplit($dvList);
                    $dvDecide = $dvCell['expires_at'] ?? null;
                    $dvSt = $dvCell['state'] ?? 'valid';
                ?>
                    <div class="col-md-6 col-xl-4">
                        <div class="dv-id<?= $dvSt === 'expired' ? ' dv-id-expired' : '' ?>" style="--t: <?= $dvColor ?>">
                            <div class="dv-id-edge"></div>
                            <div class="dv-id-main">
                                <div class="dv-id-top">
                                    <span class="dv-id-type"><i class="bi <?= $dvIcon ?>"></i><?= htmlspecialchars($dvLabel) ?></span>
                                    <?= $dvChip($dvSt, $dvDecide) ?>
                                </div>
                                <div class="dv-id-mid">
                                    <div class="dv-id-lines">
                                        <div class="dv-wide"><label>Document No.</label><strong class="dv-id-no"><?= !empty($dvMain['doc_number']) ? htmlspecialchars($dvMain['doc_number']) : '—' ?></strong></div>
                                        <div><label>Issued</label><strong><?= $dvDate($dvMain['issued_at'] ?? null) !== '' ? htmlspecialchars($dvDate($dvMain['issued_at'])) : '—' ?></strong></div>
                                        <div><label>Expires</label><strong><?= $dvDecide ? htmlspecialchars($dvDate($dvDecide)) : '—' ?></strong></div>
                                        <?php $dvNotes = array_unique(array_filter(array_map(static fn($c) => trim((string)($c['notes'] ?? '')), $dvCurrent), 'strlen')); ?>
                                        <?php if ($dvNotes): ?><div class="dv-wide"><label>Note</label><strong class="dv-id-note"><?= htmlspecialchars(implode(' · ', $dvNotes)) ?></strong></div><?php endif; ?>
                                    </div>
                                    <?= $dvPhoto($dvCurrent[0] ?? $dvMain) ?>
                                </div>
                                <div class="dv-id-foot">
                                    <div class="dv-files">
                                        <?php foreach ($dvCurrent as $d) { echo $dvFileRow($d, $workerReadOnly); } ?>
                                    </div>
                                    <?php if ($dvPrevious): ?>
                                        <details class="dv-prev">
                                            <summary>Previous copies (<?= count($dvPrevious) ?>)</summary>
                                            <div class="dv-files">
                                                <?php foreach ($dvPrevious as $d) { echo $dvFileRow($d, $workerReadOnly, true); } ?>
                                            </div>
                                        </details>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="dv-section-title mt-4">Other documents</div>
            <?php if (!$dvOthers): ?>
                <div class="text-muted small">No other documents.</div>
            <?php else: ?>
            <div class="row g-3">
                <?php foreach ($dvOthers as $dvName => $dvList):
                    [$dvColor, $dvIcon] = $dvTheme((string)$dvName);
                    foreach ($dvList as $d):
                        $dExp = ($d['expires_at'] && $d['expires_at'] !== '0000-00-00') ? $d['expires_at'] : null;
                        $dSt = $dvState($dExp); ?>
                    <div class="col-md-6 col-xl-4">
                        <div class="dv-id<?= $dSt === 'expired' ? ' dv-id-expired' : '' ?>" style="--t: <?= $dvColor ?>">
                            <div class="dv-id-edge"></div>
                            <div class="dv-id-main">
                                <div class="dv-id-top">
                                    <span class="dv-id-type"><i class="bi <?= $dvIcon ?>"></i><?= htmlspecialchars($dvName) ?></span>
                                    <?= $dvChip($dSt, $dExp) ?>
                                </div>
                                <div class="dv-id-mid">
                                    <div class="dv-id-lines">
                                        <div class="dv-wide"><label>Document No.</label><strong class="dv-id-no"><?= !empty($d['doc_number']) ? htmlspecialchars($d['doc_number']) : '—' ?></strong></div>
                                        <div><label>Issued</label><strong><?= $dvDate($d['issued_at'] ?? null) !== '' ? htmlspecialchars($dvDate($d['issued_at'])) : '—' ?></strong></div>
                                        <div><label>Expires</label><strong><?= $dExp ? htmlspecialchars($dvDate($dExp)) : '—' ?></strong></div>
                                        <?php if (trim((string)($d['notes'] ?? '')) !== ''): ?><div class="dv-wide"><label>Note</label><strong class="dv-id-note"><?= htmlspecialchars($d['notes']) ?></strong></div><?php endif; ?>
                                    </div>
                                    <?= $dvPhoto($d) ?>
                                </div>
                                <div class="dv-id-foot">
                                    <div class="dv-files"><?= $dvFileRow($d, $workerReadOnly) ?></div>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; endforeach; ?>
            </div>
            <?php endif; ?>
            </div>

            <!-- List view: the original documents table, unchanged -->
            <div id="dvList" class="d-none">
            <div class="table-responsive mt-2">
                <table class="table table-bordered align-middle">
                    <thead class="table-light">
                        <tr>
                            <th style="width:140px;">Type</th>
                            <th style="width:160px;">Number</th>
                            <th style="width:120px;">Issued</th>
                            <th style="width:120px;">Expires</th>
                            <th>Notes</th>
                            <th style="width:100px;">File</th>
                            <th style="width:140px;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$docs): ?>
                        <tr><td colspan="7" class="text-center text-muted">No documents yet.</td></tr>
                    <?php else: foreach ($docs as $d): ?>
                        <tr>
                            <td><?= htmlspecialchars($d['doc_type']) ?></td>
                            <td><?= htmlspecialchars($d['doc_number'] ?? '') ?></td>
                            <td><?= htmlspecialchars($d['issued_at'] ?: '—') ?></td>
                            <td>
                                <?= htmlspecialchars($d['expires_at'] ?: '—') ?>
                                <div class="small mt-1"><?= badge_status($d['expires_at']) ?></div>
                            </td>
                            <td><?= nl2br(htmlspecialchars($d['notes'] ?? '')) ?></td>
                            <td>
                                <?php if (!empty($d['file_path'])): ?>
                                    <a class="btn btn-outline-secondary btn-sm" target="_blank" href="<?= htmlspecialchars(hr_document_file_url($d['file_path'])) ?>">Open</a>
                                <?php else: ?>
                                    <span class="text-muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!$workerReadOnly): ?>
                                <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#docModal"
                                        onclick='editDoc(<?= json_encode($d, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>)'>Edit</button>
                                <form method="post" class="d-inline" onsubmit="return confirm('Delete document?')">
                                        <?php csrf_field(); ?>
                                    <input type="hidden" name="delete_doc_id" value="<?= (int)$d['id'] ?>">
                                    <button class="btn btn-outline-danger btn-sm">Delete</button>
                                </form>
                                <?php else: ?>
                                    <span class="text-muted">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
            </div>

            <!-- Preview of a document -->
            <div class="modal fade" id="dvPreviewModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-xl modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h6 class="modal-title" id="dvPreviewTitle">Document</h6>
                            <div class="btn-group btn-group-sm ms-3 d-none" id="dvPreviewNav">
                                <button type="button" class="btn btn-outline-secondary" id="dvPreviewPrev" title="Previous file"><i class="bi bi-chevron-left"></i></button>
                                <span class="btn btn-outline-secondary disabled text-dark fw-semibold" id="dvPreviewCount">1 of 2</span>
                                <button type="button" class="btn btn-outline-secondary" id="dvPreviewNext" title="Next file"><i class="bi bi-chevron-right"></i></button>
                            </div>
                            <a href="#" target="_blank" class="btn btn-sm btn-outline-secondary ms-auto me-2" id="dvPreviewOpen"><i class="bi bi-box-arrow-up-right me-1"></i>Open in new tab</a>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body text-center p-2" id="dvPreviewBody" style="min-height:60vh"></div>
                    </div>
                </div>
            </div>

            <?php if ($errors): ?>
                <div class="alert alert-danger mt-2"><?= implode('<br>', array_map('htmlspecialchars', $errors)) ?></div>
            <?php elseif ($success): ?>
                <div class="alert alert-success mt-2"><?= htmlspecialchars($success) ?></div>
            <?php endif; ?>
        </div>

        <!-- Leave (NEW) -->
        <div class="tab-pane fade" id="tab-leave">
            <div class="d-flex align-items-center mt-3">
                <h6 class="mb-0">Leave</h6>
                <form class="ms-auto d-flex align-items-center" method="get">
        <?php csrf_field(); ?>
                    <input type="hidden" name="id" value="<?= htmlspecialchars($employee_id) ?>">
                    <label class="me-2">Year</label>
                    <input type="number" class="form-control form-control-sm" name="year" value="<?= (int)$year ?>" style="width:120px">
                    <button class="btn btn-sm btn-outline-primary ms-2">Apply</button>
                </form>
            </div>

            <?php if ($leave_err): ?><div class="alert alert-danger mt-2"><?= htmlspecialchars($leave_err) ?></div><?php endif; ?>
            <?php if ($leave_msg): ?><div class="alert alert-success mt-2"><?= htmlspecialchars($leave_msg) ?></div><?php endif; ?>

            <div class="card mt-2">
                <div class="card-header d-flex align-items-center">
                    <span class="fw-semibold">Balances (<?= (int)$year ?>)</span>
                    <form method="post" class="ms-auto d-none"><!-- reserved for future per-row actions -->
        <?php csrf_field(); ?>
</form>
                </div>
                <div class="table-responsive">
                    <table class="table table-striped mb-0 align-middle">
                        <thead class="table-light">
                        <tr>
                            <th>Type</th>
                            <th class="text-end">Opening</th>
                            <th class="text-end">Accrued</th>
                            <th class="text-end">Taken</th>
                            <th class="text-end">Carried</th>
                            <th class="text-end">Closing</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php if (!$balances): ?>
                            <tr><td colspan="6" class="text-center text-muted py-3">No balances yet for <?= (int)$year ?>.</td></tr>
                        <?php else: foreach ($balances as $b): ?>
                            <tr>
                                <td class="fw-semibold"><?= htmlspecialchars($b['type_name']) ?></td>
                                <td class="text-end"><?= number_format((float)$b['opening'],2) ?></td>
                                <td class="text-end"><?= number_format((float)$b['accrued'],2) ?></td>
                                <td class="text-end"><?= number_format((float)$b['taken'],2) ?></td>
                                <td class="text-end"><?= number_format((float)$b['carried'],2) ?></td>
                                <td class="text-end fw-semibold"><?= number_format((float)$b['closing'],2) ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        
        

            <div class="d-flex justify-content-between align-items-center mt-3">
                <h6 class="mb-0">Recent Requests</h6>
                <button class="btn btn-success btn-sm" data-bs-toggle="modal" data-bs-target="#leaveModal">+ New Leave Request</button>
            </div>

            <div class="table-responsive mt-2">
                <table class="table table-hover align-middle">
                    <thead class="table-light">
                    <tr>
                        <th>#</th><th>Type</th><th>Dates</th><th>Days</th><th>Status</th><th>Attachment</th><th class="text-end">Actions</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (!$leave_rows): ?>
                        <tr><td colspan="7" class="text-center text-muted py-3">No leave requests.</td></tr>
                    <?php else: foreach ($leave_rows as $r): ?>
                        <tr>
                            <td><?= (int)$r['id'] ?></td>
                            <td><?= htmlspecialchars($r['type_name']) ?></td>
                            <td><?= htmlspecialchars($r['date_from']).' → '.htmlspecialchars($r['date_to']) ?></td>
                            <td><?= number_format((float)$r['days'],2) ?></td>
                            <td>
                              <?php $m=['pending'=>'warning','approved'=>'success','rejected'=>'danger','cancelled'=>'secondary'];
                              $cls=$m[$r['status']]??'secondary'; ?>
                              <span class="badge text-bg-<?= $cls ?>"><?= htmlspecialchars($r['status']) ?></span>
                            </td>
                            <td>
                              <?php if ($r['attachment_path']): ?>
                                <a href="../<?= htmlspecialchars($r['attachment_path']) ?>" target="_blank">File</a>
                              <?php else: ?>—<?php endif; ?>
                            </td>
                            <td class="text-end">
                              <?php if (!$workerReadOnly && in_array($r['status'],['pending'],true)): ?>
                                <form method="post" class="d-inline">
        <?php csrf_field(); ?>
                                  <input type="hidden" name="leave_change_status" value="1">
                                  <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                  <input type="hidden" name="new_status" value="approved">
                                  <button class="btn btn-sm btn-success">Approve</button>
                                </form>
                                <form method="post" class="d-inline">
        <?php csrf_field(); ?>
                                  <input type="hidden" name="leave_change_status" value="1">
                                  <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                  <input type="hidden" name="new_status" value="rejected">
                                  <button class="btn btn-sm btn-outline-danger">Reject</button>
                                </form>
                              <?php elseif (!$workerReadOnly && $r['status'] === 'approved'): ?>
                                <form method="post" class="d-inline" onsubmit="return confirm('Mark this leave as not taken? It is cancelled and its days go back to the leave balance.')">
        <?php csrf_field(); ?>
                                  <input type="hidden" name="leave_not_taken" value="1">
                                  <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                  <button class="btn btn-sm btn-outline-secondary">Leave not taken</button>
                                </form>
                              <?php else: ?>
                                <span class="text-muted">—</span>
                              <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    
        <?php if (!$workerReadOnly): ?>
        <!-- Overtime Tab (read-only) -->
        <div class="tab-pane fade" id="tab-overtime">
          <div class="card mt-3">
            <div class="card-body">
              <div class="d-flex justify-content-between align-items-center mb-2">
                <h6 class="mb-0">Overtime</h6>
                <span class="text-muted small">Employee: <?= htmlspecialchars($emp['full_name'] ?: $emp['employee_code']) ?></span>
              </div>

              <div class="table-responsive">
                <table class="table table-bordered align-middle table-sm">
                  <thead class="table-light">
                    <tr>
                      <th style="width:110px;">Date</th>
                      <th style="width:170px;">Time / Hours</th>
                      <th style="width:160px;">Rule</th>
                      <th style="width:180px;">Pay (hrs × rate × mult)</th>
                      <th style="width:110px;">Amount</th>
                      <th style="width:110px;">Status</th>
                      <th style="width:90px;">File</th>
                      <th>Notes</th>
                    </tr>
                  </thead>
                  <tbody>
                  <?php if (!$otRows): ?>
                    <tr><td colspan="8" class="text-center text-muted py-3">No overtime entries.</td></tr>
                  <?php else: foreach ($otRows as $r):
                      // Build a friendly time/hours cell
                      $timeBits = [];
                      if (!empty($r['start_time']) || !empty($r['end_time'])) {
                          $st = $r['start_time'] ? date('h:i A', strtotime($r['start_time'])) : '—';
                          $et = $r['end_time']   ? date('h:i A', strtotime($r['end_time']))   : '—';
                          $timeBits[] = "$st → $et";
                      }
                      if ($r['manual_hours'] !== null && $r['manual_hours'] !== '') {
                          $timeBits[] = 'Manual: '.number_format((float)$r['manual_hours'],2);
                      }
                      // prefer pay_hours if present
                      $timeBits[] = 'Pay hrs: '.number_format((float)($r['pay_hours'] ?? 0),2);
                      $timeCell = implode('<br>', $timeBits);

                      $rate   = $r['pay_rate'] ?? 0;
                      $mult   = $r['pay_multiplier'] ?? 1;
                      $amount = $r['pay_amount'] ?? 0;
                      $rule   = $r['rule_name'] ?? '—';

                      // attachment path in overtime.php is stored like 'uploads/overtime_attachments/xxx'
                      $fileLink = '';
                      if (!empty($r['attachment_path'])) {
                          $fileLink = '<a class="btn btn-sm btn-outline-secondary" target="_blank" href="../'.htmlspecialchars($r['attachment_path']).'">Open</a>';
                      } else {
                          $fileLink = '<span class="text-muted">—</span>';
                      }
                  ?>
                    <tr>
                      <td><?= htmlspecialchars($r['ot_date']) ?></td>
                      <td><?= $timeCell ?></td>
                      <td><?= htmlspecialchars($rule) ?></td>
                      <td><?= number_format((float)$r['pay_hours'],2).' × '.number_format((float)$rate,2).' × '.number_format((float)$mult,2) ?></td>
                      <td><?= number_format((float)$amount,2) ?></td>
                      <td><?= ot_status_badge((string)$r['status']) ?></td>
                      <td><?= $fileLink ?></td>
                      <td><?= htmlspecialchars($r['notes'] ?? '') ?></td>
                    </tr>
                  <?php endforeach; endif; ?>
                  </tbody>
                </table>
              </div>

              <?php
                // Optional: quick total for approved in this employee
                $totS = $conn->prepare("
                  SELECT SUM(pay_hours) h, SUM(pay_amount) a
                  FROM overtime_entries
                  WHERE employee_id=? AND status='approved'
                ");
                $totS->execute([$emp['id']]);
                $tot = $totS->fetch(PDO::FETCH_ASSOC) ?: ['h'=>0,'a'=>0];
              ?>
              <div class="alert alert-info mt-3 mb-0 py-2">
                <strong>Approved totals:</strong>
                Hours: <?= number_format((float)$tot['h'],2) ?> &nbsp; | &nbsp;
                Amount: <?= number_format((float)$tot['a'],2) ?>
              </div>
            </div>
          </div>
        </div>
        <?php endif; ?>
                          
                          
                          <!-- Loans / Salary Advances (evolved from Cash Advance) -->
                          <div class="tab-pane fade" id="tab-cashadv">
                            <style>
                              #tab-cashadv .loan-kpi { border: 1px solid #e5e7eb; border-radius: .75rem; background: #fff; padding: 1rem 1.1rem; height: 100%; }
                              #tab-cashadv .loan-kpi .kpi-label { font-size: .75rem; text-transform: uppercase; letter-spacing: .03em; color: #6b7280; margin-bottom: .25rem; }
                              #tab-cashadv .loan-kpi .kpi-value { font-size: 1.35rem; font-weight: 700; line-height: 1.2; }
                              #tab-cashadv .loan-kpi.outstanding .kpi-value { color: #b45309; }
                              #tab-cashadv .settle-howto { border-radius: .75rem; border: 1px solid #dbeafe; background: linear-gradient(180deg, #eff6ff 0%, #fff 70%); }
                              #tab-cashadv .settle-method { border: 1px solid #e5e7eb; border-radius: .65rem; background: #fff; padding: .9rem 1rem; height: 100%; }
                              #tab-cashadv .settle-method h6 { font-size: .95rem; margin-bottom: .35rem; }
                              #tab-cashadv .loan-add-card, #tab-cashadv .loan-list-card, #tab-cashadv .loan-history-card { border-radius: .75rem; }
                              #tab-cashadv .remaining-strong { font-weight: 700; color: #b45309; }
                              #tab-cashadv .remaining-zero { color: #059669; font-weight: 600; }
                            </style>

                            <?php if($cash_msg): ?><div class="alert alert-success py-2 mt-3"><?= htmlspecialchars($cash_msg) ?><?php if ($cashReceiptId > 0): ?> <a href="loan_cash_receipt.php?id=<?= $cashReceiptId ?>" class="btn btn-sm btn-outline-success ms-2" target="_blank">Print receipt</a><?php endif; ?></div><?php endif; ?>
                            <?php if($cash_err): ?><div class="alert alert-danger py-2 mt-3"><?= htmlspecialchars($cash_err) ?></div><?php endif; ?>

                            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-3 mb-3">
                              <div>
                                <h5 class="mb-1">Loans / Salary Advances<?= $payHeadBadge((float)$cashIssued, (float)$cashAvail) ?></h5>
                                <div class="text-muted small">Track issued amounts, payroll deductions, and cash repayments for this employee.</div>
                              </div>
                              <?php if (!$isOwner && !$isWorkerSelfService): ?>
                                <span class="badge text-bg-light border">HR view</span>
                              <?php endif; ?>
                            </div>

                            <div class="row g-3 mb-3">
                              <div class="col-md-4">
                                <div class="loan-kpi">
                                  <div class="kpi-label">Total issued</div>
                                  <div class="kpi-value"><?= number_format($cashIssued, 2) ?> <span class="fs-6 fw-normal text-muted">AED</span></div>
                                </div>
                              </div>
                              <div class="col-md-4">
                                <div class="loan-kpi">
                                  <div class="kpi-label">Already settled</div>
                                  <div class="kpi-value text-success"><?= number_format($cashApplied, 2) ?> <span class="fs-6 fw-normal text-muted">AED</span></div>
                                  <div class="small text-muted mt-1">Payroll deductions + cash repayments</div>
                                </div>
                              </div>
                              <div class="col-md-4">
                                <div class="loan-kpi outstanding">
                                  <div class="kpi-label">Outstanding balance</div>
                                  <div class="kpi-value"><?= number_format($cashAvail, 2) ?> <span class="fs-6 fw-normal text-muted">AED</span></div>
                                  <div class="small text-muted mt-1">Still to recover from employee</div>
                                </div>
                              </div>
                            </div>

                            <?php if (!$isWorkerSelfService): ?>
                            <div class="settle-howto p-3 mb-3">
                              <div class="d-flex align-items-start gap-2 mb-3">
                                <i class="bi bi-info-circle text-primary mt-1"></i>
                                <div>
                                  <strong>How to recover a loan / advance</strong>
                                  <div class="small text-muted">Choose one method per repayment. Both reduce the outstanding balance.</div>
                                </div>
                              </div>
                              <div class="row g-3">
                                <div class="col-md-6">
                                  <div class="settle-method">
                                    <h6><i class="bi bi-calculator text-primary me-1"></i>Via payroll</h6>
                                    <p class="small text-muted mb-2">During <strong>Build Payroll</strong>, enter the amount under <em>Loan / Adv → Apply</em>, then Post the run. The payslip shows the deduction.</p>
                                    <a class="btn btn-sm btn-outline-primary" href="payroll_runs.php">Open payroll runs</a>
                                  </div>
                                </div>
                                <div class="col-md-6">
                                  <div class="settle-method border-success-subtle">
                                    <h6><i class="bi bi-cash-coin text-success me-1"></i>Cash repayment (outside payroll)</h6>
                                    <p class="small text-muted mb-2">Use when the employee <strong>pays cash / transfer</strong> to the company. Click <strong>Record payment</strong> on the loan row, enter the amount received and how it was paid, and save.</p>
                                    <span class="badge bg-light text-success border">Does not change the payslip</span>
                                  </div>
                                </div>
                              </div>
                            </div>
                            <?php endif; ?>

                            <?php if ($cashAdvancePolicy):
                                    $currentOutstanding = getCurrentOutstandingBalance($conn, (int)$emp['id']);
                                    $eligibility = checkCashAdvanceEligibility($conn, $emp, $cashAdvancePolicy, $employeeMaxLimit);
                                    $maxAmount = getMaxAdvanceAmount($conn, $emp, $cashAdvancePolicy, $employeeMaxLimit);
                            ?>
                            <div class="card border-0 shadow-sm mb-3 loan-list-card">
                              <div class="card-header bg-white d-flex align-items-center justify-content-between">
                                <strong><i class="bi bi-shield-check me-1 text-info"></i> Policy limits</strong>
                                <button class="btn btn-sm btn-link" type="button" data-bs-toggle="collapse" data-bs-target="#loanPolicyCollapse">Show / hide</button>
                              </div>
                              <div class="collapse show" id="loanPolicyCollapse">
                                <div class="card-body">
                                  <?php if (!$eligibility['eligible']): ?>
                                  <div class="alert alert-warning mb-3">
                                    <strong><i class="bi bi-exclamation-triangle me-1"></i>Eligibility:</strong>
                                    <ul class="mb-0 mt-2">
                                      <?php foreach ($eligibility['reasons'] as $reason): ?>
                                        <li><?= htmlspecialchars($reason) ?></li>
                                      <?php endforeach; ?>
                                    </ul>
                                  </div>
                                  <?php endif; ?>
                                  <div class="row g-3 small">
                                    <?php if ($maxAmount !== null): ?>
                                    <div class="col-md-4">
                                      <div class="text-muted">Max per request</div>
                                      <strong><?= number_format($maxAmount, 2) ?> AED</strong>
                                    </div>
                                    <?php endif; ?>
                                    <?php if (!empty($cashAdvancePolicy['max_total_advance_amount'])):
                                        $maxTotal = (float)$cashAdvancePolicy['max_total_advance_amount'];
                                        $remainingLimit = $eligibility['remaining_limit'] !== null ? $eligibility['remaining_limit'] : max(0, $maxTotal - $currentOutstanding);
                                    ?>
                                    <div class="col-md-4">
                                      <div class="text-muted">Total limit / headroom</div>
                                      <strong><?= number_format($maxTotal, 2) ?> AED</strong>
                                      <div class="text-muted">Headroom: <span class="text-<?= $remainingLimit > 0 ? 'success' : 'danger' ?>"><?= number_format((float)$remainingLimit, 2) ?> AED</span></div>
                                    </div>
                                    <?php endif; ?>
                                    <div class="col-md-4">
                                      <div class="text-muted">Service / pending</div>
                                      <strong><?= (int)($cashAdvancePolicy['min_service_months'] ?? 0) ?> mo min</strong>
                                      · max <?= (int)$cashAdvancePolicy['max_pending_advances'] ?> pending
                                    </div>
                                  </div>
                                  <?php if (!empty($cashAdvancePolicy['policy_rules']) || !empty($cashAdvancePolicy['eligibility_criteria']) || !empty($cashAdvancePolicy['terms_and_conditions'])): ?>
                                  <div class="mt-3 pt-3 border-top">
                                    <button class="btn btn-link btn-sm p-0" type="button" data-bs-toggle="collapse" data-bs-target="#policyDetailsCollapse">Full policy text</button>
                                    <div class="collapse mt-2" id="policyDetailsCollapse">
                                      <?php if (!empty($cashAdvancePolicy['policy_rules'])): ?>
                                        <div class="mb-2"><strong>Rules</strong><div class="small"><?= $cashAdvancePolicy['policy_rules'] ?></div></div>
                                      <?php endif; ?>
                                      <?php if (!empty($cashAdvancePolicy['eligibility_criteria'])): ?>
                                        <div class="mb-2"><strong>Eligibility</strong><div class="small"><?= $cashAdvancePolicy['eligibility_criteria'] ?></div></div>
                                      <?php endif; ?>
                                      <?php if (!empty($cashAdvancePolicy['terms_and_conditions'])): ?>
                                        <div class="mb-0"><strong>Terms</strong><div class="small"><?= $cashAdvancePolicy['terms_and_conditions'] ?></div></div>
                                      <?php endif; ?>
                                    </div>
                                  </div>
                                  <?php endif; ?>
                                </div>
                              </div>
                            </div>
                            <?php endif; ?>

                            <?php if ($canManageLoans): ?>
                            <div class="card border-0 shadow-sm mb-3 loan-add-card">
                              <div class="card-header bg-white">
                                <strong><i class="bi bi-plus-circle me-1"></i> Issue new loan / advance</strong>
                                <div class="small text-muted">Creates an open balance recoverable by payroll or cash repayment. Available to Owner, Admin, and HR.</div>
                              </div>
                              <div class="card-body">
                                <form method="post" enctype="multipart/form-data" class="row g-3 align-items-end">
                                  <?php csrf_field(); ?>
                                  <input type="hidden" name="add_cash_adv" value="1">
                                  <input type="hidden" name="status" value="open">
                                  <div class="col-md-2">
                                    <label class="form-label">Issue date</label>
                                    <input type="date" name="tx_date" value="<?= date('Y-m-d') ?>" class="form-control" required>
                                  </div>
                                  <div class="col-md-2">
                                    <label class="form-label">Amount (AED)</label>
                                    <input type="number" name="amount" step="0.01" min="0.01" class="form-control" placeholder="0.00" required>
                                  </div>
                                  <div class="col-md-2">
                                    <label class="form-label">Installments</label>
                                    <input type="number" name="installment_count" min="1" max="60" value="1" class="form-control" title="Planned installment count">
                                  </div>
                                  <div class="col-md-4">
                                    <label class="form-label">Reason / description</label>
                                    <input type="text" name="description" class="form-control" placeholder="Optional note for HR">
                                  </div>
                                  <?php if (hr_adj_ready($conn, 'loan')): ?>
                                  <div class="col-md-4">
                                    <label class="form-label">Upload attachments <span class="text-muted">(optional)</span></label>
                                    <input type="file" name="loan_files[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp" class="form-control">
                                  </div>
                                  <?php endif; ?>
                                  <div class="col-md-2">
                                    <button class="btn btn-primary w-100">Issue loan</button>
                                  </div>
                                </form>
                              </div>
                            </div>
                            <?php elseif ($isWorkerSelfService): ?>
                              <div class="mb-3">
                                <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#requestCashAdvanceModal">
                                  <i class="bi bi-plus-circle me-1"></i>Request cash advance
                                </button>
                              </div>
                            <?php endif; ?>

                            <div class="card border-0 shadow-sm mb-3 loan-list-card">
                              <div class="card-header bg-white d-flex flex-wrap justify-content-between align-items-center gap-2">
                                <div>
                                  <strong>Loan register</strong>
                                  <div class="small text-muted">Open items can be recovered by payroll apply or cash repayment.</div>
                                </div>
                              </div>
                              <div class="card-body p-0">
                                <div class="table-responsive">
                                  <table class="table table-hover align-middle mb-0">
                                    <thead class="table-light">
                                      <tr>
                                        <th>Date</th>
                                        <th class="text-end">Issued</th>
                                        <th class="text-end">Outstanding</th>
                                        <th>Description</th>
                                        <?php $loanAttachCol = $canManageLoans && hr_adj_ready($conn, 'loan'); ?>
                                        <?php if ($loanAttachCol): ?>
                                        <th style="min-width:170px;">Attachments</th>
                                        <?php endif; ?>
                                        <th>Request</th>
                                        <th>Status</th>
                                        <th class="text-end" style="min-width:210px;">Recover / actions</th>
                                      </tr>
                                    </thead>
                                    <tbody>
                                    <?php if(!$cashRows): ?>
                                      <tr><td colspan="<?= $loanAttachCol ? 8 : 7 ?>" class="text-center text-muted py-4">No loans or advances yet.</td></tr>
                                    <?php else: foreach($cashRows as $r):
                                      $requestStatus = $r['request_status'] ?? null;
                                      $isPending = $requestStatus === 'pending';
                                      $isApproved = $requestStatus === 'approved';
                                      $isRejected = $requestStatus === 'rejected';
                                      $remaining = (float)($r['remaining_balance'] ?? $r['principal'] ?? $r['amount']);
                                      if (($r['status'] ?? '') === 'settled') $remaining = 0.0;
                                      $canCashSettle = (($r['status'] ?? '') === 'open') && $remaining > 0.005 && !$isPending && !$isWorkerSelfService;
                                    ?>
                                      <tr>
                                        <td class="text-nowrap"><?= htmlspecialchars($r['tx_date']) ?></td>
                                        <td class="text-end text-nowrap">
                                          <?php if ($isPending && $r['requested_amount']): ?>
                                            <span class="text-muted">Req <?= number_format((float)$r['requested_amount'], 2) ?></span>
                                          <?php elseif ($isApproved && !empty($r['approved_amount']) && (float)$r['approved_amount'] != (float)($r['requested_amount'] ?? $r['amount'])): ?>
                                            <div class="text-decoration-line-through text-muted small"><?= number_format((float)($r['requested_amount'] ?? $r['amount']), 2) ?></div>
                                            <div><?= number_format((float)$r['approved_amount'], 2) ?></div>
                                          <?php else: ?>
                                            <?= number_format((float)$r['amount'], 2) ?>
                                          <?php endif; ?>
                                        </td>
                                        <td class="text-end text-nowrap">
                                          <span class="<?= $remaining > 0.005 ? 'remaining-strong' : 'remaining-zero' ?>"><?= number_format($remaining, 2) ?></span>
                                        </td>
                                        <td><?= htmlspecialchars($r['description'] ?? '') ?: '<span class="text-muted">—</span>' ?></td>
                                        <?php if ($loanAttachCol): ?>
                                        <td>
                                          <?php $adjList = hr_adj_files($r['attachments_json'] ?? null); ?>
                                          <div class="adj-files">
                                            <?php foreach ($adjList as $adjN => $adjRel): $adjPdf = strtolower(pathinfo($adjRel, PATHINFO_EXTENSION)) === 'pdf'; ?>
                                            <span class="adj-chip">
                                              <a href="adjustment_file.php?type=loan&amp;id=<?= (int)$r['id'] ?>&amp;n=<?= (int)$adjN ?>" target="_blank" rel="noopener" title="Open"><i class="bi <?= $adjPdf ? 'bi-file-earmark-pdf text-danger' : 'bi-file-earmark-image text-primary' ?>"></i> <?= $adjPdf ? 'PDF' : 'Image' ?> <?= (int)$adjN + 1 ?></a>
                                              <button type="submit" form="adjRm-loan-<?= (int)$r['id'] ?>-<?= (int)$adjN ?>" class="adj-x" title="Remove this file" aria-label="Remove this file">&times;</button>
                                            </span>
                                            <form method="post" id="adjRm-loan-<?= (int)$r['id'] ?>-<?= (int)$adjN ?>" class="d-none" onsubmit="return confirm('Remove this file?')">
                                              <?php csrf_field(); ?>
                                              <input type="hidden" name="remove_adj" value="loan">
                                              <input type="hidden" name="adj_id" value="<?= (int)$r['id'] ?>">
                                              <input type="hidden" name="adj_n" value="<?= (int)$adjN ?>">
                                            </form>
                                            <?php endforeach; ?>
                                            <?php if (count($adjList) < HR_ADJ_MAX_FILES): ?>
                                            <form method="post" enctype="multipart/form-data" class="m-0">
                                              <?php csrf_field(); ?>
                                              <input type="hidden" name="attach_adj" value="loan">
                                              <input type="hidden" name="adj_id" value="<?= (int)$r['id'] ?>">
                                              <label class="adj-add" title="PDF or image, up to 10 MB each. You can pick several.">
                                                <i class="bi bi-plus-lg"></i> <?= $adjList ? 'Add' : 'Attach file' ?>
                                                <input type="file" name="adj_files[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp" hidden onchange="if (this.files.length) this.form.submit()">
                                              </label>
                                            </form>
                                            <?php endif; ?>
                                          </div>
                                        </td>
                                        <?php endif; ?>
                                        <td>
                                          <?php if ($isPending): ?>
                                            <span class="badge text-bg-warning">Pending</span>
                                          <?php elseif ($isApproved): ?>
                                            <span class="badge text-bg-success">Approved</span>
                                          <?php elseif ($isRejected): ?>
                                            <span class="badge text-bg-danger">Rejected</span>
                                            <?php if (!empty($r['rejection_reason'])): ?>
                                              <div class="small text-muted"><?= htmlspecialchars($r['rejection_reason']) ?></div>
                                            <?php endif; ?>
                                          <?php else: ?>
                                            <span class="text-muted">—</span>
                                          <?php endif; ?>
                                        </td>
                                        <td>
                                          <?php if (!$isPending && !$isRejected && in_array($r['status'] ?? '', ['open', 'settled'], true)):
                                            [$payLabel, $payColor] = hr_pay_status((float)($r['principal'] ?? $r['amount']), $remaining, (string)$r['status']); ?>
                                          <span class="badge text-bg-<?= $payColor ?>"><?= $payLabel ?></span>
                                          <?php else: ?>
                                          <span class="badge text-bg-<?= $r['status']==='open'?'primary':($r['status']==='settled'?'success':'secondary') ?>">
                                            <?= htmlspecialchars($r['status'] === 'open' ? 'Open' : ($r['status'] === 'settled' ? 'Settled' : (string)$r['status'])) ?>
                                          </span>
                                          <?php endif; ?>
                                        </td>
                                        <td class="text-end">
                                          <div class="d-flex flex-wrap justify-content-end gap-1">
                                            <?php if ($canCashSettle): ?>
                                              <button type="button"
                                                class="btn btn-sm btn-success btn-loan-cash-settle"
                                                data-bs-toggle="modal"
                                                data-bs-target="#loanCashSettleModal"
                                                data-loan-id="<?= (int)$r['id'] ?>"
                                                data-remaining="<?= number_format($remaining, 2, '.', '') ?>"
                                                data-loan-date="<?= htmlspecialchars($r['tx_date'], ENT_QUOTES) ?>"
                                                data-loan-desc="<?= htmlspecialchars((string)($r['description'] ?? ''), ENT_QUOTES) ?>"
                                                title="Record a payment: from salary, cash, bank transfer or cheque">
                                                <i class="bi bi-cash-coin me-1"></i>Record payment
                                              </button>
                                            <?php elseif (($r['status'] ?? '') === 'settled' || $remaining <= 0.005): ?>
                                              <span class="small text-success"><i class="bi bi-check-circle me-1"></i>Fully recovered</span>
                                            <?php endif; ?>
                                            <?php if ($canManageLoans && !$isPending && !$isRejected): ?>
                                              <?= $payReceiptBtn('loan', (int)$r['id'], $loanPaysById[(int)$r['id']] ?? []) ?>
                                            <?php endif; ?>
                                            <?php if ($isOwner): ?>
                                              <?php if ($isPending): ?>
                                                <button class="btn btn-sm btn-outline-success" data-bs-toggle="modal" data-bs-target="#approveCashAdvanceModal<?= (int)$r['id'] ?>">Approve</button>
                                                <button class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#rejectCashAdvanceModal<?= (int)$r['id'] ?>">Reject</button>
                                              <?php endif; ?>
                                              <form method="post" class="d-inline" onsubmit="return confirm('Delete this loan / advance entry?')">
                                                <?php csrf_field(); ?>
                                                <input type="hidden" name="del_cash_adv" value="<?= (int)$r['id'] ?>">
                                                <button class="btn btn-sm btn-outline-danger">Delete</button>
                                              </form>
                                            <?php elseif ($isWorkerSelfService && !$canCashSettle): ?>
                                              <span class="text-muted small">—</span>
                                            <?php endif; ?>
                                          </div>
                                        </td>
                                      </tr>
                                    <?php endforeach; endif; ?>
                                    </tbody>
                                  </table>
                                </div>
                              </div>
                            </div>

                            <?php if (!$isWorkerSelfService): ?>
                            <!-- Cash repayment modal (shared) -->
                            <div class="modal fade" id="loanCashSettleModal" tabindex="-1" aria-labelledby="loanCashSettleModalLabel" aria-hidden="true">
                              <div class="modal-dialog">
                                <form method="post" action="loan_settle_cash.php" class="modal-content">
                                  <?php csrf_field(); ?>
                                  <input type="hidden" name="type" value="loan">
                                  <input type="hidden" name="id" id="loanCashSettleId" value="">
                                  <input type="hidden" name="employee_id" value="<?= (int)$emp['id'] ?>">
                                  <input type="hidden" name="return" value="employee_view.php?id=<?= (int)$emp['id'] ?>#tab-cashadv">
                                  <div class="modal-header">
                                    <h5 class="modal-title" id="loanCashSettleModalLabel"><i class="bi bi-cash-coin me-2 text-success"></i>Record payment</h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                  </div>
                                  <div class="modal-body">
                                    <div class="alert alert-light border small mb-3">
                                      Choose <strong>From salary</strong> when it was taken from the salary, or how the employee paid the company directly.
                                      Recording it here does <strong>not</strong> change any payslip. An amount applied in Build Payroll is recorded by itself, so do not enter it again.
                                    </div>
                                    <div class="mb-2 small text-muted" id="loanCashSettleMeta"></div>
                                    <div class="mb-3">
                                      <label class="form-label">Outstanding balance</label>
                                      <div class="form-control-plaintext fw-semibold" id="loanCashSettleRemainingLabel">—</div>
                                    </div>
                                    <div class="mb-3">
                                      <label class="form-label" for="loanCashSettleAmount">Amount received (AED)</label>
                                      <input type="number" step="0.01" min="0.01" class="form-control" name="amount" id="loanCashSettleAmount" required>
                                      <div class="form-text">Partial repayments are allowed. Cannot exceed outstanding.</div>
                                    </div>
                                    <div class="mb-3">
                                      <label class="form-label" for="loanCashSettlePaidBy">Paid by</label>
                                      <select class="form-select" name="paid_by" id="loanCashSettlePaidBy">
                                        <option value="salary" selected>From salary</option>
                                        <?php foreach (hr_settle_modes() as $modeKey => $modeLabel): ?><option value="<?= $modeKey ?>"><?= $modeLabel ?></option><?php endforeach; ?>
                                      </select>
                                    </div>
                                    <div class="mb-3">
                                      <label class="form-label" for="loanCashSettleDate">Payment date</label>
                                      <input type="date" class="form-control" name="settle_date" id="loanCashSettleDate" value="<?= date('Y-m-d') ?>" required>
                                    </div>
                                    <div class="mb-0">
                                      <label class="form-label" for="loanCashSettleNotes">Notes (optional)</label>
                                      <input type="text" class="form-control" name="notes" id="loanCashSettleNotes" placeholder="e.g. Cash received by reception / bank transfer ref">
                                    </div>
                                  </div>
                                  <div class="modal-footer">
                                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                                    <button type="submit" class="btn btn-success">Save payment</button>
                                  </div>
                                </form>
                              </div>
                            </div>
                            <script>
                            (function () {
                              var modal = document.getElementById('loanCashSettleModal');
                              if (!modal) return;
                              modal.addEventListener('show.bs.modal', function (event) {
                                var btn = event.relatedTarget;
                                if (!btn) return;
                                var id = btn.getAttribute('data-loan-id') || '';
                                var rem = btn.getAttribute('data-remaining') || '0';
                                var date = btn.getAttribute('data-loan-date') || '';
                                var desc = btn.getAttribute('data-loan-desc') || '';
                                document.getElementById('loanCashSettleId').value = id;
                                document.getElementById('loanCashSettleRemainingLabel').textContent = Number(rem).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}) + ' AED';
                                var amount = document.getElementById('loanCashSettleAmount');
                                amount.max = rem;
                                amount.value = rem;
                                var meta = 'Loan #' + id + (date ? ' · issued ' + date : '');
                                if (desc) meta += ' · ' + desc;
                                document.getElementById('loanCashSettleMeta').textContent = meta;
                              });
                            })();
                            </script>
                            <?php endif; ?>

                            <div class="card border-0 shadow-sm mb-3 loan-history-card">
                              <div class="card-header bg-white">
                                <strong>Activity history</strong>
                                <div class="small text-muted">Issues, payroll applications, and cash repayments.</div>
                              </div>
                              <div class="card-body p-0">
                                <div class="table-responsive">
                                  <table class="table table-sm align-middle mb-0">
                                    <thead class="table-light">
                                      <tr><th>Date</th><th>Event</th><th class="text-end">Amount (AED)</th></tr>
                                    </thead>
                                    <tbody>
                                    <?php if (!$loanHistoryRows): ?>
                                      <tr><td colspan="3" class="text-muted text-center py-3">No history yet.</td></tr>
                                    <?php else: foreach (array_slice($loanHistoryRows, 0, 40) as $hRow): ?>
                                      <tr>
                                        <td class="text-nowrap"><?= htmlspecialchars((string)$hRow['date']) ?></td>
                                        <td>
                                          <?= htmlspecialchars((string)$hRow['label']) ?>
                                          <?php if ($canManageLoans && ($hRow['type'] ?? '') === 'loan_settlement' && !empty($hRow['meta']['id']) && !empty($hRow['meta']['loan_id'])): ?>
                                            · <a href="payment_receipt.php?type=loan&amp;pay=<?= (int)$hRow['meta']['id'] ?>" target="_blank">Receipt</a>
                                          <?php endif; ?>
                                        </td>
                                        <td class="text-end"><?= number_format((float)$hRow['amount'], 2) ?></td>
                                      </tr>
                                    <?php endforeach; endif; ?>
                                    </tbody>
                                  </table>
                                </div>
                              </div>
                            </div>

                            <div class="card border-0 shadow-sm mb-3 loan-history-card">
                              <div class="card-header bg-white">
                                <strong>Recovered via payroll</strong>
                                <div class="small text-muted">Amounts deducted on posted / saved payroll runs for this employee.</div>
                              </div>
                              <div class="card-body p-0">
                                <div class="table-responsive">
                                  <table class="table table-sm align-middle mb-0">
                                    <thead class="table-light">
                                      <tr>
                                        <th>Period</th>
                                        <th>Run status</th>
                                        <th class="text-end">Applied (AED)</th>
                                        <th class="text-end">Payslip</th>
                                      </tr>
                                    </thead>
                                    <tbody>
                                      <?php if (!$cashAppliedRows): ?>
                                        <tr><td colspan="4" class="text-center text-muted py-3">No payroll deductions yet.</td></tr>
                                      <?php else: foreach ($cashAppliedRows as $row): ?>
                                        <?php
                                          $status = strtolower($row['status'] ?? '');
                                          $badgeMap = ['draft'=>'warning','open'=>'primary','finalized'=>'success','paid'=>'success','cancelled'=>'dark'];
                                          $badgeClass = $badgeMap[$status] ?? 'secondary';
                                        ?>
                                        <tr>
                                          <td class="text-nowrap"><?= htmlspecialchars($row['period_from']) ?> → <?= htmlspecialchars($row['period_to']) ?></td>
                                          <td><span class="badge text-bg-<?= $badgeClass ?>"><?= htmlspecialchars(ucfirst($row['status'])) ?></span></td>
                                          <td class="text-end"><?= number_format((float)$row['adv_applied'], 2) ?></td>
                                          <td class="text-end">
                                            <a class="btn btn-sm btn-outline-primary"
                                               href="payslip?run_id=<?= (int)$row['run_id'] ?>&employee_id=<?= (int)$emp['id'] ?>"
                                               target="_blank">View</a>
                                          </td>
                                        </tr>
                                      <?php endforeach; endif; ?>
                                    </tbody>
                                  </table>
                                </div>
                              </div>
                            </div>
                          </div>

                          <style>
                          /* Attachments on a bonus / deduction / loan row: one small chip per file, and an add chip. */
                          .adj-files { display: flex; flex-wrap: wrap; gap: .3rem; align-items: center; }
                          .adj-chip { display: inline-flex; align-items: center; gap: .15rem; padding: .12rem .2rem .12rem .55rem;
                            border: 1px solid #d9dee6; border-radius: 999px; background: #f8fafc; font-size: .8rem; line-height: 1.5; white-space: nowrap; }
                          .adj-chip a { color: #1f2937; text-decoration: none; font-weight: 500; }
                          .adj-chip a:hover { color: #0d6efd; }
                          .adj-x { border: 0; background: transparent; color: #9ca3af; width: 1.3rem; height: 1.3rem; border-radius: 50%;
                            padding: 0; font-size: 1rem; line-height: 1; cursor: pointer; }
                          .adj-x:hover { background: #fee2e2; color: #dc2626; }
                          .adj-add { display: inline-flex; align-items: center; gap: .25rem; margin: 0; padding: .12rem .65rem;
                            border: 1px dashed #b6bdc8; border-radius: 999px; color: #6b7280; font-size: .8rem; line-height: 1.5;
                            white-space: nowrap; cursor: pointer; }
                          .adj-add:hover { border-color: #0d6efd; color: #0d6efd; background: #f0f6ff; }
                          </style>
                          <!-- Bonus -->
                          <div class="tab-pane fade" id="tab-bonus">
                            <div class="card mt-3">
                              <div class="card-body">
                                <div class="d-flex align-items-center mb-3">
                                  <h6 class="mb-0">Bonus</h6>
                                  <div class="ms-auto small text-muted">
                                    Total: <strong><?= number_format($bonusTotal,2) ?></strong>
                                  </div>
                                </div>

                                <?php if($bonus_msg): ?><div class="alert alert-success py-2"><?= htmlspecialchars($bonus_msg) ?></div><?php endif; ?>
                                <?php if($bonus_err): ?><div class="alert alert-danger py-2"><?= htmlspecialchars($bonus_err) ?></div><?php endif; ?>

                                <?php if ($canManageLoans): ?>
                                <form method="post" enctype="multipart/form-data" class="row g-2 mb-3">
                                  <?php csrf_field(); ?>
                                  <input type="hidden" name="add_bonus" value="1">
                                  <?php $bonusMonthOn = hr_bonus_month_ready($conn); $bonusFilesOn = hr_adj_ready($conn, 'bonus'); ?>
                                  <div class="col-md-<?= $bonusMonthOn ? 2 : 3 ?>">
                                    <label class="form-label">Amount <span class="text-danger">*</span></label>
                                    <input type="number" name="bonus_amount" step="0.01" min="0.01" class="form-control" required>
                                  </div>
                                  <?php if ($bonusMonthOn): ?>
                                  <div class="col-md-2">
                                    <label class="form-label">Month <span class="text-danger">*</span></label>
                                    <input type="month" name="bonus_month" value="<?= date('Y-m') ?>" class="form-control" required title="The payroll month this bonus is paid in">
                                  </div>
                                  <?php endif; ?>
                                  <div class="col-md-<?= ($bonusMonthOn ? 12 : 12) - ($bonusMonthOn ? 4 : 3) - ($bonusFilesOn ? 4 : 0) ?>">
                                    <label class="form-label">Description <span class="text-danger">*</span></label>
                                    <input type="text" name="bonus_description" maxlength="500" class="form-control" required>
                                  </div>
                                  <?php if (hr_adj_ready($conn, 'bonus')): ?>
                                  <div class="col-md-4">
                                    <label class="form-label">Upload attachments <span class="text-muted">(optional)</span></label>
                                    <input type="file" name="bonus_files[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp" class="form-control">
                                  </div>
                                  <?php endif; ?>
                                  <div class="col-12">
                                    <button class="btn btn-primary">Add Bonus</button>
                                    <button type="button" class="btn btn-outline-secondary ms-1" data-bs-toggle="modal" data-bs-target="#bonusHistoryModal"><i class="bi bi-clock-history"></i> History</button>
                                  </div>
                                </form>
                                <?php endif; ?>

                                <div class="table-responsive">
                                  <table class="table table-bordered align-middle table-sm">
                                    <thead class="table-light">
                                      <tr>
                                        <th style="width:110px;">Date</th>
                                        <?php if (hr_bonus_month_ready($conn)): ?><th style="width:110px;">Month</th><?php endif; ?>
                                        <th style="width:130px;">Amount</th>
                                        <th>Description</th>
                                        <?php if ($canManageLoans && hr_adj_ready($conn, 'bonus')): ?>
                                        <th style="min-width:170px;">Attachments</th>
                                        <?php endif; ?>
                                        <th style="width:200px;">Added by</th>
                                        <?php if ($canManageLoans): ?>
                                        <th style="width:210px;" class="text-end">Actions</th>
                                        <?php endif; ?>
                                      </tr>
                                    </thead>
                                    <tbody>
                                      <?php if (!$bonusRows): ?>
                                      <tr><td colspan="<?= ($canManageLoans ? (hr_adj_ready($conn, 'bonus') ? 6 : 5) : 4) + (hr_bonus_month_ready($conn) ? 1 : 0) ?>" class="text-center text-muted py-4">No bonuses yet.</td></tr>
                                      <?php else: foreach ($bonusRows as $bonusRow): ?>
                                      <tr>
                                        <td><?= htmlspecialchars((string)$bonusRow['bonus_date']) ?></td>
                                        <?php if (hr_bonus_month_ready($conn)): ?>
                                        <td><?php if (!empty($bonusRow['pay_month'])): ?><?= htmlspecialchars(date('M Y', strtotime((string)$bonusRow['pay_month']))) ?><?php else: ?><span class="text-muted" title="Saved before months existed. Paid in the next payroll run.">&mdash;</span><?php endif; ?></td>
                                        <?php endif; ?>
                                        <td><?= number_format((float)$bonusRow['amount'],2) ?></td>
                                        <td><?= htmlspecialchars((string)$bonusRow['description']) ?></td>
                                        <?php if ($canManageLoans && hr_adj_ready($conn, 'bonus')): ?>
                                        <td>
                                          <?php $adjList = hr_adj_files($bonusRow['attachments_json'] ?? null); ?>
                                          <div class="adj-files">
                                            <?php foreach ($adjList as $adjN => $adjRel): $adjPdf = strtolower(pathinfo($adjRel, PATHINFO_EXTENSION)) === 'pdf'; ?>
                                            <span class="adj-chip">
                                              <a href="adjustment_file.php?type=bonus&amp;id=<?= (int)$bonusRow['id'] ?>&amp;n=<?= (int)$adjN ?>" target="_blank" rel="noopener" title="Open"><i class="bi <?= $adjPdf ? 'bi-file-earmark-pdf text-danger' : 'bi-file-earmark-image text-primary' ?>"></i> <?= $adjPdf ? 'PDF' : 'Image' ?> <?= (int)$adjN + 1 ?></a>
                                              <button type="submit" form="adjRm-bonus-<?= (int)$bonusRow['id'] ?>-<?= (int)$adjN ?>" class="adj-x" title="Remove this file" aria-label="Remove this file">&times;</button>
                                            </span>
                                            <form method="post" id="adjRm-bonus-<?= (int)$bonusRow['id'] ?>-<?= (int)$adjN ?>" class="d-none" onsubmit="return confirm('Remove this file?')">
                                              <?php csrf_field(); ?>
                                              <input type="hidden" name="remove_adj" value="bonus">
                                              <input type="hidden" name="adj_id" value="<?= (int)$bonusRow['id'] ?>">
                                              <input type="hidden" name="adj_n" value="<?= (int)$adjN ?>">
                                            </form>
                                            <?php endforeach; ?>
                                            <?php if (count($adjList) < HR_ADJ_MAX_FILES): ?>
                                            <form method="post" enctype="multipart/form-data" class="m-0">
                                              <?php csrf_field(); ?>
                                              <input type="hidden" name="attach_adj" value="bonus">
                                              <input type="hidden" name="adj_id" value="<?= (int)$bonusRow['id'] ?>">
                                              <label class="adj-add" title="PDF or image, up to 10 MB each. You can pick several.">
                                                <i class="bi bi-plus-lg"></i> <?= $adjList ? 'Add' : 'Attach file' ?>
                                                <input type="file" name="adj_files[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp" hidden onchange="if (this.files.length) this.form.submit()">
                                              </label>
                                            </form>
                                            <?php endif; ?>
                                          </div>
                                        </td>
                                        <?php endif; ?>
                                        <td>
                                          <?= htmlspecialchars((string)($bonusRow['added_by'] ?? '—')) ?>
                                          <?php $bonusUpd = $bonusUpdatedBy[(int)$bonusRow['id']] ?? null; if ($bonusUpd && $bonusUpd['by'] !== ''): ?>
                                          <div class="small text-muted" title="<?= htmlspecialchars($bonusUpd['when']) ?>">Updated by <?= htmlspecialchars($bonusUpd['by']) ?></div>
                                          <?php endif; ?>
                                        </td>
                                        <?php if ($canManageLoans): ?>
                                        <td class="text-end">
                                          <?php if (!empty($bonusRow['paid_run_id'])): ?>
                                          <a class="small text-success" href="payroll_run_view.php?id=<?= (int)$bonusRow['paid_run_id'] ?>">Paid · Run #<?= (int)$bonusRow['paid_run_id'] ?></a>
                                          <?php if ($bonusRow['paid_run_type'] === 'cash'): ?>
                                          <form method="post" class="d-inline ms-1" onsubmit="return confirm('This bonus is already paid in payroll run #<?= (int)$bonusRow['paid_run_id'] ?>. Delete it? The run\'s bonus and net pay go down by <?= number_format((float)$bonusRow['amount'],2) ?> and a reversing accounting journal is posted.')">
                                            <?php csrf_field(); ?>
                                            <input type="hidden" name="del_bonus" value="<?= (int)$bonusRow['id'] ?>">
                                            <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i> Delete</button>
                                          </form>
                                          <?php endif; ?>
                                          <?php else: ?>
                                          <button type="button" class="btn btn-sm btn-outline-primary"
                                                  data-bs-toggle="modal" data-bs-target="#bonusEditModal"
                                                  data-bonus-id="<?= (int)$bonusRow['id'] ?>"
                                                  data-bonus-amount="<?= number_format((float)$bonusRow['amount'],2,'.','') ?>"
                                                  data-bonus-month="<?= htmlspecialchars(substr((string)($bonusRow['pay_month'] ?: $bonusRow['bonus_date']), 0, 7)) ?>"
                                                  data-bonus-description="<?= htmlspecialchars((string)$bonusRow['description'], ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-pencil-square"></i> Edit</button>
                                          <form method="post" class="d-inline" onsubmit="return confirm('Delete this bonus?')">
                                            <?php csrf_field(); ?>
                                            <input type="hidden" name="del_bonus" value="<?= (int)$bonusRow['id'] ?>">
                                            <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i> Delete</button>
                                          </form>
                                          <?php endif; ?>
                                        </td>
                                        <?php endif; ?>
                                      </tr>
                                      <?php endforeach; endif; ?>
                                    </tbody>
                                  </table>
                                </div>
                              </div>
                            </div>
                          </div>

                          <?php if (!$workerReadOnly): ?>
                          <?php if ($billsReady): ?>
                          <!-- Bills: an approved amount per day/week/month/year; only a spend amount over it is entered, and the excess goes to Deductions -->
                          <div class="tab-pane fade" id="tab-bills">
                            <div class="card mt-3">
                              <div class="card-body">
                                <div class="d-flex align-items-center mb-3">
                                  <h6 class="mb-0">Bills</h6>
                                  <div class="ms-auto small text-muted">Every period is taken as within the approved amount. Enter the spend amount only when it goes over — the excess is added to <strong>Deductions</strong>.</div>
                                </div>

                                <?php if ($bill_msg): ?><div class="alert alert-success py-2"><?= htmlspecialchars($bill_msg) ?></div><?php endif; ?>
                                <?php if ($bill_err): ?><div class="alert alert-danger py-2"><?= htmlspecialchars($bill_err) ?></div><?php endif; ?>

                                <h6 class="fw-semibold mb-2">Bill items</h6>
                                <table class="table table-bordered align-middle table-sm mb-2">
                                  <thead class="table-light">
                                    <tr>
                                      <th>Item</th>
                                      <th style="width:100px;">Frequency</th>
                                      <th style="width:120px;" class="text-end">Approved</th>
                                      <th style="width:230px;">Current period</th>
                                      <th style="width:100px;">Status</th>
                                      <th class="text-end" style="width:230px;">Actions</th>
                                    </tr>
                                  </thead>
                                  <tbody>
                                  <?php if (!$billItems): ?>
                                    <tr><td colspan="6" class="text-center text-muted py-3">No bill items yet. Tick <strong>Has bill</strong> on an asset in the Assets tab, or add an item without an asset below.</td></tr>
                                  <?php else: foreach ($billItems as $bi): $biKey = str_replace(':', '', $bi['key']); ?>
                                    <tr>
                                      <td class="fw-semibold"><?= htmlspecialchars($bi['name']) ?>
                                        <div class="small text-muted fw-normal"><?= $bi['kind'] === 'asset' ? 'Asset' : 'No asset' ?> · from <?= htmlspecialchars(date('j M Y', strtotime($bi['start_date']))) ?></div>
                                      </td>
                                      <td><?= htmlspecialchars(hr_bills_frequencies()[$bi['frequency']]) ?></td>
                                      <td class="text-end"><?= number_format($bi['approved'], 2) ?> <span class="small text-muted d-block"><?= hr_bills_per($bi['frequency']) ?></span></td>
                                      <td class="small">
                                        <?= htmlspecialchars($bi['period_label']) ?>:
                                        <?php if ($bi['period_excess'] !== null && $bi['period_excess'] > 0.005): ?>
                                          <span class="badge text-bg-danger"><?= number_format($bi['period_excess'], 2) ?> excess</span>
                                        <?php elseif ($bi['start_date'] > date('Y-m-d')): ?>
                                          <span class="badge text-bg-light border">Not started</span>
                                        <?php else: ?>
                                          <span class="badge text-bg-success">Within limit</span>
                                        <?php endif; ?>
                                      </td>
                                      <td><span class="badge text-bg-<?= $bi['active'] ? 'success' : 'secondary' ?>"><?= htmlspecialchars($bi['status']) ?></span></td>
                                      <td class="text-end">
                                        <?php if ($bi['active']): ?>
                                          <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="collapse" data-bs-target="#billActual<?= $biKey ?>">Enter spend</button>
                                        <?php endif; ?>
                                        <?php if ($bi['kind'] === 'item'): ?>
                                          <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#billItemEdit<?= $biKey ?>">Edit</button>
                                          <form method="post" class="d-inline" onsubmit="return confirm('Delete this bill item?')">
                                            <?php csrf_field(); ?>
                                            <input type="hidden" name="del_bill_item" value="<?= (int)$bi['id'] ?>">
                                            <button class="btn btn-sm btn-outline-danger">Delete</button>
                                          </form>
                                        <?php else: ?>
                                          <div class="small text-muted">Edit in the Assets tab</div>
                                        <?php endif; ?>
                                      </td>
                                    </tr>
                                    <?php if ($bi['active']): ?>
                                    <tr class="collapse" id="billActual<?= $biKey ?>">
                                      <td colspan="6" class="bg-light">
                                        <form method="post" enctype="multipart/form-data" class="row g-2 align-items-end bill-actual-form" data-approved="<?= number_format($bi['approved'], 2, '.', '') ?>">
                                          <?php csrf_field(); ?>
                                          <input type="hidden" name="add_bill" value="1">
                                          <input type="hidden" name="bill_item" value="<?= htmlspecialchars($bi['key']) ?>">
                                          <div class="col-md-2">
                                            <label class="form-label small"><?= $bi['frequency'] === 'weekly' ? 'Week (any day in it)' : ($bi['frequency'] === 'daily' ? 'Day' : ($bi['frequency'] === 'yearly' ? 'Year' : 'Month')) ?></label>
                                            <?= hr_bills_period_input($bi['frequency'], $bi['start_date']) ?>
                                          </div>
                                          <div class="col-md-2">
                                            <label class="form-label small">Spend amount *</label>
                                            <input type="number" name="bill_amount" step="0.01" min="0" class="form-control form-control-sm bill-actual-amount" required>
                                          </div>
                                          <div class="col-md-3">
                                            <label class="form-label small">Evidence</label>
                                            <input type="file" name="bill_evidence" accept=".pdf,.jpg,.jpeg,.png,.webp" class="form-control form-control-sm">
                                          </div>
                                          <div class="col-md-3">
                                            <label class="form-label small">Notes</label>
                                            <input name="bill_notes" maxlength="255" class="form-control form-control-sm" placeholder="Optional">
                                          </div>
                                          <div class="col-md-2 d-flex gap-2">
                                            <button class="btn btn-sm btn-primary">Save</button>
                                            <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#billActual<?= $biKey ?>">Cancel</button>
                                          </div>
                                          <div class="col-12 small bill-actual-hint text-muted">Approved <?= number_format($bi['approved'], 2) ?> <?= hr_bills_per($bi['frequency']) ?>. Evidence: PDF or image, up to 5 MB.</div>
                                        </form>
                                      </td>
                                    </tr>
                                    <?php endif; ?>
                                    <?php if ($bi['kind'] === 'item'): ?>
                                    <tr class="collapse" id="billItemEdit<?= $biKey ?>">
                                      <td colspan="6" class="bg-light">
                                        <form method="post" class="row g-2 align-items-end">
                                          <?php csrf_field(); ?>
                                          <input type="hidden" name="edit_bill_item" value="<?= (int)$bi['id'] ?>">
                                          <div class="col-md-3"><label class="form-label small">Item *</label><input name="item_name" value="<?= htmlspecialchars($bi['name']) ?>" maxlength="120" class="form-control form-control-sm" required></div>
                                          <div class="col-md-2"><label class="form-label small">Approved *</label><input type="number" name="approved_amount" step="0.01" min="0" value="<?= number_format($bi['approved'], 2, '.', '') ?>" class="form-control form-control-sm" required></div>
                                          <div class="col-md-2">
                                            <label class="form-label small">Frequency</label>
                                            <select name="frequency" class="form-select form-select-sm">
                                              <?php foreach (hr_bills_frequencies() as $fk => $fl): ?><option value="<?= $fk ?>" <?= $bi['frequency'] === $fk ? 'selected' : '' ?>><?= $fl ?></option><?php endforeach; ?>
                                            </select>
                                          </div>
                                          <div class="col-md-2">
                                            <label class="form-label small">Status</label>
                                            <select name="item_status" class="form-select form-select-sm">
                                              <option value="active" <?= $bi['active'] ? 'selected' : '' ?>>Active</option>
                                              <option value="suspended" <?= !$bi['active'] ? 'selected' : '' ?>>Suspended</option>
                                            </select>
                                          </div>
                                          <div class="col-md-3 d-flex gap-2">
                                            <button class="btn btn-sm btn-primary">Save</button>
                                            <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#billItemEdit<?= $biKey ?>">Cancel</button>
                                          </div>
                                          <div class="col-12 small text-muted">A new approved amount or frequency applies to spend amounts entered from now on; entries already made keep theirs.</div>
                                        </form>
                                      </td>
                                    </tr>
                                    <?php endif; ?>
                                  <?php endforeach; endif; ?>
                                  </tbody>
                                </table>
                                <details class="mb-4">
                                  <summary class="small fw-semibold text-primary" style="cursor:pointer">+ Add an item without an asset (e.g. fuel)</summary>
                                  <form method="post" enctype="multipart/form-data" class="row g-2 mt-1">
                                    <?php csrf_field(); ?>
                                    <input type="hidden" name="add_bill_item" value="1">
                                    <div class="col-md-2"><label class="form-label">Item *</label><input name="item_name" class="form-control" maxlength="120" required placeholder="e.g. Fuel"></div>
                                    <div class="col-md-2"><label class="form-label">Approved *</label><input type="number" name="approved_amount" step="0.01" min="0" class="form-control" required></div>
                                    <div class="col-md-2">
                                      <label class="form-label">Frequency</label>
                                      <select name="frequency" class="form-select">
                                        <?php foreach (hr_bills_frequencies() as $fk => $fl): ?><option value="<?= $fk ?>" <?= $fk === 'monthly' ? 'selected' : '' ?>><?= $fl ?></option><?php endforeach; ?>
                                      </select>
                                    </div>
                                    <div class="col-md-2"><label class="form-label">Start date</label><input type="date" name="start_date" value="<?= date('Y-m-d') ?>" class="form-control"></div>
                                    <div class="col-md-2"><label class="form-label">Spend this period</label><input type="number" name="bill_amount" step="0.01" min="0" class="form-control" placeholder="Optional"></div>
                                    <div class="col-md-2"><label class="form-label">Evidence</label><input type="file" name="bill_evidence" accept=".pdf,.jpg,.jpeg,.png,.webp" class="form-control"></div>
                                    <div class="col-md-4"><label class="form-label">Notes</label><input name="item_notes" class="form-control" maxlength="255" placeholder="Optional"></div>
                                    <div class="col-12 d-flex align-items-center gap-3">
                                      <button class="btn btn-primary">Add item</button>
                                      <span class="small text-muted">Leave <em>Spend this period</em> blank to add the item only. If it is over the approved amount, the excess goes to Deductions.</span>
                                    </div>
                                  </form>
                                </details>

                                <h6 class="fw-semibold mb-2">Excess history</h6>
                                <div class="table-responsive">
                                  <table class="table table-bordered align-middle table-sm mb-0">
                                    <thead class="table-light">
                                      <tr>
                                        <th style="width:150px;">Period</th>
                                        <th>Item</th>
                                        <th class="text-end" style="width:100px;">Approved</th>
                                        <th class="text-end" style="width:100px;">Spend</th>
                                        <th class="text-end" style="width:100px;">Excess</th>
                                        <th style="width:190px;">Deduction</th>
                                        <th style="width:80px;">Evidence</th>
                                        <th>Notes</th>
                                        <th style="width:150px;">Status</th>
                                        <th class="text-end" style="width:200px;">Actions</th>
                                      </tr>
                                    </thead>
                                    <tbody>
                                    <?php if (!$billRows): ?>
                                      <tr><td colspan="10" class="text-center text-muted py-3">No excess entered. Periods without an entry are within the approved amount.</td></tr>
                                    <?php else: foreach ($billRows as $br): ?>
                                      <tr>
                                        <td><?= htmlspecialchars($br['period_label']) ?> <span class="small text-muted d-block"><?= htmlspecialchars(hr_bills_frequencies()[$br['frequency']] ?? '') ?></span></td>
                                        <td class="fw-semibold"><?= htmlspecialchars($br['item_name']) ?></td>
                                        <td class="text-end"><?= number_format((float)$br['approved_amount'], 2) ?></td>
                                        <td class="text-end"><?= number_format((float)$br['bill_amount'], 2) ?></td>
                                        <td class="text-end <?= (float)$br['excess_amount'] > 0.005 ? 'text-danger fw-semibold' : 'text-muted' ?>"><?= number_format((float)$br['excess_amount'], 2) ?></td>
                                        <td class="small">
                                          <?php if ((float)$br['excess_amount'] <= 0.005): ?>
                                            <span class="badge text-bg-success">Within limit</span>
                                          <?php elseif ($br['deduction_id']): ?>
                                            Deduction #<?= (int)$br['deduction_id'] ?> · <?= number_format((float)$br['ded_amount'], 2) ?>
                                            <div class="text-muted">Remaining <?= number_format((float)$br['ded_remaining'], 2) ?><?= $br['taken'] ? ' · <span class="text-warning">taken in payroll / cash</span>' : '' ?></div>
                                          <?php else: ?>
                                            <span class="badge text-bg-warning text-dark" title="The deduction was deleted from the Deductions tab">Deduction removed</span>
                                          <?php endif; ?>
                                        </td>
                                        <td>
                                          <?php if (!empty($br['evidence_path'])): ?>
                                            <a href="bill_file.php?id=<?= (int)$br['id'] ?>" target="_blank" class="btn btn-sm btn-outline-secondary" title="<?= htmlspecialchars((string)$br['evidence_name']) ?>">View</a>
                                          <?php else: ?><span class="text-muted">—</span><?php endif; ?>
                                        </td>
                                        <td class="small"><?= htmlspecialchars((string)($br['notes'] ?? '')) ?></td>
                                        <td class="small">
                                          <?php if ($br['approved']): ?>
                                            <span class="badge text-bg-success">Approved</span>
                                            <div class="text-muted"><?= $br['approved_run_id'] ? 'In payroll run #' . (int)$br['approved_run_id'] : 'By HR' ?><?= $br['approved_at'] ? ' · ' . htmlspecialchars(date('j M Y', strtotime($br['approved_at']))) : '' ?></div>
                                          <?php else: ?>
                                            <span class="badge text-bg-warning text-dark">Pending</span>
                                          <?php endif; ?>
                                        </td>
                                        <td class="text-end">
                                          <?php if ($br['approved']): ?>
                                            <span class="small text-muted">Locked</span>
                                          <?php else: ?>
                                          <form method="post" class="d-inline" onsubmit="return confirm('Approve this entry? It can no longer be edited or deleted.')">
                                            <?php csrf_field(); ?>
                                            <input type="hidden" name="approve_bill" value="<?= (int)$br['id'] ?>">
                                            <button class="btn btn-sm btn-success">Approve</button>
                                          </form>
                                          <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#billEdit<?= (int)$br['id'] ?>">Edit</button>
                                          <?php if (!$br['locked']): ?>
                                          <form method="post" class="d-inline" onsubmit="return confirm('Delete this entry<?= $br['deduction_id'] ? ' and its deduction' : '' ?>?')">
                                            <?php csrf_field(); ?>
                                            <input type="hidden" name="del_bill" value="<?= (int)$br['id'] ?>">
                                            <button class="btn btn-sm btn-outline-danger">Delete</button>
                                          </form>
                                          <?php endif; ?>
                                          <?php endif; ?>
                                        </td>
                                      </tr>
                                      <?php if (!$br['approved']): ?>
                                      <tr class="collapse" id="billEdit<?= (int)$br['id'] ?>">
                                        <td colspan="10" class="bg-light">
                                          <form method="post" enctype="multipart/form-data" class="row g-2 align-items-end">
                                            <?php csrf_field(); ?>
                                            <input type="hidden" name="edit_bill" value="<?= (int)$br['id'] ?>">
                                            <div class="col-md-2">
                                              <label class="form-label small">Spend amount</label>
                                              <input type="number" name="bill_amount" step="0.01" min="0" value="<?= number_format((float)$br['bill_amount'], 2, '.', '') ?>" class="form-control form-control-sm" <?= $br['locked'] ? 'readonly title="Already taken in payroll or cash — the amount can no longer change"' : '' ?> required>
                                            </div>
                                            <div class="col-md-4">
                                              <label class="form-label small">Notes</label>
                                              <input name="bill_notes" value="<?= htmlspecialchars((string)($br['notes'] ?? '')) ?>" maxlength="255" class="form-control form-control-sm">
                                            </div>
                                            <div class="col-md-3">
                                              <label class="form-label small"><?= !empty($br['evidence_path']) ? 'Replace evidence' : 'Add evidence' ?></label>
                                              <input type="file" name="bill_evidence" accept=".pdf,.jpg,.jpeg,.png,.webp" class="form-control form-control-sm">
                                              <?php if (!empty($br['evidence_path'])): ?>
                                                <div class="form-check small mt-1"><input class="form-check-input" type="checkbox" name="remove_evidence" value="1" id="rmEv<?= (int)$br['id'] ?>"><label class="form-check-label" for="rmEv<?= (int)$br['id'] ?>">Remove current file</label></div>
                                              <?php endif; ?>
                                            </div>
                                            <div class="col-md-3 d-flex gap-2">
                                              <button class="btn btn-sm btn-primary">Save changes</button>
                                              <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#billEdit<?= (int)$br['id'] ?>">Cancel</button>
                                            </div>
                                            <?php if ($br['locked']): ?>
                                              <div class="col-12 small text-warning">Part of this entry's deduction has already been taken in payroll or cash, so only notes and evidence can change.</div>
                                            <?php else: ?>
                                              <div class="col-12 small text-muted">Bringing the spend amount within the approved <?= number_format((float)$br['approved_amount'], 2) ?> removes the entry and its deduction.</div>
                                            <?php endif; ?>
                                          </form>
                                        </td>
                                      </tr>
                                      <?php endif; ?>
                                    <?php endforeach; endif; ?>
                                    </tbody>
                                  </table>
                                </div>
                              </div>
                            </div>
                          </div>
                          <script>
                          // Enter actual: say live whether the amount is over the approved one.
                          document.querySelectorAll('.bill-actual-form').forEach(function (form) {
                            var approved = parseFloat(form.getAttribute('data-approved')) || 0;
                            var amt = form.querySelector('.bill-actual-amount');
                            var hint = form.querySelector('.bill-actual-hint');
                            amt.addEventListener('input', function () {
                              var actual = parseFloat(amt.value);
                              if (isNaN(actual)) return;
                              var excess = Math.round((actual - approved) * 100) / 100;
                              if (excess > 0) {
                                hint.className = 'col-12 small bill-actual-hint text-danger fw-semibold';
                                hint.textContent = 'Excess ' + excess.toFixed(2) + ' over the approved ' + approved.toFixed(2) + ' will be added to Deductions.';
                              } else {
                                hint.className = 'col-12 small bill-actual-hint text-success';
                                hint.textContent = 'Within the approved ' + approved.toFixed(2) + ' — nothing will be deducted or stored.';
                              }
                            });
                          });

                          // Month picker: "Oct 2026" box, year arrows, 12 months; months after data-max are disabled.
                          (function () {
                            var names = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
                            document.querySelectorAll('.bill-month-picker').forEach(function (box) {
                              var hidden = box.querySelector('input[type=hidden]');
                              var toggle = box.querySelector('.bmp-toggle');
                              var label = box.querySelector('.bmp-label');
                              var pop = box.querySelector('.bmp-pop');
                              var yearEl = box.querySelector('.bmp-year');
                              var grid = box.querySelector('.bmp-grid');
                              var max = box.getAttribute('data-max') || '9999-12';
                              var shownYear = parseInt((hidden.value || max).slice(0, 4), 10);
                              function draw() {
                                yearEl.textContent = shownYear;
                                grid.innerHTML = '';
                                names.forEach(function (n, i) {
                                  var val = shownYear + '-' + String(i + 1).padStart(2, '0');
                                  var b = document.createElement('button');
                                  b.type = 'button';
                                  b.textContent = n;
                                  b.className = 'btn btn-sm ' + (val === hidden.value ? 'btn-primary' : 'btn-outline-secondary');
                                  if (val > max) { b.disabled = true; b.title = 'Future month'; }
                                  b.addEventListener('click', function () {
                                    hidden.value = val;
                                    label.textContent = n + ' ' + shownYear;
                                    pop.classList.add('d-none');
                                  });
                                  grid.appendChild(b);
                                });
                                box.querySelector('.bmp-next').disabled = ((shownYear + 1) + '-01') > max;
                              }
                              toggle.addEventListener('click', function () {
                                shownYear = parseInt((hidden.value || max).slice(0, 4), 10);
                                draw();
                                pop.classList.toggle('d-none');
                              });
                              box.querySelector('.bmp-prev').addEventListener('click', function () { shownYear--; draw(); });
                              box.querySelector('.bmp-next').addEventListener('click', function () { shownYear++; draw(); });
                              document.addEventListener('click', function (e) { if (!box.contains(e.target)) pop.classList.add('d-none'); });
                            });
                          })();
                          </script>
                          <?php endif; ?>

                          <!-- Deductions -->
                          <div class="tab-pane fade" id="tab-deduct">
                            <div class="card mt-3">
                              <div class="card-body">
                                <div class="d-flex align-items-center mb-3">
                                  <h6 class="mb-0">Fines / Deductions<?= $payHeadBadge((float)$dedIssued, (float)$dedAvail) ?></h6>
                                  <div class="ms-auto small text-muted">
                                    Issued: <strong><?= number_format($dedIssued,2) ?></strong> ·
                                    Applied: <strong><?= number_format($dedApplied,2) ?></strong> ·
                                    Available: <strong><?= number_format($dedAvail,2) ?></strong>
                                  </div>
                                </div>

                                <?php if($ded_msg): ?><div class="alert <?= preg_match('/not added|not saved|cannot be|exceeds|must be|not found/', $ded_msg) ? 'alert-warning' : 'alert-success' ?> py-2"><?= htmlspecialchars($ded_msg) ?></div><?php endif; ?>

                                <?php if (!$workerReadOnly): ?>
                                <form method="post" enctype="multipart/form-data" class="row g-2 mb-3">
                          <?php csrf_field(); ?>
                                  <input type="hidden" name="add_deduction" value="1">
                                  <div class="col-md-3">
                                    <label class="form-label">Date</label>
                                    <input type="date" name="tx_date" value="<?= date('Y-m-d') ?>" class="form-control" required>
                                  </div>
                                  <div class="col-md-3">
                                    <label class="form-label">Amount</label>
                                    <input type="number" name="amount" step="0.01" min="0" class="form-control" required>
                                  </div>
                                  <div class="col-md-3">
                                    <label class="form-label">Type</label>
                                    <select name="dtype" class="form-select">
                                      <option value="fine">fine</option>
                                      <option value="charge_duty">charge duty</option>
                                      <option value="uniform">uniform</option>
                                      <option value="other" selected>other</option>
                                    </select>
                                  </div>
                                  <div class="col-md-3">
                                    <label class="form-label">Notes</label>
                                    <input type="text" name="notes" class="form-control" placeholder="Optional">
                                  </div>
                                  <?php if ($canManageLoans && hr_adj_ready($conn, 'deduction')): ?>
                                  <div class="col-md-4">
                                    <label class="form-label">Upload attachments <span class="text-muted">(optional)</span></label>
                                    <input type="file" name="ded_files[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp" class="form-control">
                                  </div>
                                  <?php endif; ?>
                                  <div class="col-12">
                                    <button class="btn btn-primary">Add</button>
                                  </div>
                                </form>
                                <?php else: ?>
                                  <p class="text-muted small mb-3">Viewing only. Deductions updates are managed by HR.</p>
                                <?php endif; ?>

                                <div class="table-responsive">
                                  <table class="table table-bordered align-middle table-sm">
                                    <thead class="table-light">
                                      <tr>
                                        <th style="width:110px;">Date</th>
                                        <th style="width:110px;">Amount</th>
                                        <th style="width:100px;">Remaining</th>
                                        <th style="width:120px;">Status</th>
                                        <th style="width:120px;">Type</th>
                                        <th>Notes</th>
                                        <?php if ($canManageLoans && hr_adj_ready($conn, 'deduction')): ?>
                                        <th style="min-width:170px;">Attachments</th>
                                        <?php endif; ?>
                                        <th style="min-width:250px;" class="text-end">Actions</th>
                                      </tr>
                                    </thead>
                                    <tbody>
                                    <?php if(!$dedRows): ?>
                                      <tr><td colspan="<?= ($canManageLoans && hr_adj_ready($conn, 'deduction')) ? 8 : 7 ?>" class="text-center text-muted py-3">No entries.</td></tr>
                                    <?php else: foreach($dedRows as $r):
                                      $dedRem = isset($r['remaining_balance']) ? (float)$r['remaining_balance'] : (float)$r['amount'];
                                      if (($r['settle_status'] ?? '') === 'settled') $dedRem = 0;
                                      [$payLabel, $payColor] = hr_pay_status((float)$r['amount'], (float)$dedRem, (string)($r['settle_status'] ?? 'open'));
                                    ?>
                                      <tr>
                                        <td><?= htmlspecialchars($r['tx_date']) ?></td>
                                        <td><?= number_format($r['amount'],2) ?></td>
                                        <td><?= number_format($dedRem, 2) ?></td>
                                        <td><span class="badge text-bg-<?= $payColor ?>"><?= $payLabel ?></span></td>
                                        <td><span class="badge <?= ($r['dtype'] ?? '') === 'bill_excess' ? 'bg-warning text-dark' : 'bg-secondary' ?>"><?= htmlspecialchars(str_replace('_', ' ', (string)$r['dtype'])) ?></span></td>
                                        <td><?= htmlspecialchars($r['notes'] ?? '') ?></td>
                                        <?php if ($canManageLoans && hr_adj_ready($conn, 'deduction')): ?>
                                        <td>
                                          <?php $adjList = hr_adj_files($r['attachments_json'] ?? null); ?>
                                          <div class="adj-files">
                                            <?php foreach ($adjList as $adjN => $adjRel): $adjPdf = strtolower(pathinfo($adjRel, PATHINFO_EXTENSION)) === 'pdf'; ?>
                                            <span class="adj-chip">
                                              <a href="adjustment_file.php?type=deduction&amp;id=<?= (int)$r['id'] ?>&amp;n=<?= (int)$adjN ?>" target="_blank" rel="noopener" title="Open"><i class="bi <?= $adjPdf ? 'bi-file-earmark-pdf text-danger' : 'bi-file-earmark-image text-primary' ?>"></i> <?= $adjPdf ? 'PDF' : 'Image' ?> <?= (int)$adjN + 1 ?></a>
                                              <button type="submit" form="adjRm-deduction-<?= (int)$r['id'] ?>-<?= (int)$adjN ?>" class="adj-x" title="Remove this file" aria-label="Remove this file">&times;</button>
                                            </span>
                                            <form method="post" id="adjRm-deduction-<?= (int)$r['id'] ?>-<?= (int)$adjN ?>" class="d-none" onsubmit="return confirm('Remove this file?')">
                                              <?php csrf_field(); ?>
                                              <input type="hidden" name="remove_adj" value="deduction">
                                              <input type="hidden" name="adj_id" value="<?= (int)$r['id'] ?>">
                                              <input type="hidden" name="adj_n" value="<?= (int)$adjN ?>">
                                            </form>
                                            <?php endforeach; ?>
                                            <?php if (count($adjList) < HR_ADJ_MAX_FILES): ?>
                                            <form method="post" enctype="multipart/form-data" class="m-0">
                                              <?php csrf_field(); ?>
                                              <input type="hidden" name="attach_adj" value="deduction">
                                              <input type="hidden" name="adj_id" value="<?= (int)$r['id'] ?>">
                                              <label class="adj-add" title="PDF or image, up to 10 MB each. You can pick several.">
                                                <i class="bi bi-plus-lg"></i> <?= $adjList ? 'Add' : 'Attach file' ?>
                                                <input type="file" name="adj_files[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp" hidden onchange="if (this.files.length) this.form.submit()">
                                              </label>
                                            </form>
                                            <?php endif; ?>
                                          </div>
                                        </td>
                                        <?php endif; ?>
                                        <td class="text-end">
                                          <?php if (!$workerReadOnly && $dedRem > 0.005 && ($r['settle_status'] ?? 'open') === 'open'): ?>
                                            <button type="button" class="btn btn-sm btn-success"
                                              data-bs-toggle="modal" data-bs-target="#dedPayModal"
                                              data-ded-id="<?= (int)$r['id'] ?>"
                                              data-remaining="<?= number_format($dedRem, 2, '.', '') ?>"
                                              data-ded-meta="<?= htmlspecialchars(ucfirst(str_replace('_', ' ', (string)$r['dtype'])) . ' · ' . $r['tx_date'] . (trim((string)($r['notes'] ?? '')) !== '' ? ' · ' . $r['notes'] : ''), ENT_QUOTES) ?>"
                                              title="Record a payment: from salary, cash, bank transfer or cheque">
                                              <i class="bi bi-cash-coin me-1"></i>Record payment
                                            </button>
                                          <?php endif; ?>
                                          <?php if ($canManageLoans): ?>
                                            <?= $payReceiptBtn('deduction', (int)$r['id'], $dedPaysById[(int)$r['id']] ?? []) ?>
                                          <?php endif; ?>
                                          <?php if (!$workerReadOnly): ?>
                                          <form method="post" class="d-inline" onsubmit="return confirm('Delete this entry?')">
                                        <?php csrf_field(); ?>
                                            <input type="hidden" name="del_deduction" value="<?= (int)$r['id'] ?>">
                                            <button class="btn btn-sm btn-outline-danger">Delete</button>
                                          </form>
                                          <?php else: ?>
                                            <span class="text-muted">—</span>
                                          <?php endif; ?>
                                        </td>
                                      </tr>
                                    <?php endforeach; endif; ?>
                                    </tbody>
                                  </table>
                                </div>

                                <?php if (!$workerReadOnly): ?>
                                <!-- Record a payment made directly by the employee (shared by all rows) -->
                                <div class="modal fade" id="dedPayModal" tabindex="-1" aria-labelledby="dedPayModalLabel" aria-hidden="true">
                                  <div class="modal-dialog">
                                    <form method="post" action="loan_settle_cash.php" class="modal-content">
                                      <?php csrf_field(); ?>
                                      <input type="hidden" name="type" value="deduction">
                                      <input type="hidden" name="id" id="dedPayId" value="">
                                      <input type="hidden" name="employee_id" value="<?= (int)$emp['id'] ?>">
                                      <input type="hidden" name="return" value="employee_view.php?id=<?= (int)$emp['id'] ?>#tab-deduct">
                                      <div class="modal-header">
                                        <h5 class="modal-title" id="dedPayModalLabel"><i class="bi bi-cash-coin me-2 text-success"></i>Record payment</h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                      </div>
                                      <div class="modal-body">
                                        <div class="alert alert-light border small mb-3">
                                          Choose <strong>From salary</strong> when it was taken from the salary, or how the employee paid the company directly.
                                          Recording it here does <strong>not</strong> change any payslip. An amount applied in Build Payroll is recorded by itself, so do not enter it again.
                                        </div>
                                        <div class="mb-2 small text-muted" id="dedPayMeta"></div>
                                        <div class="mb-3">
                                          <label class="form-label">Still to pay</label>
                                          <div class="form-control-plaintext fw-semibold" id="dedPayRemaining">—</div>
                                        </div>
                                        <div class="mb-3">
                                          <label class="form-label" for="dedPayAmount">Amount received (AED)</label>
                                          <input type="number" step="0.01" min="0.01" class="form-control" name="amount" id="dedPayAmount" required>
                                          <div class="form-text">The full amount marks it Paid. A smaller amount marks it Partially paid.</div>
                                        </div>
                                        <div class="mb-3">
                                          <label class="form-label" for="dedPayPaidBy">Paid by</label>
                                          <select class="form-select" name="paid_by" id="dedPayPaidBy">
                                            <option value="salary" selected>From salary</option>
                                        <?php foreach (hr_settle_modes() as $modeKey => $modeLabel): ?><option value="<?= $modeKey ?>"><?= $modeLabel ?></option><?php endforeach; ?>
                                          </select>
                                        </div>
                                        <div class="mb-3">
                                          <label class="form-label" for="dedPayDate">Payment date</label>
                                          <input type="date" class="form-control" name="settle_date" id="dedPayDate" value="<?= date('Y-m-d') ?>" required>
                                        </div>
                                        <div class="mb-0">
                                          <label class="form-label" for="dedPayNotes">Notes (optional)</label>
                                          <input type="text" class="form-control" name="notes" id="dedPayNotes" maxlength="200" placeholder="e.g. transfer reference, received by">
                                        </div>
                                      </div>
                                      <div class="modal-footer">
                                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                                        <button type="submit" class="btn btn-success">Save payment</button>
                                      </div>
                                    </form>
                                  </div>
                                </div>
                                <script>
                                (function () {
                                  var modal = document.getElementById('dedPayModal');
                                  if (!modal) return;
                                  modal.addEventListener('show.bs.modal', function (event) {
                                    var btn = event.relatedTarget;
                                    if (!btn) return;
                                    var rem = btn.getAttribute('data-remaining') || '0';
                                    document.getElementById('dedPayId').value = btn.getAttribute('data-ded-id') || '';
                                    document.getElementById('dedPayMeta').textContent = btn.getAttribute('data-ded-meta') || '';
                                    document.getElementById('dedPayRemaining').textContent = Number(rem).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}) + ' AED';
                                    var amount = document.getElementById('dedPayAmount');
                                    amount.max = rem;
                                    amount.value = rem;
                                  });
                                })();
                                </script>
                                <?php endif; ?>

                                <hr class="my-4">
                                <h6 class="fw-semibold mb-2">Settlement history</h6>
                                <p class="text-muted small">Payroll applications and cash settlements. Remaining balance is reduced by either method.</p>
                                <?php if ($dedCashSettlements): ?>
                                <div class="table-responsive mb-3">
                                  <table class="table table-sm table-bordered mb-0">
                                    <thead class="table-light"><tr><th>Date</th><th>Method</th><th class="text-end">Amount</th><th>Notes</th><?php if ($canManageLoans): ?><th class="text-end">Receipt</th><?php endif; ?></tr></thead>
                                    <tbody>
                                    <?php foreach ($dedCashSettlements as $s): ?>
                                      <tr>
                                        <td><?= htmlspecialchars($s['settle_date']) ?></td>
                                        <td><?= htmlspecialchars(hr_settle_how($s)) ?></td>
                                        <td class="text-end"><?= number_format((float)$s['amount'], 2) ?></td>
                                        <td><?= htmlspecialchars($s['notes'] ?? '') ?></td>
                                        <?php if ($canManageLoans): ?><td class="text-end"><a href="payment_receipt.php?type=deduction&amp;pay=<?= (int)$s['id'] ?>" target="_blank">Receipt</a></td><?php endif; ?>
                                      </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                  </table>
                                </div>
                                <?php endif; ?>

                                <h6 class="fw-semibold mb-2">Applied in Payroll</h6>
                                <p class="text-muted small mb-3">These deductions have already been taken from payslips.</p>
                                <div class="table-responsive">
                                  <table class="table table-bordered align-middle table-sm mb-0">
                                    <thead class="table-light">
                                      <tr>
                                        <th style="width:110px;">Period</th>
                                        <th style="width:110px;">Status</th>
                                        <th style="width:140px;">Applied (AED)</th>
                                        <th class="text-end" style="width:120px;">Payslip</th>
                                      </tr>
                                    </thead>
                                    <tbody>
                                      <?php if (!$dedAppliedRows): ?>
                                        <tr><td colspan="4" class="text-center text-muted py-3">No applied deductions yet.</td></tr>
                                      <?php else: foreach ($dedAppliedRows as $row): ?>
                                        <?php
                                          $status = strtolower($row['status'] ?? '');
                                          $badgeMap = ['draft'=>'secondary','open'=>'primary','finalized'=>'info','paid'=>'success','cancelled'=>'dark'];
                                          $badgeClass = $badgeMap[$status] ?? 'secondary';
                                        ?>
                                        <tr>
                                          <td><?= htmlspecialchars($row['period_from']) ?> → <?= htmlspecialchars($row['period_to']) ?></td>
                                          <td><span class="badge text-bg-<?= $badgeClass ?>"><?= htmlspecialchars(ucfirst($row['status'])) ?></span></td>
                                          <td><?= number_format((float)$row['amount_applied'], 2) ?></td>
                                          <td class="text-end">
                                            <a class="btn btn-sm btn-outline-primary"
                                               href="payslip?run_id=<?= (int)$row['run_id'] ?>&employee_id=<?= (int)$emp['id'] ?>"
                                               target="_blank">
                                              View
                                            </a>
                                        </td>
                                      </tr>
                                    <?php endforeach; endif; ?>
                                    </tbody>
                                  </table>
                                </div>
                              </div>
                            </div>
                          </div>
               
                          
                          
                          <!-- Assets -->
                          <div class="tab-pane fade" id="tab-assets">
                            <div class="card mt-3">
                              <div class="card-body">
                                <div class="d-flex align-items-center mb-3">
                                  <h6 class="mb-0">Assets</h6>
                                  <div class="ms-auto small text-muted">
                                    <?= $billsReady ? 'Active' : 'Currently issued' ?>: <strong><?= (int)$assetIssuedCount ?></strong>
                                  </div>
                                </div>

                                <?php if($asset_msg): ?><div class="alert alert-success py-2"><?= htmlspecialchars($asset_msg) ?></div><?php endif; ?>
                                <?php if($asset_err): ?><div class="alert alert-danger py-2"><?= htmlspecialchars($asset_err) ?></div><?php endif; ?>

                                <?php if (!$workerReadOnly): ?>
                                <form method="post" class="row g-2 mb-3">
                          <?php csrf_field(); ?>
                                  <input type="hidden" name="add_asset" value="1">
                                  <div class="col-md-3">
                                    <label class="form-label">Item *</label>
                                    <input name="item_name" class="form-control" required placeholder="e.g. Laptop, Uniform">
                                  </div>
                                  <div class="col-md-2">
                                    <label class="form-label">Serial/No.</label>
                                    <input name="serial_no" class="form-control">
                                  </div>
                                  <div class="col-md-2">
                                    <label class="form-label">Issue date</label>
                                    <input type="date" name="issue_date" value="<?= date('Y-m-d') ?>" class="form-control">
                                  </div>
                                  <div class="col-md-2">
                                    <label class="form-label">Return due</label>
                                    <input type="date" name="return_due" class="form-control">
                                  </div>
                                  <div class="col-md-3">
                                    <label class="form-label">Notes</label>
                                    <input name="notes" class="form-control" placeholder="Optional">
                                  </div>
                                  <?php if ($billsReady): ?>
                                  <div class="col-md-2">
                                    <label class="form-label">Status</label>
                                    <select name="asset_status" class="form-select">
                                      <option value="issued" selected>Active</option>
                                      <option value="suspended">Suspended</option>
                                    </select>
                                  </div>
                                  <div class="col-md-2 d-flex align-items-end">
                                    <div class="form-check mb-2">
                                      <input class="form-check-input" type="checkbox" name="has_bill" value="1" id="assetHasBill" onchange="document.getElementById('assetApproved').disabled=!this.checked;document.getElementById('assetFreq').disabled=!this.checked">
                                      <label class="form-check-label" for="assetHasBill">Has bill <span class="text-muted small">(e.g. SIM)</span></label>
                                    </div>
                                  </div>
                                  <div class="col-md-2">
                                    <label class="form-label">Approved</label>
                                    <input type="number" name="bill_approved" id="assetApproved" step="0.01" min="0" class="form-control" placeholder="e.g. 500" disabled required>
                                  </div>
                                  <div class="col-md-2">
                                    <label class="form-label">Frequency</label>
                                    <select name="bill_frequency" id="assetFreq" class="form-select" disabled>
                                      <?php foreach (hr_bills_frequencies() as $fk => $fl): ?><option value="<?= $fk ?>" <?= $fk === 'monthly' ? 'selected' : '' ?>><?= $fl ?></option><?php endforeach; ?>
                                    </select>
                                  </div>
                                  <?php endif; ?>
                                  <div class="col-12">
                                    <button class="btn btn-primary">Add</button>
                                  </div>
                                </form>
                                <?php else: ?>
                                  <p class="text-muted small mb-3">Assets are managed by HR. Displaying recorded items only.</p>
                                <?php endif; ?>

                                <div class="table-responsive">
                                  <table class="table table-bordered align-middle table-sm">
                                    <thead class="table-light">
                                      <tr>
                                        <th style="width:120px;">Issue</th>
                                        <th>Item</th>
                                        <th style="width:160px;">Serial</th>
                                        <th style="width:120px;">Due</th>
                                        <th style="width:120px;">Returned</th>
                                        <th style="width:110px;">Status</th>
                                        <?php if ($billsReady): ?><th class="text-end" style="width:130px;">Bill</th><?php endif; ?>
                                        <th>Notes</th>
                                        <th class="text-end" style="width:160px;">Actions</th>
                                      </tr>
                                    </thead>
                                    <tbody>
                                    <?php if(!$assetRows): ?>
                                      <tr><td colspan="<?= $billsReady ? 9 : 8 ?>" class="text-center text-muted py-3">No assets.</td></tr>
                                    <?php else: foreach($assetRows as $r): ?>
                                      <tr>
                                        <td><?= htmlspecialchars($r['issue_date']) ?></td>
                                        <td class="fw-semibold"><?= htmlspecialchars($r['item_name']) ?></td>
                                        <td><?= htmlspecialchars($r['serial_no'] ?: '—') ?></td>
                                        <td><?= htmlspecialchars($r['return_due'] ?: '—') ?></td>
                                        <td><?= htmlspecialchars($r['return_date'] ?: '—') ?></td>
                                        <td>
                                          <?php
                                            $m=['issued'=>'primary','suspended'=>'warning','returned'=>'success','lost'=>'danger'];
                                            $cls=$m[$r['status']]??'secondary';
                                          ?>
                                          <span class="badge text-bg-<?= $cls ?>"><?= htmlspecialchars($billsReady ? hr_asset_status_label((string)$r['status']) : $r['status']) ?></span>
                                        </td>
                                        <?php if ($billsReady): ?>
                                        <td class="text-end"><?= !empty($r['has_bill']) ? number_format((float)$r['bill_approved'], 2) . ' <span class="text-muted small">' . hr_bills_per((string)($r['bill_frequency'] ?? 'monthly')) . '</span>' : '<span class="text-muted">—</span>' ?></td>
                                        <?php endif; ?>
                                        <td><?= htmlspecialchars($r['notes'] ?: '') ?></td>
                                        <td class="text-end">
                                          <?php if (!$workerReadOnly): ?>
                                          <?php if ($billsReady): ?>
                                            <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#assetEdit<?= (int)$r['id'] ?>">Edit</button>
                                          <?php endif; ?>
                                          <?php if (in_array($r['status'], ['issued', 'suspended'], true)): ?>
                                            <form method="post" class="d-inline">
                                              <?php csrf_field(); ?>
                                              <input type="hidden" name="return_asset" value="<?= (int)$r['id'] ?>">
                                              <input type="date" name="return_date" value="<?= date('Y-m-d') ?>" class="form-control form-control-sm d-inline-block" style="width: 140px;">
                                              <button class="btn btn-sm btn-success">Return</button>
                                            </form>
                                            <form method="post" class="d-inline" onsubmit="return confirm('Mark lost?')">
                          <?php csrf_field(); ?>
                                              <input type="hidden" name="lost_asset" value="<?= (int)$r['id'] ?>">
                                              <button class="btn btn-sm btn-outline-danger">Lost</button>
                                            </form>
                                          <?php else: ?>
                                            <span class="text-muted">—</span>
                                          <?php endif; ?>
                                          <form method="post" class="d-inline" onsubmit="return confirm('Delete entry?')">
                          <?php csrf_field(); ?>
                                            <input type="hidden" name="del_asset" value="<?= (int)$r['id'] ?>">
                                            <button class="btn btn-sm btn-outline-secondary">Delete</button>
                                          </form>
                                          <?php else: ?>
                                            <span class="text-muted">—</span>
                                          <?php endif; ?>
                                        </td>
                                      </tr>
                                      <?php if ($billsReady && !$workerReadOnly): ?>
                                      <tr class="collapse" id="assetEdit<?= (int)$r['id'] ?>">
                                        <td colspan="9" class="bg-light">
                                          <form method="post" class="row g-2 align-items-end">
                                            <?php csrf_field(); ?>
                                            <input type="hidden" name="edit_asset" value="<?= (int)$r['id'] ?>">
                                            <div class="col-md-3"><label class="form-label small">Item *</label><input name="item_name" value="<?= htmlspecialchars($r['item_name']) ?>" class="form-control form-control-sm" required></div>
                                            <div class="col-md-2"><label class="form-label small">Serial/No.</label><input name="serial_no" value="<?= htmlspecialchars((string)$r['serial_no']) ?>" class="form-control form-control-sm"></div>
                                            <div class="col-md-2"><label class="form-label small">Issue date</label><input type="date" name="issue_date" value="<?= htmlspecialchars($r['issue_date']) ?>" class="form-control form-control-sm"></div>
                                            <div class="col-md-2"><label class="form-label small">Return due</label><input type="date" name="return_due" value="<?= htmlspecialchars((string)$r['return_due']) ?>" class="form-control form-control-sm"></div>
                                            <div class="col-md-3"><label class="form-label small">Returned on</label><input type="date" name="return_date" value="<?= htmlspecialchars((string)$r['return_date']) ?>" class="form-control form-control-sm"></div>
                                            <div class="col-md-2">
                                              <label class="form-label small">Status</label>
                                              <select name="asset_status" class="form-select form-select-sm">
                                                <?php foreach (['issued', 'suspended', 'returned', 'lost'] as $assetStOpt): ?>
                                                  <option value="<?= $assetStOpt ?>" <?= $r['status'] === $assetStOpt ? 'selected' : '' ?>><?= hr_asset_status_label($assetStOpt) ?></option>
                                                <?php endforeach; ?>
                                              </select>
                                            </div>
                                            <div class="col-md-2">
                                              <div class="form-check mb-1">
                                                <input class="form-check-input" type="checkbox" name="has_bill" value="1" id="aeBill<?= (int)$r['id'] ?>" <?= !empty($r['has_bill']) ? 'checked' : '' ?>
                                                       onchange="document.getElementById('aeAppr<?= (int)$r['id'] ?>').disabled=!this.checked;document.getElementById('aeFreq<?= (int)$r['id'] ?>').disabled=!this.checked">
                                                <label class="form-check-label small" for="aeBill<?= (int)$r['id'] ?>">Has bill</label>
                                              </div>
                                            </div>
                                            <div class="col-md-2"><label class="form-label small">Approved</label><input type="number" step="0.01" min="0" name="bill_approved" id="aeAppr<?= (int)$r['id'] ?>" value="<?= $r['bill_approved'] !== null ? number_format((float)$r['bill_approved'], 2, '.', '') : '' ?>" class="form-control form-control-sm" <?= empty($r['has_bill']) ? 'disabled' : '' ?> required></div>
                                            <div class="col-md-2">
                                              <label class="form-label small">Frequency</label>
                                              <select name="bill_frequency" id="aeFreq<?= (int)$r['id'] ?>" class="form-select form-select-sm" <?= empty($r['has_bill']) ? 'disabled' : '' ?>>
                                                <?php foreach (hr_bills_frequencies() as $fk => $fl): ?><option value="<?= $fk ?>" <?= ($r['bill_frequency'] ?? 'monthly') === $fk ? 'selected' : '' ?>><?= $fl ?></option><?php endforeach; ?>
                                              </select>
                                            </div>
                                            <div class="col-md-3"><label class="form-label small">Notes</label><input name="notes" value="<?= htmlspecialchars((string)$r['notes']) ?>" class="form-control form-control-sm"></div>
                                            <div class="col-md-3 d-flex gap-2">
                                              <button class="btn btn-sm btn-primary">Save</button>
                                              <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#assetEdit<?= (int)$r['id'] ?>">Cancel</button>
                                            </div>
                                            <div class="col-12 small text-muted">A new approved amount applies to bills entered from now on; bills already entered keep theirs.</div>
                                          </form>
                                        </td>
                                      </tr>
                                      <?php endif; ?>
                                    <?php endforeach; endif; ?>
                                    </tbody>
                                  </table>
                                </div>
                              </div>
                            </div>
                          </div>
                          
                          <!-- Training -->
                          <div class="tab-pane fade" id="tab-training">
                            <div class="card mt-3">
                              <div class="card-body">
                                <div class="d-flex align-items-center mb-3">
                                  <h6 class="mb-0">Training & Certifications</h6>
                                  <div class="ms-auto small text-muted">
                                    Expiring in 60d: <strong><?= (int)$expiringSoon ?></strong>
                                  </div>
                                </div>

                                <?php if($train_msg): ?><div class="alert alert-success py-2"><?= htmlspecialchars($train_msg) ?></div><?php endif; ?>
                                <?php if($train_err): ?><div class="alert alert-danger py-2"><?= htmlspecialchars($train_err) ?></div><?php endif; ?>

                                <?php if (!$workerReadOnly): ?>
                                <form method="post" enctype="multipart/form-data" class="row g-2 mb-3">
                          <?php csrf_field(); ?>
                                  <input type="hidden" name="add_training" value="1">
                                  <div class="col-md-3">
                                    <label class="form-label">Course *</label>
                                    <input name="course_name" class="form-control" required placeholder="e.g. First Aid">
                                  </div>
                                  <div class="col-md-3">
                                    <label class="form-label">Provider</label>
                                    <input name="provider" class="form-control">
                                  </div>
                                  <div class="col-md-2">
                                    <label class="form-label">Start</label>
                                    <input type="date" name="start_date" class="form-control">
                                  </div>
                                  <div class="col-md-2">
                                    <label class="form-label">End</label>
                                    <input type="date" name="end_date" class="form-control">
                                  </div>
                                  <div class="col-md-2">
                                    <label class="form-label">Valid until</label>
                                    <input type="date" name="cert_valid_until" class="form-control">
                                  </div>
                                  <div class="col-md-2">
                                    <label class="form-label">Status</label>
                                    <select name="status" class="form-select">
                                      <option value="planned">planned</option>
                                      <option value="completed">completed</option>
                                      <option value="expired">expired</option>
                                      <option value="cancelled">cancelled</option>
                                    </select>
                                  </div>
                                  <div class="col-md-2">
                                    <label class="form-label">Result</label>
                                    <input name="result" class="form-control" placeholder="Pass/Score">
                                  </div>
                                  <div class="col-md-3">
                                    <label class="form-label">Certificate (PDF/JPG/PNG)</label>
                                    <input type="file" name="certificate" class="form-control" accept=".pdf,.jpg,.jpeg,.png">
                                  </div>
                                  <div class="col-md-5">
                                    <label class="form-label">Notes</label>
                                    <input name="notes" class="form-control" placeholder="Optional">
                                  </div>
                                  <div class="col-12">
                                    <button class="btn btn-primary">Add</button>
                                  </div>
                                </form>
                                <?php else: ?>
                                  <p class="text-muted small mb-3">Training records are read-only for worker accounts.</p>
                                <?php endif; ?>

                                <div class="table-responsive">
                                  <table class="table table-bordered align-middle table-sm">
                                    <thead class="table-light">
                                      <tr>
                                        <th style="width:120px;">Dates</th>
                                        <th>Course</th>
                                        <th style="width:180px;">Provider</th>
                                        <th style="width:130px;">Valid until</th>
                                        <th style="width:110px;">Status</th>
                                        <th style="width:120px;">Result</th>
                                        <th style="width:90px;">Cert</th>
                                        <th>Notes</th>
                                        <th class="text-end" style="width:170px;">Actions</th>
                                      </tr>
                                    </thead>
                                    <tbody>
                                    <?php if(!$trainRows): ?>
                                      <tr><td colspan="9" class="text-center text-muted py-3">No training records.</td></tr>
                                    <?php else: foreach($trainRows as $r): ?>
                                      <tr>
                                        <td>
                                          <?php
                                            $sd = $r['start_date'] ?: '—';
                                            $ed = $r['end_date'] ?: '—';
                                          ?>
                                          <?= htmlspecialchars($sd) ?> → <?= htmlspecialchars($ed) ?>
                                        </td>
                                        <td class="fw-semibold"><?= htmlspecialchars($r['course_name']) ?></td>
                                        <td><?= htmlspecialchars($r['provider'] ?: '—') ?></td>
                                        <td><?= htmlspecialchars($r['cert_valid_until'] ?: '—') ?></td>
                                        <td>
                                          <?php $m=['planned'=>'secondary','completed'=>'success','expired'=>'warning','cancelled'=>'dark']; $cls=$m[$r['status']]??'secondary'; ?>
                                          <span class="badge text-bg-<?= $cls ?>"><?= htmlspecialchars($r['status']) ?></span>
                                        </td>
                                        <td><?= htmlspecialchars($r['result'] ?: '—') ?></td>
                                        <td>
                                          <?php if($r['certificate_path']): ?>
                                            <a class="btn btn-sm btn-outline-secondary" target="_blank" href="../<?= htmlspecialchars($r['certificate_path']) ?>">Open</a>
                                          <?php else: ?>—<?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars($r['notes'] ?: '') ?></td>
                                        <td class="text-end">
                                          <?php if (!$workerReadOnly): ?>
                                          <form method="post" class="d-inline">
                                              <?php csrf_field(); ?>
                                            <input type="hidden" name="update_training_status" value="1">
                                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                            <input type="hidden" name="new_status" value="<?= $r['status']==='completed' ? 'expired' : 'completed' ?>">
                                            <button class="btn btn-sm btn-outline-primary">
                                              <?= $r['status']==='completed' ? 'Mark expired' : 'Mark completed' ?>
                                            </button>
                                          </form>
                                          <form method="post" class="d-inline" onsubmit="return confirm('Delete this training record?')">
                          <?php csrf_field(); ?>
                                            <input type="hidden" name="del_training" value="<?= (int)$r['id'] ?>">
                                            <button class="btn btn-sm btn-outline-danger">Delete</button>
                                          </form>
                                          <?php else: ?>
                                            <span class="text-muted">—</span>
                                          <?php endif; ?>
                                        </td>
                                      </tr>
                                    <?php endforeach; endif; ?>
                                    </tbody>
                                  </table>
                                </div>
                              </div>
                            </div>
                          </div>

                          <!-- Performance -->
                          <div class="tab-pane fade" id="tab-performance">
                            <?php if (!$performanceData['has_worker']): ?>
                              <div class="alert alert-warning">
                                We couldn’t locate a linked worker profile for this employee. The summary below shows zeroes. Please ask HR to map this employee in <strong>Workers</strong> if discrepancies remain.
                              </div>
                            <?php endif; ?>
                            <div class="card mt-3">
                              <div class="card-body">
                                <div class="d-flex align-items-center mb-3">
                                  <h6 class="mb-0">Monthly Performance</h6>
                                  <span class="ms-auto small text-muted">
                                    <?= htmlspecialchars($performanceData['period_start']) ?> → <?= htmlspecialchars($performanceData['period_end']) ?>
                                  </span>
                                </div>
                                <div class="row g-3">
                                  <div class="col-sm-6 col-xl-3">
                                    <div class="card border-0 shadow-sm h-100">
                                      <div class="card-body">
                                        <div class="text-muted small">Hours Worked</div>
                                        <div class="display-6 fw-semibold"><?= number_format($performanceData['worked_hours'], 2) ?></div>
                                        <div class="small text-muted">Completed job hours this month</div>
                                      </div>
                                    </div>
                                  </div>
                                  <div class="col-sm-6 col-xl-3">
                                    <div class="card border-0 shadow-sm h-100">
                                      <div class="card-body">
                                        <div class="text-muted small">Target Hours</div>
                                        <div class="display-6 fw-semibold">
                                          <?= $performanceData['target_hours'] !== null ? number_format($performanceData['target_hours'], 2) : '—' ?>
                                        </div>
                                        <div class="small text-muted">
                                          <?= $performanceData['achievement_pct'] !== null
                                              ? number_format($performanceData['achievement_pct'], 1) . '% achieved'
                                              : 'Targets not configured' ?>
                                        </div>
                                      </div>
                                    </div>
                                  </div>
                                  <div class="col-sm-6 col-xl-3">
                                    <div class="card border-0 shadow-sm h-100">
                                      <div class="card-body">
                                        <div class="text-muted small">Average Hours / Day</div>
                                        <div class="display-6 fw-semibold"><?= number_format($performanceData['avg_hours'], 2) ?></div>
                                        <div class="small text-muted"><?= (int)$performanceData['approved_days'] ?> work days with jobs</div>
                                      </div>
                                    </div>
                                  </div>
                                  <div class="col-sm-6 col-xl-3">
                                    <div class="card border-0 shadow-sm h-100">
                                      <div class="card-body">
                                        <div class="text-muted small">Overtime Hours</div>
                                        <div class="display-6 fw-semibold text-primary"><?= number_format($performanceData['overtime_hours'], 2) ?></div>
                                        <div class="small text-muted">Above <?= number_format($otThreshold, 1) ?> hrs / day from job totals</div>
                                      </div>
                                    </div>
                                  </div>
                                </div>
                              </div>
                            </div>

                            <div class="card mt-3">
                              <div class="card-header d-flex align-items-center">
                                <span class="fw-semibold">Recent Jobs (current month)</span>
                              </div>
                              <div class="card-body p-0">
                                <div class="table-responsive">
                                  <table class="table table-hover mb-0 align-middle">
                                    <thead class="table-light">
                                      <tr>
                                        <th style="width:80px;">Job #</th>
                                        <th style="width:140px;">Date</th>
                                        <th>Client</th>
                                        <th style="width:140px;">Hours</th>
                                      </tr>
                                    </thead>
                                    <tbody>
                                      <?php if (!$recentJobs): ?>
                                        <tr><td colspan="4" class="text-center text-muted py-3">No completed jobs recorded yet this month.</td></tr>
                                      <?php else: foreach ($recentJobs as $row): ?>
                                        <tr>
                                          <td>#<?= (int)$row['id'] ?></td>
                                          <td><?= htmlspecialchars($row['date']) ?></td>
                                          <td><?= htmlspecialchars($row['client_name'] ?: '—') ?></td>
                                          <td><?= number_format((float)($row['hours_worked'] ?? 0), 2) ?></td>
                                        </tr>
                                      <?php endforeach; endif; ?>
                                    </tbody>
                                  </table>
                                </div>
                              </div>
                            </div>

                            <!-- Performance Reviews History -->
                            <div class="card mt-3">
                              <div class="card-header d-flex align-items-center">
                                <span class="fw-semibold">Performance Reviews History</span>
                              </div>
                              <div class="card-body">
                                <?php if(empty($performanceReviews)): ?>
                                  <div class="text-center text-muted py-3">No performance reviews recorded yet.</div>
                                <?php else: ?>
                                  <div class="table-responsive">
                                    <table class="table table-hover align-middle">
                                      <thead class="table-light">
                                        <tr>
                                          <th>Review Date</th>
                                          <th>Period</th>
                                          <th>Rating</th>
                                          <th>Reviewer</th>
                                          <th>Comments</th>
                                        </tr>
                                      </thead>
                                      <tbody>
                                        <?php foreach($performanceReviews as $review): ?>
                                          <tr>
                                            <td><?= htmlspecialchars($review['review_date'] ?? '—') ?></td>
                                            <td>
                                              <?php if (!empty($review['period_from']) && !empty($review['period_to'])): ?>
                                                <?= htmlspecialchars($review['period_from']) ?> → <?= htmlspecialchars($review['period_to']) ?>
                                              <?php else: ?>
                                                —
                                              <?php endif; ?>
                                            </td>
                                            <td>
                                              <?php if (!empty($review['rating'])): ?>
                                                <span class="badge text-bg-<?= $review['rating'] >= 4 ? 'success' : ($review['rating'] >= 3 ? 'warning' : 'danger') ?>">
                                                  <?= number_format($review['rating'], 1) ?>/5.0
                                                </span>
                                              <?php else: ?>
                                                —
                                              <?php endif; ?>
                                            </td>
                                            <td><?= htmlspecialchars($review['reviewed_by_name'] ?? '—') ?></td>
                                            <td><?= htmlspecialchars(substr($review['comments'] ?? '', 0, 100)) ?><?= strlen($review['comments'] ?? '') > 100 ? '...' : '' ?></td>
                                          </tr>
                                        <?php endforeach; ?>
                                      </tbody>
                                    </table>
                                  </div>
                                <?php endif; ?>
                              </div>
                            </div>
                          </div>

                          <?php endif; ?>

                          <!-- Attendance -->
                          <div class="tab-pane fade" id="tab-attendance">
                            <div class="card mt-3">
                              <div class="card-body">
                                <div class="d-flex align-items-center mb-2">
                                  <h6 class="mb-0">Monthly summary</h6>
                                  <span class="ms-auto small text-muted me-2">All months with attendance or leave · click a month to see its days</span>
                                  <?php if ($attendanceMonths): ?>
                                    <a class="btn btn-sm btn-outline-success me-1" href="?<?= htmlspecialchars(http_build_query(['id' => $emp['id'], 'att_export' => 'xlsx'])) ?>"><i class="bi bi-file-earmark-excel me-1"></i>Excel</a>
                                    <a class="btn btn-sm btn-outline-secondary" href="?<?= htmlspecialchars(http_build_query(['id' => $emp['id'], 'att_export' => 'csv'])) ?>"><i class="bi bi-filetype-csv me-1"></i>CSV</a>
                                  <?php endif; ?>
                                </div>
                                <?php if (!$attendanceMonths): ?>
                                  <div class="text-muted small py-2">No attendance or leave recorded for this employee.</div>
                                <?php else: ?>
                                  <div class="table-responsive" style="max-height:460px;overflow-y:auto">
                                    <table class="table table-sm align-middle mb-0">
                                      <thead class="table-light" style="position:sticky;top:0;z-index:1">
                                        <tr>
                                          <th>Month</th>
                                          <th class="text-end">Present</th>
                                          <th class="text-end">Pending</th>
                                          <th class="text-end">Absent</th>
                                          <th class="text-end">Half day</th>
                                          <th class="text-end">Leave taken</th>
                                          <th class="text-end">Excused</th>
                                          <th class="text-end">Hours</th>
                                          <th></th>
                                        </tr>
                                      </thead>
                                      <tbody>
                                        <?php foreach ($attendanceMonths as $ym => $am):
                                          $amId = 'att-month-' . str_replace('-', '', $ym);
                                          $amTs = strtotime($ym . '-01');
                                          $zero = static fn(int $n): string => $n > 0 ? (string)$n : '<span class="text-muted">0</span>';
                                        ?>
                                          <tr role="button" data-bs-toggle="collapse" data-bs-target="#<?= $amId ?>" aria-expanded="false" aria-controls="<?= $amId ?>">
                                            <td class="fw-semibold"><i class="bi bi-chevron-down small me-1 text-muted"></i><?= htmlspecialchars(date('F Y', $amTs)) ?></td>
                                            <td class="text-end"><?= $zero($am['approved']) ?></td>
                                            <td class="text-end"><?= $zero($am['pending']) ?></td>
                                            <td class="text-end"><?= $am['absent'] > 0 ? '<span class="text-danger fw-semibold">' . $am['absent'] . '</span>' : $zero(0) ?></td>
                                            <td class="text-end"><?= $zero($am['half']) ?></td>
                                            <td class="text-end"><?= $am['leave'] > 0 ? '<span class="text-info fw-semibold">' . $am['leave'] . '</span>' : $zero(0) ?></td>
                                            <td class="text-end"><?= $zero($am['excused_absent']) ?></td>
                                            <td class="text-end"><?= number_format($am['hours'], 2) ?></td>
                                            <td class="text-end text-nowrap">
                                              <?php if (!$isWorkerSelfService): ?>
                                                <a class="small" onclick="event.stopPropagation()" href="attendance_summary.php?<?= htmlspecialchars(http_build_query([
                                                    'tab' => 'daily', 'month' => (int)date('n', $amTs), 'year' => (int)date('Y', $amTs),
                                                    'employee_id' => (int)$emp['id'], 'company_id' => (int)($emp['company_id'] ?? 0), 'include_left' => 1,
                                                ])) ?>">Day by day</a>
                                              <?php endif; ?>
                                            </td>
                                          </tr>
                                          <tr class="collapse" id="<?= $amId ?>">
                                            <td colspan="9" class="p-0">
                                              <table class="table table-sm mb-0 small bg-light">
                                                <thead><tr><th class="ps-4">Date</th><th>In</th><th>Out</th><th class="text-end">Hours</th><th>Status</th><th>Leave</th></tr></thead>
                                                <tbody>
                                                  <?php foreach ($am['days'] as $ad): foreach ($ad['att'] ?: [null] as $adI => $ar):
                                                    $adSt = $ar ? strtolower((string)$ar['status']) : 'on_leave';
                                                    $adBadge = ['approved'=>'success','pending'=>'secondary','absent'=>'danger','on_leave'=>'info','half'=>'primary','excused_absent'=>'warning'][$adSt] ?? 'secondary';
                                                  ?>
                                                    <tr<?= $adSt === 'absent' ? ' class="table-danger"' : '' ?>>
                                                      <td class="ps-4"><?= htmlspecialchars(date('D, j M', strtotime($ad['date']))) ?></td>
                                                      <td><?= $ar && $ar['check_in'] ? htmlspecialchars(substr($ar['check_in'], 0, 5)) : '—' ?></td>
                                                      <td><?= $ar && $ar['check_out'] ? htmlspecialchars(substr($ar['check_out'], 0, 5)) : '—' ?></td>
                                                      <td class="text-end"><?= $ar && $ar['hours'] !== null ? number_format((float)$ar['hours'], 2) : '—' ?></td>
                                                      <td><span class="badge text-bg-<?= $adBadge ?>"><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $adSt)) ?: 'Unknown') ?></span></td>
                                                      <td><?= $adI === 0 && $ad['leave'] !== null ? htmlspecialchars($ad['leave']) : '' ?></td>
                                                    </tr>
                                                  <?php endforeach; endforeach; ?>
                                                </tbody>
                                              </table>
                                            </td>
                                          </tr>
                                        <?php endforeach; ?>
                                      </tbody>
                                      <tfoot class="table-light" style="position:sticky;bottom:0">
                                        <tr class="fw-semibold">
                                          <td>Total</td>
                                          <td class="text-end"><?= (int)$attendanceTotals['approved'] ?></td>
                                          <td class="text-end"><?= (int)$attendanceTotals['pending'] ?></td>
                                          <td class="text-end"><?= (int)$attendanceTotals['absent'] ?></td>
                                          <td class="text-end"><?= (int)$attendanceTotals['half'] ?></td>
                                          <td class="text-end"><?= (int)$attendanceTotals['leave'] ?></td>
                                          <td class="text-end"><?= (int)$attendanceTotals['excused_absent'] ?></td>
                                          <td class="text-end"><?= number_format($attendanceTotals['hours'], 2) ?></td>
                                          <td></td>
                                        </tr>
                                      </tfoot>
                                    </table>
                                  </div>
                                  <?php if ($attendanceLeaveByType): ?>
                                    <div class="small mt-2">
                                      <span class="text-muted">Leave taken by type:</span>
                                      <?php foreach ($attendanceLeaveByType as $lvType => $lvDays): ?>
                                        <span class="badge text-bg-light border me-1"><?= htmlspecialchars($lvType) ?> · <?= (int)$lvDays ?> day<?= $lvDays == 1 ? '' : 's' ?></span>
                                      <?php endforeach; ?>
                                    </div>
                                  <?php endif; ?>
                                <?php endif; ?>
                              </div>
                            </div>

                            <div class="card mt-3">
                              <div class="card-body">
                                <div class="d-flex align-items-center mb-3">
                                  <h6 class="mb-0">Attendance (current month)</h6>
                                  <span class="ms-auto small text-muted">
                                    <?= htmlspecialchars($performanceData['period_start']) ?> → <?= htmlspecialchars($performanceData['period_end']) ?>
                                  </span>
                                </div>
                                <div class="row g-3">
                                  <div class="col-sm-6 col-md-4 col-lg-3">
                                    <div class="card border-0 shadow-sm h-100">
                                      <div class="card-body">
                                        <div class="text-muted small">Absent Days</div>
                                        <div class="display-6 fw-semibold"><?= (int)$absenceSummary['absent_days'] ?></div>
                                        <div class="small text-muted">Marked as “absent” this month</div>
                                      </div>
                                    </div>
                                  </div>
                                  <div class="col-sm-6 col-md-4 col-lg-3">
                                    <div class="card border-0 shadow-sm h-100">
                                      <div class="card-body">
                                        <div class="text-muted small">Scheduled Workdays</div>
                                        <div class="display-6 fw-semibold"><?= (int)$scheduleSummary['expected_days'] ?></div>
                                        <div class="small text-muted">
                                          <?= !empty($scheduleSummary['has_schedule'])
                                              ? number_format((float)$scheduleSummary['expected_hours'], 2) . ' expected hours'
                                              : 'No schedule set' ?>
                                        </div>
                                      </div>
                                    </div>
                                  </div>
                                  <div class="col-sm-6 col-md-4 col-lg-3">
                                    <div class="card border-0 shadow-sm h-100">
                                      <div class="card-body">
                                        <div class="text-muted small">Missing Scheduled Days</div>
                                        <div class="display-6 fw-semibold <?= count($missingScheduledDays) ? 'text-warning' : '' ?>"><?= count($missingScheduledDays) ?></div>
                                        <div class="small text-muted">Scheduled days without attendance</div>
                                      </div>
                                    </div>
                                  </div>
                                  <div class="col-sm-6 col-md-4 col-lg-3">
                                    <div class="card border-0 shadow-sm h-100">
                                      <div class="card-body">
                                        <div class="text-muted small">Projected Deduction</div>
                                        <div class="display-6 fw-semibold text-danger">
                                          <?= $absenceSummary['deduction_amt'] > 0 ? number_format($absenceSummary['deduction_amt'], 2) . ' AED' : '0.00 AED' ?>
                                        </div>
                                        <div class="small text-muted">
                                          <?= !empty($scheduleSummary['has_schedule'])
                                              ? 'Based on scheduled workdays × absent days'
                                              : 'Based on calendar daily rate × absent days' ?>
                                        </div>
                                      </div>
                                    </div>
                                  </div>
                                </div>
                                <?php if (!empty($missingScheduledDays)): ?>
                                  <div class="alert alert-warning mt-3 mb-0 small">
                                    Missing scheduled attendance:
                                    <?= htmlspecialchars(implode(', ', array_slice(array_keys($missingScheduledDays), 0, 8))) ?>
                                    <?= count($missingScheduledDays) > 8 ? ' +' . (count($missingScheduledDays) - 8) . ' more' : '' ?>
                                  </div>
                                <?php endif; ?>
                              </div>
                            </div>

                            <div class="card mt-3">
                              <div class="card-body p-0">
                                <div class="table-responsive">
                                  <table class="table table-hover mb-0 align-middle">
                                    <thead class="table-light">
                                      <tr>
                                        <th style="width:160px;">Date</th>
                                        <th style="width:140px;">Status</th>
                                        <th style="width:130px;">Hours</th>
                                      </tr>
                                    </thead>
                                    <tbody>
                                      <?php if (!$attendanceRows): ?>
                                        <tr><td colspan="3" class="text-center text-muted py-3">No attendance activity recorded this month.</td></tr>
                                      <?php else: foreach ($attendanceRows as $row): ?>
                                        <?php
                                          $status = strtolower($row['status'] ?? '');
                                          $statusLabel = ucfirst(str_replace('_',' ', $status));
                                          $badgeMap = ['approved'=>'success','pending'=>'secondary','absent'=>'danger','on_leave'=>'info','half'=>'primary','excused_absent'=>'warning'];
                                          $badgeClass = $badgeMap[$status] ?? 'secondary';
                                        ?>
                                        <tr>
                                          <td><?= htmlspecialchars($row['work_date']) ?></td>
                                          <td><span class="badge text-bg-<?= $badgeClass ?>"><?= htmlspecialchars($statusLabel ?: 'Unknown') ?></span></td>
                                          <td><?= number_format((float)($row['hours'] ?? 0), 2) ?></td>
                                        </tr>
                                      <?php endforeach; endif; ?>
                                    </tbody>
                                  </table>
                                </div>
                              </div>
                            </div>
                          </div>

                          <!-- Payslips -->
                          <div class="tab-pane fade" id="tab-payslips">
                            <div class="card mt-3">
                              <div class="card-body">
                                <div class="d-flex align-items-center mb-3">
                                  <h6 class="mb-0">Payslips</h6>
                                  <span class="ms-auto small text-muted">Sorted by most recent period</span>
                                </div>
                                <div class="table-responsive">
                                  <table class="table table-hover align-middle mb-0">
                                    <thead class="table-light">
                                      <tr>
                                        <th style="width:80px;">Run #</th>
                                        <th style="width:200px;">Period</th>
                                        <th style="width:120px;">Status</th>
                                        <th style="width:140px;">Net Pay (AED)</th>
                                        <th class="text-end" style="width:140px;">Actions</th>
                                      </tr>
                                    </thead>
                                    <tbody>
                                      <?php if (!$payslipRows): ?>
                                        <tr><td colspan="5" class="text-center text-muted py-3">No payslips published yet.</td></tr>
                                      <?php else: foreach ($payslipRows as $slip): ?>
                                        <?php
                                          $badgeMap = [
                                            'draft'     => 'secondary',
                                            'open'      => 'primary',
                                            'finalized' => 'info',
                                            'paid'      => 'success',
                                            'cancelled' => 'dark'
                                          ];
                                          $badgeClass = $badgeMap[strtolower($slip['status'] ?? '')] ?? 'secondary';
                                        ?>
                                        <tr>
                                          <td><?= (int)$slip['run_id'] ?></td>
                                          <td><?= htmlspecialchars($slip['period_from']) ?> → <?= htmlspecialchars($slip['period_to']) ?></td>
                                          <td><span class="badge text-bg-<?= $badgeClass ?>"><?= htmlspecialchars(ucfirst($slip['status'])) ?></span></td>
                                          <td><?= number_format((float)($slip['net_pay'] ?? 0), 2) ?></td>
                                          <td class="text-end">
                                            <a class="btn btn-sm btn-outline-primary"
                                               href="payslip.php?run_id=<?= (int)$slip['run_id'] ?>&employee_id=<?= (int)$emp['id'] ?>"
                                               target="_blank">
                                              View
                                            </a>
                                          </td>
                                        </tr>
                                      <?php endforeach; endif; ?>
                                    </tbody>
                                  </table>
                                </div>
                              </div>
                            </div>
                          </div>

                          <?php if (!$workerReadOnly): ?>
                          <!-- Top Workers -->
                          <div class="tab-pane fade" id="tab-topworkers">
                            <div class="card mt-3">
                              <div class="card-body">
                                <div class="d-flex align-items-center mb-3">
                                  <h6 class="mb-0">Top 5 Workers This Month</h6>
                                  <span class="ms-auto small text-muted">
                                    Based on completed job hours (<?= htmlspecialchars($performanceData['period_start']) ?> → <?= htmlspecialchars($performanceData['period_end']) ?>)
                                  </span>
                                </div>
                                <div class="table-responsive">
                                  <table class="table table-bordered align-middle">
                                    <thead class="table-light">
                                      <tr>
                                        <th style="width:70px;">Rank</th>
                                        <th>Name</th>
                                        <th style="width:130px;">Employee #</th>
                                        <th style="width:140px;">Hours Worked</th>
                                      </tr>
                                    </thead>
                                    <tbody>
                                      <?php if (!$topWorkers): ?>
                                        <tr><td colspan="4" class="text-center text-muted py-3">No job hours recorded yet this month.</td></tr>
                                      <?php else: foreach ($topWorkers as $idx => $worker): ?>
                                        <?php $isSelf = $workerId && (int)$worker['id'] === $workerId; ?>
                                        <tr<?= $isSelf ? ' class="table-primary"' : '' ?>>
                                          <td>#<?= $idx + 1 ?></td>
                                          <td><?= htmlspecialchars($worker['worker_name']) ?></td>
                                          <td><?= htmlspecialchars($worker['employee_code'] ?? '—') ?></td>
                                          <td><?= number_format((float)$worker['hours_worked'], 2) ?></td>
                                        </tr>
                                      <?php endforeach; endif; ?>
                                    </tbody>
                                  </table>
                                </div>
                                <?php if ($workerId && !empty($topWorkers) && !array_filter($topWorkers, fn($w) => (int)$w['id'] === $workerId)): ?>
                                  <div class="alert alert-info mt-3 mb-0">
                                    Keep going! Your current hours: <strong><?= number_format($performanceData['worked_hours'], 2) ?></strong>.
                                  </div>
                                <?php endif; ?>
                              </div>
                            </div>
                          </div>

                          <?php endif; ?>

                          <!-- Emergency Contacts -->
                          <div class="tab-pane fade" id="tab-emergency">
                            <div class="card mt-3">
                              <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                  <h6 class="mb-0">Emergency Contacts</h6>
                                  <button class="btn btn-success btn-sm" data-bs-toggle="modal" data-bs-target="#emergencyContactModal" onclick="newEmergencyContact()">+ Add Contact</button>
                                </div>
                                <?php if($emergency_msg): ?><div class="alert alert-success py-2"><?= htmlspecialchars($emergency_msg) ?></div><?php endif; ?>
                                <div class="table-responsive">
                                  <table class="table table-bordered align-middle table-sm">
                                    <thead class="table-light">
                                      <tr>
                                        <th>Name</th>
                                        <th>Relationship</th>
                                        <th>Phone</th>
                                        <th>Email</th>
                                        <th>Priority</th>
                                        <th class="text-end">Actions</th>
                                      </tr>
                                    </thead>
                                    <tbody>
                                      <?php if(!$emergencyContacts): ?>
                                        <tr><td colspan="6" class="text-center text-muted py-3">No emergency contacts added.</td></tr>
                                      <?php else: foreach($emergencyContacts as $ec): ?>
                                        <tr>
                                          <td><?= htmlspecialchars($ec['name']) ?></td>
                                          <td><?= htmlspecialchars($ec['relationship'] ?? '—') ?></td>
                                          <td><?= htmlspecialchars($ec['phone'] ?? '—') ?></td>
                                          <td><?= htmlspecialchars($ec['email'] ?? '—') ?></td>
                                          <td><span class="badge text-bg-<?= $ec['priority']==1?'primary':($ec['priority']==2?'info':'secondary') ?>"><?= $ec['priority']==1?'Primary':($ec['priority']==2?'Secondary':'Other') ?></span></td>
                                          <td class="text-end">
                                            <form method="post" class="d-inline" onsubmit="return confirm('Delete this contact?')">
                                              <?php csrf_field(); ?>
                                              <input type="hidden" name="del_emergency_contact" value="<?= (int)$ec['id'] ?>">
                                              <button class="btn btn-sm btn-outline-danger">Delete</button>
                                            </form>
                                          </td>
                                        </tr>
                                      <?php endforeach; endif; ?>
                                    </tbody>
                                  </table>
                                </div>
                              </div>
                            </div>
                          </div>

                          <!-- Internal Notes (HR Only) -->
                          <?php if (!$workerReadOnly): ?>
                          <div class="tab-pane fade" id="tab-notes">
                            <div class="card mt-3">
                              <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                  <h6 class="mb-0">Internal Notes</h6>
                                  <button class="btn btn-success btn-sm" data-bs-toggle="modal" data-bs-target="#noteModal" onclick="newNote()">+ Add Note</button>
                                </div>
                                <?php if($note_msg): ?><div class="alert alert-success py-2"><?= htmlspecialchars($note_msg) ?></div><?php endif; ?>
                                <div class="list-group">
                                  <?php if(!$employeeNotes): ?>
                                    <div class="text-center text-muted py-3">No notes added.</div>
                                  <?php else: foreach($employeeNotes as $note): ?>
                                    <div class="list-group-item">
                                      <div class="d-flex justify-content-between align-items-start">
                                        <div class="flex-grow-1">
                                          <div class="d-flex align-items-center gap-2 mb-1">
                                            <span class="badge text-bg-<?= $note['note_type']==='disciplinary'?'danger':($note['note_type']==='performance'?'warning':'secondary') ?>"><?= htmlspecialchars(ucfirst($note['note_type'])) ?></span>
                                            <small class="text-muted"><?= htmlspecialchars($note['created_by_name'] ?? 'Unknown') ?> • <?= date('M j, Y g:i A', strtotime($note['created_at'])) ?></small>
                                          </div>
                                          <div><?= nl2br(htmlspecialchars($note['note_text'])) ?></div>
                                        </div>
                                        <form method="post" class="d-inline" onsubmit="return confirm('Delete this note?')">
                                          <?php csrf_field(); ?>
                                          <input type="hidden" name="del_note" value="<?= (int)$note['id'] ?>">
                                          <button class="btn btn-sm btn-outline-danger">Delete</button>
                                        </form>
                                      </div>
                                    </div>
                                  <?php endforeach; endif; ?>
                                </div>
                              </div>
                            </div>
                          </div>
                          <?php endif; ?>

                          <?php if (!$workerReadOnly): ?>
                          <!-- Employment History -->
                          <div class="tab-pane fade" id="tab-history">
                            <div class="card mt-3">
                              <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                  <h6 class="mb-0">Employment History Timeline</h6>
                                  <?php if (!$workerReadOnly): ?>
                                  <button class="btn btn-success btn-sm" data-bs-toggle="modal" data-bs-target="#historyModal" onclick="newHistory()">+ Add Entry</button>
                                  <?php endif; ?>
                                </div>
                                <?php if($history_msg): ?><div class="alert alert-success py-2"><?= htmlspecialchars($history_msg) ?></div><?php endif; ?>
                                <?php if(!$employmentHistory): ?>
                                  <div class="text-center text-muted py-3">No history entries.</div>
                                <?php else: ?>
                                  <div class="timeline">
                                    <?php foreach($employmentHistory as $hist): ?>
                                      <div class="timeline-item mb-3 p-3 border-start border-3 border-primary">
                                        <div class="d-flex justify-content-between align-items-start">
                                          <div class="flex-grow-1">
                                            <div class="d-flex align-items-center gap-2 mb-1">
                                              <span class="badge text-bg-primary"><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $hist['event_type']))) ?></span>
                                              <span class="fw-semibold"><?= htmlspecialchars($hist['event_date']) ?></span>
                                            </div>
                                            <?php if ($hist['title']): ?>
                                              <div class="fw-semibold mb-1"><?= htmlspecialchars($hist['title']) ?></div>
                                            <?php endif; ?>
                                            <?php if ($hist['dept_name'] || $hist['loc_name']): ?>
                                              <div class="text-muted small mb-1">
                                                <?= htmlspecialchars($hist['dept_name'] ?? '') ?>
                                                <?= $hist['dept_name'] && $hist['loc_name'] ? ' • ' : '' ?>
                                                <?= htmlspecialchars($hist['loc_name'] ?? '') ?>
                                              </div>
                                            <?php endif; ?>
                                            <?php if ($hist['salary_before'] || $hist['salary_after']): ?>
                                              <div class="text-muted small mb-1">
                                                <?php if ($hist['salary_before']): ?>Before: <?= number_format($hist['salary_before'], 2) ?><?php endif; ?>
                                                <?php if ($hist['salary_before'] && $hist['salary_after']): ?> → <?php endif; ?>
                                                <?php if ($hist['salary_after']): ?>After: <?= number_format($hist['salary_after'], 2) ?><?php endif; ?>
                                              </div>
                                            <?php endif; ?>
                                            <?php if ($hist['notes']): ?>
                                              <div class="mt-1"><?= nl2br(htmlspecialchars($hist['notes'])) ?></div>
                                            <?php endif; ?>
                                            <div class="text-muted small mt-1">Added by <?= htmlspecialchars($hist['created_by_name'] ?? 'System') ?></div>
                                          </div>
                                          <?php if (!$workerReadOnly): ?>
                                          <form method="post" class="d-inline" onsubmit="return confirm('Delete this entry?')">
                                            <?php csrf_field(); ?>
                                            <input type="hidden" name="del_history" value="<?= (int)$hist['id'] ?>">
                                            <button class="btn btn-sm btn-outline-danger">Delete</button>
                                          </form>
                                          <?php endif; ?>
                                        </div>
                                      </div>
                                    <?php endforeach; ?>
                                  </div>
                                <?php endif; ?>
                              </div>
                            </div>
                          </div>

                          <?php endif; ?>

                          <!-- Work Schedule -->
                          <div class="tab-pane fade" id="tab-schedule">
                            <?php
                            // Work schedule as one card per weekday (duties, hours, weekly off).
                            $schedDays = ['monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 7];
                            $schedWeekHours = 0.0;
                            $schedWorkDays = 0;
                            $schedErrMsg = $schedule_msg !== '' && strpos($schedule_msg, 'Nothing was saved') !== false;
                            ?>
                            <style>
                              .sched-card { border: 1px solid #e5e7eb; border-radius: 10px; background: #fff; height: 100%; display: flex; flex-direction: column; }
                              .sched-card .sched-day { font-weight: 700; font-size: .8rem; letter-spacing: .06em; text-transform: uppercase; color: #6b7280; padding: 8px 12px 0; }
                              .sched-card .sched-body { padding: 6px 12px; flex: 1 1 auto; }
                              .sched-card .sched-duty { font-weight: 600; font-size: .95rem; color: #111827; white-space: nowrap; }
                              .sched-card .sched-plus { font-size: .72rem; color: #6b7280; font-weight: 600; }
                              .sched-card .sched-foot { border-top: 1px solid #f1f2f4; padding: 6px 12px; font-size: .78rem; color: #4b5563; display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
                              .sched-card .sched-tag { background: #eef2ff; color: #3730a3; border-radius: 4px; padding: 0 6px; font-weight: 600; font-size: .7rem; }
                              .sched-card .sched-tag.night { background: #1f2937; color: #fff; }
                              .sched-card.sched-rest { background: #f3f4f6; }
                              .sched-card.sched-rest .sched-body { display: flex; align-items: center; justify-content: center; color: #6b7280; font-weight: 600; }
                              .sched-card.sched-unset .sched-body { color: #9ca3af; font-style: italic; }
                              .sched-card.sched-default { border-style: dashed; }
                              .sched-edit .sched-row { display: flex; align-items: center; gap: 4px; margin-bottom: 6px; }
                              .sched-edit .sched-row input[type=time] { width: 100%; min-width: 0; font-size: .85rem; padding: .2rem .35rem; }
                              .sched-edit .sched-next { font-size: .7rem; color: #6b7280; min-height: 1em; }
                              .sched-edit .sched-card.is-off .sched-rows, .sched-edit .sched-card.is-off .sched-add { display: none; }
                              .sched-card .sched-day { display: flex; justify-content: space-between; align-items: center; }
                              .sched-card .sched-day-edit { border: 0; background: transparent; color: #9ca3af; padding: 0 2px; line-height: 1; }
                              .sched-card .sched-day-edit:hover { color: #b8860b; }
                              .sched-edit.one-day .sched-daycol:not(.is-picked), .sched-edit.one-day .sched-totalcol { display: none; }
                              .sched-edit:not(.one-day) [data-sched-all] { display: none; }
                              .sched-edit.one-day [data-tpl-allwrap] { display: none !important; }
                              .sched-edit .sched-card:not(.is-flex) [data-sched-flexwrap], .sched-edit .sched-card.is-off [data-sched-flexwrap],
                              .sched-edit .sched-card.is-flex .sched-rows, .sched-edit .sched-card.is-flex .sched-add { display: none; }
                              [data-tpl-panel].is-flex [data-tpl-dutycol], [data-tpl-panel]:not(.is-flex) [data-tpl-flexhours] { display: none !important; }
                            </style>
                            <div class="card mt-3">
                              <div class="card-body">
                                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                                  <div>
                                    <h6 class="mb-0">Work Schedule</h6>
                                    <?php if ($workSchedule): ?>
                                      <div class="small text-muted mt-1">
                                        From <?= htmlspecialchars(date('j M Y', strtotime($workSchedule['effective_from']))) ?>
                                        <?= $workSchedule['effective_to'] ? '→ ' . htmlspecialchars(date('j M Y', strtotime($workSchedule['effective_to']))) : '(ongoing)' ?>
                                        · <?= htmlspecialchars(ucwords(str_replace('_', ' ', (string)$workSchedule['schedule_type']))) ?>
                                      </div>
                                    <?php endif; ?>
                                  </div>
                                  <?php if (!$workerReadOnly): ?>
                                    <div class="d-flex flex-wrap gap-2">
                                      <?php if ($canManageOpsPin && $workSchedule): ?>
                                        <button class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#copyScheduleModal">
                                          <i class="bi bi-people me-1"></i>Copy to others
                                        </button>
                                      <?php endif; ?>
                                      <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#scheduleModal" data-sched-open="">
                                        <i class="bi bi-pencil me-1"></i><?= $workSchedule ? 'Edit schedule' : 'Set schedule' ?>
                                      </button>
                                    </div>
                                  <?php endif; ?>
                                </div>
                                <?php if($schedule_msg): ?><div class="alert <?= $schedErrMsg ? 'alert-danger' : 'alert-success' ?> py-2"><?= htmlspecialchars($schedule_msg) ?></div><?php endif; ?>
                                <div class="d-flex flex-wrap align-items-center gap-2 mb-3 p-2 border rounded bg-light">
                                  <strong><i class="bi bi-calendar-x me-1"></i>Weekly off:</strong>
                                  <span><?= htmlspecialchars($woDayNames[$woDay]) ?></span>
                                  <span class="small text-muted"><?= $woOwnDay === null ? '(company default)' : '(set for this employee; company: ' . htmlspecialchars($woDayNames[$woCompanyDay]) . ')' ?></span>
                                  <?php if ($canManageOpsPin): ?>
                                    <form method="post" class="d-flex align-items-center gap-2 ms-md-auto">
                                      <?php csrf_field(); ?>
                                      <input type="hidden" name="save_weekly_off" value="1">
                                      <select name="weekly_off" class="form-select form-select-sm w-auto" aria-label="Weekly off">
                                        <option value="" <?= $woOwnDay === null ? 'selected' : '' ?>>Company default (<?= htmlspecialchars($woDayNames[$woCompanyDay]) ?>)</option>
                                        <?php foreach ($woDayNames as $woNum => $woName): ?>
                                          <option value="<?= $woNum ?>" <?= $woOwnDay === $woNum ? 'selected' : '' ?>><?= $woName ?></option>
                                        <?php endforeach; ?>
                                      </select>
                                      <button type="submit" class="btn btn-primary btn-sm">Save</button>
                                    </form>
                                  <?php endif; ?>
                                </div>
                                <?php $woPlans = hr_weekly_off_plans_for_employee($conn, (int)$emp['id']); ?>
                                <?php if ($woPlans): ?>
                                  <div class="alert alert-info py-2 small mb-3">
                                    <?php foreach ($woPlans as $woPlan): $woEvery = max(1, (int)$woPlan['repeat_weeks']); ?>
                                      <div>
                                        <i class="bi bi-info-circle me-1"></i>Weekly off of <strong><?= htmlspecialchars($woDayNames[(int)$woPlan['weekday']] ?? '') ?></strong><?= $woEvery > 1 ? ' (every ' . $woEvery . ' weeks)' : '' ?>
                                        from <?= htmlspecialchars(date('j M Y', strtotime($woPlan['date_from']))) ?> to <?= htmlspecialchars(date('j M Y', strtotime($woPlan['date_to']))) ?>
                                        is set from the Attendance module.
                                      </div>
                                    <?php endforeach; ?>
                                  </div>
                                <?php endif; ?>

                                <div class="row row-cols-2 row-cols-md-4 row-cols-xl-7 g-2">
                                  <?php foreach ($schedDays as $sd => $sdNum):
                                    $sdLabel = $woDay === $sdNum ? 'Off'
                                        : ($workSchedule ? (string)($workSchedule[$sd . '_hours'] ?? '') : '9:00 AM - 6:00 PM');
                                    $sdRanges = hr_schedule_ranges($sdLabel);
                                    $sdHours = hr_schedule_parse_hours($sdLabel);
                                    $sdIsWo = $woDay === $sdNum;
                                    $sdNight = (bool)array_filter($sdRanges, static fn($r) => $r['overnight']);
                                    if ($sdHours > 0) { $schedWeekHours += $sdHours; $schedWorkDays++; }
                                    $sdFlex = !$sdRanges && $sdHours > 0;
                                    $sdClass = ($sdRanges || $sdFlex ? '' : ($sdIsWo || trim($sdLabel) !== '' ? 'sched-rest' : 'sched-unset')) . ($workSchedule ? '' : ' sched-default');
                                  ?>
                                    <div class="col">
                                      <div class="sched-card <?= $sdClass ?>">
                                        <div class="sched-day">
                                          <span><?= ucfirst(substr($sd, 0, 3)) ?></span>
                                          <?php if (!$workerReadOnly): ?>
                                            <button type="button" class="sched-day-edit" data-bs-toggle="modal" data-bs-target="#scheduleModal" data-sched-open="<?= $sd ?>" title="Edit <?= ucfirst($sd) ?>" aria-label="Edit <?= ucfirst($sd) ?>"><i class="bi bi-pencil"></i></button>
                                          <?php endif; ?>
                                        </div>
                                        <div class="sched-body">
                                          <?php if ($sdRanges): ?>
                                            <?php foreach ($sdRanges as $r): ?>
                                              <div class="sched-duty"><?= htmlspecialchars($r['start']) ?> – <?= htmlspecialchars($r['end']) ?><?php if ($r['overnight']): ?> <span class="sched-plus">(+1)</span><?php endif; ?></div>
                                            <?php endforeach; ?>
                                          <?php elseif ($sdFlex): ?>
                                            <div class="sched-duty">Any time</div>
                                          <?php elseif ($sdIsWo): ?>
                                            Weekly off
                                          <?php elseif ($workSchedule && trim($sdLabel) !== ''): ?>
                                            Day off
                                          <?php else: ?>
                                            Not set
                                          <?php endif; ?>
                                        </div>
                                        <?php if ($sdRanges || $sdFlex): ?>
                                          <div class="sched-foot">
                                            <span><?= rtrim(rtrim(number_format($sdHours, 2), '0'), '.') ?> h</span>
                                            <?php if (count($sdRanges) > 1): ?><span class="sched-tag"><?= count($sdRanges) ?> duties</span><?php endif; ?>
                                            <?php if ($sdNight): ?><span class="sched-tag night">night</span><?php endif; ?>
                                            <?php if ($sdFlex): ?><span class="sched-tag">flexible</span><?php endif; ?>
                                            <?php if (!$workSchedule): ?><span class="sched-tag" style="background:#fff7e6;color:#9a6700">default</span><?php endif; ?>
                                          </div>
                                        <?php endif; ?>
                                      </div>
                                    </div>
                                  <?php endforeach; ?>
                                </div>
                                <div class="d-flex flex-wrap justify-content-between gap-2 mt-2 small text-muted">
                                  <span><?= $workSchedule && $workSchedule['notes'] ? 'Notes: ' . htmlspecialchars($workSchedule['notes']) : '' ?></span>
                                  <?php if ($workSchedule): ?>
                                    <span>Week total: <strong class="text-dark"><?= rtrim(rtrim(number_format($schedWeekHours, 2), '0'), '.') ?> h</strong> · <?= $schedWorkDays ?> working day<?= $schedWorkDays === 1 ? '' : 's' ?></span>
                                  <?php else: ?>
                                    <span>Default schedule (not saved yet): <strong class="text-dark"><?= rtrim(rtrim(number_format($schedWeekHours, 2), '0'), '.') ?> h</strong> · <?= $schedWorkDays ?> working days. Click <strong>Set schedule</strong> to save or change it.</span>
                                  <?php endif; ?>
                                </div>
                              </div>
                            </div>
                          </div>

                          <!-- Activity Log -->
                          <div class="tab-pane fade" id="tab-activity">
                            <div class="card mt-3">
                              <div class="card-body">
                                <h6 class="mb-3">Activity Log</h6>
                                <div class="table-responsive">
                                  <table class="table table-sm table-hover">
                                    <thead class="table-light">
                                      <tr>
                                        <th>Date & Time</th>
                                        <th>Action</th>
                                        <th>Description</th>
                                        <th>Changed Field</th>
                                        <th>Performed By</th>
                                      </tr>
                                    </thead>
                                    <tbody>
                                      <?php if(!$activityLog): ?>
                                        <tr><td colspan="5" class="text-center text-muted py-3">No activity recorded.</td></tr>
                                      <?php else: foreach($activityLog as $act): ?>
                                        <tr>
                                          <td><?= date('M j, Y g:i A', strtotime($act['created_at'])) ?></td>
                                          <td><span class="badge text-bg-secondary"><?= htmlspecialchars($act['action_type']) ?></span></td>
                                          <td><?= htmlspecialchars($act['action_description'] ?? '—') ?></td>
                                          <td><?= htmlspecialchars($act['changed_field'] ?? '—') ?></td>
                                          <td><?= htmlspecialchars($act['performed_by_name'] ?? 'System') ?></td>
                                      </tr>
                                    <?php endforeach; endif; ?>
                                    </tbody>
                                  </table>
                                </div>
                              </div>
                            </div>
                          </div>
                          
</div>

<!-- Add/Edit Document Modal (existing) -->
<?php if (!$workerReadOnly): ?>
<?php if ($canManageLoans): ?>
<div class="modal fade" id="bonusEditModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form method="post" enctype="multipart/form-data" class="modal-content">
      <?php csrf_field(); ?>
      <input type="hidden" name="edit_bonus" id="bonusEditId" value="">
      <div class="modal-header">
        <h5 class="modal-title">Edit Bonus</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label">Amount <span class="text-danger">*</span></label>
          <input type="number" name="bonus_amount" id="bonusEditAmount" step="0.01" min="0.01" class="form-control" required>
        </div>
        <?php if (hr_bonus_month_ready($conn)): ?>
        <div class="mb-3">
          <label class="form-label">Month <span class="text-danger">*</span></label>
          <input type="month" name="bonus_month" id="bonusEditMonth" class="form-control" required>
          <div class="form-text">The payroll month this bonus is paid in.</div>
        </div>
        <?php endif; ?>
        <div>
          <label class="form-label">Description <span class="text-danger">*</span></label>
          <input type="text" name="bonus_description" id="bonusEditDescription" maxlength="500" class="form-control" required>
        </div>
        <?php if (hr_adj_ready($conn, 'bonus')): ?>
        <div class="mt-3">
          <label class="form-label">Upload attachments <span class="text-muted">(optional)</span></label>
          <input type="file" name="bonus_files[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp" class="form-control">
          <div class="form-text">Added to the attachments already on this bonus.</div>
        </div>
        <?php endif; ?>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button class="btn btn-primary">Save</button>
      </div>
    </form>
  </div>
</div>
<div class="modal fade" id="bonusHistoryModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="bi bi-clock-history"></i> Bonus History</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <?php if (!$bonusHistory): ?>
          <div class="text-center text-muted py-4">No bonus history yet.</div>
        <?php else: ?>
        <div class="table-responsive">
          <table class="table table-sm align-middle mb-0">
            <thead class="table-light">
              <tr>
                <th style="width:170px;">Date</th>
                <th style="width:160px;">By</th>
                <th style="width:120px;">Action</th>
                <th>Details</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($bonusHistory as $bonusHist): ?>
              <tr>
                <td class="text-nowrap"><?= htmlspecialchars($bonusHist['when']) ?></td>
                <td><?= htmlspecialchars($bonusHist['by']) ?></td>
                <td><span class="badge text-bg-<?= htmlspecialchars($bonusHist['class']) ?>"><?= htmlspecialchars($bonusHist['label']) ?></span></td>
                <td><?= htmlspecialchars($bonusHist['text']) ?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php endif; ?>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>
<script>
document.getElementById('bonusEditModal').addEventListener('show.bs.modal', function (e) {
  var btn = e.relatedTarget;
  if (!btn) return;
  document.getElementById('bonusEditId').value = btn.getAttribute('data-bonus-id');
  document.getElementById('bonusEditAmount').value = btn.getAttribute('data-bonus-amount');
  var bonusMonthInput = document.getElementById('bonusEditMonth');
  if (bonusMonthInput) bonusMonthInput.value = btn.getAttribute('data-bonus-month') || '';
  document.getElementById('bonusEditDescription').value = btn.getAttribute('data-bonus-description');
});
</script>
<?php endif; ?>

<div class="modal fade" id="docModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form class="modal-content" method="post" enctype="multipart/form-data">
                          <?php csrf_field(); ?>
      <div class="modal-header">
        <h5 class="modal-title" id="docModalTitle">Add Document</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body" data-expiry-rule>
        <input type="hidden" name="doc_action" id="doc_action" value="create">
        <input type="hidden" name="doc_id" id="doc_id">

        <div class="mb-2">
            <label class="form-label">Type</label>
            <select name="doc_type" id="doc_type" class="form-select" required data-req-type>
                <option value="">-- choose --</option>
                <option>Passport</option>
                <option>Visa</option>
                <option>LaborCard</option>
                <option>National ID</option>
                <option>Contract</option>
                <option>Other</option>
            </select>
        </div>
        <div class="mb-2">
            <label class="form-label">Number</label>
            <input type="text" name="doc_number" id="doc_number" class="form-control">
        </div>
        <div class="row">
            <div class="col-md-6 mb-2">
                <label class="form-label">Issued at</label>
                <input type="date" name="issued_at" id="issued_at" class="form-control">
            </div>
            <div class="col-md-6 mb-2">
                <label class="form-label">Expiry Date<span class="text-danger d-none" data-req-only> *</span></label>
                <input type="date" name="expires_at" id="expires_at" class="form-control" data-req-expiry>
                <div class="form-check mt-1 d-none" data-req-only>
                    <input class="form-check-input" type="checkbox" name="expiry_na" value="1" id="expiry_na" data-req-na>
                    <label class="form-check-label small" for="expiry_na">No expiry date (N/A)</label>
                </div>
            </div>
        </div>
        <div class="mb-2">
            <label class="form-label">File (PDF/JPG/PNG)</label>
            <input type="file" name="doc_file" class="form-control" accept=".pdf,.jpg,.jpeg,.png">
        </div>
        <div>
            <label class="form-label">Notes</label>
            <textarea name="notes" id="notes" class="form-control" rows="2"></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button class="btn btn-success">Save</button>
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<!-- Edit Contact Info Modal (for employees - self-service) -->
<?php if ($isWorkerSelfService): ?>
<div class="modal fade" id="editContactInfoModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form class="modal-content" method="post">
      <?php csrf_field(); ?>
      <div class="modal-header">
        <h5 class="modal-title">Update Contact Information</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" name="update_contact_info" value="1">
        <div class="mb-3">
          <label class="form-label">Email Address</label>
          <input type="email" name="email" class="form-control" value="<?= htmlspecialchars($emp['email'] ?? '') ?>" placeholder="Enter email address">
          <small class="text-muted">Leave empty to remove email</small>
        </div>
        <div class="mb-3">
          <label class="form-label">Mobile Number</label>
          <input type="text" name="phone" class="form-control" value="<?= htmlspecialchars($emp['phone'] ?? '') ?>" placeholder="Enter mobile number">
          <small class="text-muted">Leave empty to remove phone number</small>
        </div>
        <div class="alert alert-info small mb-0">
          <i class="bi bi-info-circle me-1"></i>You can only update your own contact information.
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary">Save Changes</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<!-- New Leave Request Modal -->
<div class="modal fade" id="leaveModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form class="modal-content" method="post" enctype="multipart/form-data">
                          <?php csrf_field(); ?>
      <div class="modal-header">
        <h5 class="modal-title">New Leave Request</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" name="leave_create" value="1">
        <div class="mb-2">
          <label class="form-label">Type *</label>
          <select name="leave_type_id" class="form-select" required>
            <option value="">-- Select --</option>
            <?php foreach ($leave_types as $tid=>$tn): ?>
              <option value="<?= (int)$tid ?>"><?= htmlspecialchars($tn) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="row">
          <div class="col-md-6 mb-2">
            <label class="form-label">From *</label>
            <input type="date" name="date_from" class="form-control" required>
          </div>
          <div class="col-md-6 mb-2">
            <label class="form-label">To *</label>
            <input type="date" name="date_to" class="form-control" required>
          </div>
        </div>
        <div class="mb-2">
          <label class="form-label">Reason</label>
          <input name="reason" class="form-control">
        </div>
        <div class="mb-2">
          <label class="form-label">Attachment</label>
          <input type="file" name="leave_attachment" class="form-control">
        </div>
      </div>
      <div class="modal-footer">
        <button type="submit" class="btn btn-success" id="leaveSubmitBtn">
          <span class="spinner-border spinner-border-sm d-none me-2" role="status" aria-hidden="true"></span>
          <span class="btn-text">Submit</span>
        </button>
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
      </div>
    </form>
  </div>
</div>
<script>
// Leave: To can't be before From.
(function () {
  var m = document.getElementById('leaveModal');
  if (!m) return;
  var from = m.querySelector('input[name="date_from"]'), to = m.querySelector('input[name="date_to"]');
  if (!from || !to) return;
  from.addEventListener('change', function () {
    to.min = from.value;
    if (to.value && to.value < from.value) to.value = from.value;
  });
})();
</script>

<!-- Request Cash Advance Modal (for employees) -->
<?php if ($workerReadOnly): 
    $eligibility = $cashAdvancePolicy ? checkCashAdvanceEligibility($conn, $emp, $cashAdvancePolicy, $employeeMaxLimit) : ['eligible' => true, 'reasons' => [], 'remaining_limit' => null];
    $maxAmount = $cashAdvancePolicy ? getMaxAdvanceAmount($conn, $emp, $cashAdvancePolicy, $employeeMaxLimit) : null;
    $currentOutstanding = $cashAdvancePolicy ? getCurrentOutstandingBalance($conn, (int)$emp['id']) : 0;
    // Determine the effective maximum (per-request limit or remaining total limit, whichever is lower)
    $effectiveMax = $maxAmount;
    if ($eligibility['remaining_limit'] !== null) {
        $effectiveMax = $effectiveMax === null ? $eligibility['remaining_limit'] : min($effectiveMax, $eligibility['remaining_limit']);
    }
?>
<div class="modal fade" id="requestCashAdvanceModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form class="modal-content" method="post" id="cashAdvanceRequestForm">
      <?php csrf_field(); ?>
      <div class="modal-header">
        <h5 class="modal-title">Request Cash Advance</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" name="cash_advance_request" value="1">
        
        <?php if (!$eligibility['eligible']): ?>
        <div class="alert alert-warning">
          <strong><i class="bi bi-exclamation-triangle me-2"></i>Not Eligible:</strong>
          <ul class="mb-0 mt-2">
            <?php foreach ($eligibility['reasons'] as $reason): ?>
              <li><?= htmlspecialchars($reason) ?></li>
            <?php endforeach; ?>
          </ul>
        </div>
        <?php endif; ?>
        
        <?php 
        $effectiveMax = $maxAmount;
        if ($eligibility['remaining_limit'] !== null) {
            $effectiveMax = $effectiveMax === null ? $eligibility['remaining_limit'] : min($effectiveMax, $eligibility['remaining_limit']);
        }
        if ($maxAmount !== null || $eligibility['remaining_limit'] !== null): ?>
        <div class="alert alert-info">
          <?php if ($maxAmount !== null): ?>
            <div><strong>Maximum Per Request:</strong> <?= number_format($maxAmount, 2) ?> AED</div>
          <?php endif; ?>
          <?php if ($eligibility['remaining_limit'] !== null): ?>
            <div class="mt-1">
              <strong>Current Outstanding:</strong> <?= number_format($currentOutstanding, 2) ?> AED · 
              <strong>Remaining Limit:</strong> <span class="text-<?= $eligibility['remaining_limit'] > 0 ? 'success' : 'danger' ?>"><?= number_format($eligibility['remaining_limit'], 2) ?> AED</span>
            </div>
          <?php endif; ?>
          <?php if ($effectiveMax !== null && $effectiveMax < ($maxAmount ?? PHP_INT_MAX)): ?>
            <div class="mt-1"><strong>Effective Maximum:</strong> <?= number_format($effectiveMax, 2) ?> AED (limited by total advance limit)</div>
          <?php endif; ?>
        </div>
        <?php endif; ?>
        
        <div class="mb-3">
          <label class="form-label">Amount (AED) *</label>
          <input type="number" name="requested_amount" step="0.01" min="0.01" 
                 <?= $effectiveMax !== null ? 'max="' . number_format($effectiveMax, 2, '.', '') . '"' : '' ?>
                 class="form-control" required placeholder="Enter amount" id="requestedAmountInput"
                 <?= !$eligibility['eligible'] ? 'disabled' : '' ?>>
          <?php if ($effectiveMax !== null): ?>
            <div class="form-text">Maximum allowed: <?= number_format($effectiveMax, 2) ?> AED</div>
          <?php endif; ?>
        </div>
        <div class="mb-3">
          <label class="form-label">Reason *</label>
          <textarea name="reason" class="form-control" rows="3" required placeholder="Please provide a reason for this cash advance request"></textarea>
        </div>
        <div class="mb-3">
          <label class="form-label">Date</label>
          <input type="date" name="tx_date" value="<?= date('Y-m-d') ?>" class="form-control" required>
        </div>
      </div>
      <div class="modal-footer">
        <button type="submit" class="btn btn-primary" id="cashAdvanceSubmitBtn">
          <span class="spinner-border spinner-border-sm d-none me-2" role="status" aria-hidden="true"></span>
          <span class="btn-text">Submit Request</span>
        </button>
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<!-- Approve/Reject Cash Advance Modals (for Owner only) -->
<?php if ($isOwner && !empty($cashRows)): ?>
  <?php foreach($cashRows as $r): 
    if (($r['request_status'] ?? null) !== 'pending') continue;
    $reqId = (int)$r['id'];
    $reqAmount = (float)($r['requested_amount'] ?? $r['amount']);
  ?>
  <!-- Approve Modal for Request #<?= $reqId ?> -->
  <div class="modal fade" id="approveCashAdvanceModal<?= $reqId ?>" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
      <form class="modal-content" method="post">
        <?php csrf_field(); ?>
        <div class="modal-header">
          <h5 class="modal-title">Approve Cash Advance Request</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <input type="hidden" name="approve_cash_adv" value="<?= $reqId ?>">
          <div class="mb-3">
            <label class="form-label">Requested Amount</label>
            <input type="text" class="form-control" value="<?= number_format($reqAmount, 2) ?> AED" readonly>
          </div>
          <div class="mb-3">
            <label class="form-label">Approved Amount (AED) *</label>
            <input type="number" name="approved_amount" step="0.01" min="0.01" class="form-control" value="<?= number_format($reqAmount, 2, '.', '') ?>" required>
            <small class="text-muted">You can approve a different amount than requested.</small>
          </div>
          <div class="mb-3">
            <label class="form-label">Reason</label>
            <textarea name="description" class="form-control" rows="2" readonly><?= htmlspecialchars($r['description'] ?? '') ?></textarea>
          </div>
        </div>
        <div class="modal-footer">
          <button type="submit" class="btn btn-success">Approve</button>
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Reject Modal for Request #<?= $reqId ?> -->
  <div class="modal fade" id="rejectCashAdvanceModal<?= $reqId ?>" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
      <form class="modal-content" method="post">
        <?php csrf_field(); ?>
        <div class="modal-header">
          <h5 class="modal-title">Reject Cash Advance Request</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <input type="hidden" name="reject_cash_adv" value="<?= $reqId ?>">
          <div class="mb-3">
            <label class="form-label">Requested Amount</label>
            <input type="text" class="form-control" value="<?= number_format($reqAmount, 2) ?> AED" readonly>
          </div>
          <div class="mb-3">
            <label class="form-label">Reason</label>
            <textarea name="description" class="form-control" rows="2" readonly><?= htmlspecialchars($r['description'] ?? '') ?></textarea>
          </div>
          <div class="mb-3">
            <label class="form-label">Rejection Reason *</label>
            <textarea name="rejection_reason" class="form-control" rows="3" required placeholder="Please provide a reason for rejecting this request"></textarea>
          </div>
        </div>
        <div class="modal-footer">
          <button type="submit" class="btn btn-danger">Reject</button>
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        </div>
      </form>
    </div>
  </div>
  <?php endforeach; ?>
<?php endif; ?>

<!-- Emergency Contact Modal -->
<div class="modal fade" id="emergencyContactModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form class="modal-content" method="post">
      <?php csrf_field(); ?>
      <div class="modal-header">
        <h5 class="modal-title">Add Emergency Contact</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" name="add_emergency_contact" value="1">
        <div class="mb-3">
          <label class="form-label">Name *</label>
          <input type="text" name="name" class="form-control" required>
        </div>
        <div class="mb-3">
          <label class="form-label">Relationship</label>
          <input type="text" name="relationship" class="form-control" placeholder="e.g. Spouse, Parent, Sibling">
        </div>
        <div class="mb-3">
          <label class="form-label">Phone</label>
          <input type="text" name="phone" class="form-control">
        </div>
        <div class="mb-3">
          <label class="form-label">Email</label>
          <input type="email" name="email" class="form-control">
        </div>
        <div class="mb-3">
          <label class="form-label">Priority</label>
          <select name="priority" class="form-select">
            <option value="1">Primary</option>
            <option value="2">Secondary</option>
            <option value="3">Other</option>
          </select>
        </div>
      </div>
      <div class="modal-footer">
        <button type="submit" class="btn btn-primary">Add Contact</button>
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
      </div>
    </form>
  </div>
</div>

<!-- Internal Note Modal -->
<?php if (!$workerReadOnly): ?>
<div class="modal fade" id="noteModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form class="modal-content" method="post">
      <?php csrf_field(); ?>
      <div class="modal-header">
        <h5 class="modal-title">Add Internal Note</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" name="add_note" value="1">
        <div class="mb-3">
          <label class="form-label">Note Type</label>
          <select name="note_type" class="form-select">
            <option value="general">General</option>
            <option value="disciplinary">Disciplinary</option>
            <option value="performance">Performance</option>
            <option value="reminder">Reminder</option>
            <option value="other">Other</option>
          </select>
        </div>
        <div class="mb-3">
          <label class="form-label">Note *</label>
          <textarea name="note_text" class="form-control" rows="5" required></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button type="submit" class="btn btn-primary">Add Note</button>
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<!-- Employment History Modal -->
<?php if (!$workerReadOnly): ?>
<div class="modal fade" id="historyModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg">
    <form class="modal-content" method="post">
      <?php csrf_field(); ?>
      <div class="modal-header">
        <h5 class="modal-title">Add Employment History Entry</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" name="add_history" value="1">
        <div class="row">
          <div class="col-md-6 mb-3">
            <label class="form-label">Event Type *</label>
            <select name="event_type" class="form-select" required>
              <option value="hire">Hire</option>
              <option value="promotion">Promotion</option>
              <option value="transfer">Transfer</option>
              <option value="salary_change">Salary Change</option>
              <option value="position_change">Position Change</option>
              <option value="termination">Termination</option>
              <option value="other">Other</option>
            </select>
          </div>
          <div class="col-md-6 mb-3">
            <label class="form-label">Event Date *</label>
            <input type="date" name="event_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label">Title/Position</label>
          <input type="text" name="title" class="form-control">
        </div>
        <div class="row">
          <div class="col-md-6 mb-3">
            <label class="form-label">Department</label>
            <select name="department_id" class="form-select">
              <option value="">—</option>
              <?php 
              $depts = $conn->query("SELECT id, name FROM departments ORDER BY name")->fetchAll(PDO::FETCH_KEY_PAIR);
              foreach($depts as $did => $dname): ?>
                <option value="<?= $did ?>"><?= htmlspecialchars($dname) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-6 mb-3">
            <label class="form-label">Location</label>
            <select name="location_id" class="form-select">
              <option value="">—</option>
              <?php 
              $locs = $conn->query("SELECT id, name FROM locations ORDER BY name")->fetchAll(PDO::FETCH_KEY_PAIR);
              foreach($locs as $lid => $lname): ?>
                <option value="<?= $lid ?>"><?= htmlspecialchars($lname) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="row">
          <div class="col-md-6 mb-3">
            <label class="form-label">Salary Before</label>
            <input type="number" step="0.01" name="salary_before" class="form-control">
          </div>
          <div class="col-md-6 mb-3">
            <label class="form-label">Salary After</label>
            <input type="number" step="0.01" name="salary_after" class="form-control">
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label">Notes</label>
          <textarea name="notes" class="form-control" rows="3"></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button type="submit" class="btn btn-primary">Add Entry</button>
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<!-- Work Schedule Modal -->
<?php if (!$workerReadOnly): ?>
<div class="modal fade" id="scheduleModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-scrollable">
    <form class="modal-content sched-edit" method="post" data-tpl="<?= htmlspecialchars(json_encode(hr_shift_templates_for_js($conn))) ?>">
      <?php csrf_field(); ?>
      <div class="modal-header">
        <h5 class="modal-title" data-sched-title data-all="<?= $workSchedule ? 'Edit work schedule' : 'Set work schedule' ?>"><?= $workSchedule ? 'Edit work schedule' : 'Set work schedule' ?></h5>
        <button type="button" class="btn btn-sm btn-link ms-2" data-sched-all>Show all days</button>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" name="save_schedule" value="1">
        <div class="small text-muted mb-2">Add one or more duties for each day, or pick a saved shift. A duty that ends earlier than it starts runs into the next day (e.g. 17:00 – 02:00).</div>
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
          <span class="d-flex flex-wrap align-items-center gap-2" data-tpl-allwrap>
            <span class="small fw-semibold">Shift for all working days:</span>
            <select class="form-select form-select-sm w-auto" data-tpl-all aria-label="Shift for all working days"></select>
            <button type="button" class="btn btn-sm btn-outline-primary" data-tpl-apply-all>Apply</button>
          </span>
          <?php if ($canManageOpsPin): ?>
            <button type="button" class="btn btn-sm btn-link ms-auto" data-tpl-manage><i class="bi bi-sliders me-1"></i>Manage shifts</button>
          <?php endif; ?>
        </div>
        <?php if ($canManageOpsPin): ?>
          <div class="border rounded p-2 mb-3 bg-light" data-tpl-panel hidden>
            <div class="d-flex justify-content-between align-items-center mb-1">
              <strong class="small">Saved shifts</strong>
              <button type="button" class="btn-close btn-sm" data-tpl-close aria-label="Close"></button>
            </div>
            <table class="table table-sm align-middle mb-2 small"><tbody data-tpl-list></tbody></table>
            <div class="row g-2 align-items-end">
              <div class="col-md-3">
                <label class="form-label small mb-1" data-tpl-formtitle>New shift</label>
                <input type="text" class="form-control form-control-sm" maxlength="40" placeholder="Name, e.g. Night" data-tpl-name>
              </div>
              <div class="col-6 col-md-2" data-tpl-flexhours>
                <label class="form-label small mb-1">Hours, any time</label>
                <input type="number" class="form-control form-control-sm" min="0.5" max="24" step="0.5" value="8" data-tpl-flexin aria-label="Flexible hours">
              </div>
              <?php for ($tplI = 0; $tplI < HR_SHIFT_TEMPLATE_MAX_DUTIES; $tplI++): ?>
                <div class="col-6 col-md-2" data-tpl-dutycol>
                  <label class="form-label small mb-1">Duty <?= $tplI + 1 ?><?= $tplI ? ' (optional)' : '' ?></label>
                  <div class="d-flex gap-1">
                    <input type="time" class="form-control form-control-sm" data-tpl-start aria-label="Duty <?= $tplI + 1 ?> start">
                    <input type="time" class="form-control form-control-sm" data-tpl-end aria-label="Duty <?= $tplI + 1 ?> end">
                  </div>
                </div>
              <?php endfor; ?>
              <div class="col-md-3 d-flex gap-2">
                <button type="button" class="btn btn-sm btn-primary" data-tpl-save>Save shift</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-tpl-new>Clear</button>
              </div>
            </div>
            <div class="form-check small mt-2 mb-0">
              <input class="form-check-input" type="checkbox" id="tplFlex" data-tpl-flex>
              <label class="form-check-label" for="tplFlex">Flexible: a number of hours, any time (no start and end)</label>
            </div>
            <div class="small text-danger mt-1" data-tpl-err></div>
          </div>
        <?php endif; ?>
        <div class="row row-cols-1 row-cols-sm-2 row-cols-lg-4 g-2 mb-3">
          <?php foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $sd):
            // What is saved. No schedule yet: 09:00 – 18:00, with the weekly off suggested as Day off (it can be changed).
            $sdWo = (int)date('N', strtotime($sd)) === $woDay;
            $sdLabel = $workSchedule ? (string)($workSchedule[$sd . '_hours'] ?? '') : ($sdWo ? 'Off' : '9:00 AM - 6:00 PM');
            $sdRanges = hr_schedule_ranges($sdLabel);
            $sdOff = !$sdRanges && preg_match('/^(off|holiday|rest|none|n\/a)$/i', trim($sdLabel));
            $sdFlex = !$sdRanges && !$sdOff && is_numeric(trim($sdLabel)) && (float)$sdLabel > 0;
            if (!$sdRanges && !$sdOff) { $sdRanges = [['start' => '', 'end' => '']]; }
          ?>
            <div class="col sched-daycol" data-sched-col="<?= $sd ?>">
              <div class="sched-card p-2 <?= $sdOff ? 'is-off' : '' ?> <?= $sdFlex ? 'is-flex' : '' ?>" data-sched-day="<?= $sd ?>">
                <div class="d-flex justify-content-between align-items-center mb-2">
                  <span class="fw-bold"><?= ucfirst($sd) ?></span>
                  <span class="small fw-semibold text-muted" data-sched-hours></span>
                </div>
                <select class="form-select form-select-sm mb-2" data-tpl-day aria-label="<?= ucfirst($sd) ?> shift"></select>
                <div class="sched-rows">
                  <?php foreach ($sdRanges as $r): ?>
                    <div class="sched-row">
                      <input type="time" class="form-control" name="sched[<?= $sd ?>][start][]" value="<?= htmlspecialchars($r['start']) ?>" aria-label="<?= ucfirst($sd) ?> start">
                      <span>–</span>
                      <input type="time" class="form-control" name="sched[<?= $sd ?>][end][]" value="<?= htmlspecialchars($r['end']) ?>" aria-label="<?= ucfirst($sd) ?> end">
                      <button type="button" class="btn btn-sm btn-link text-danger px-1" data-sched-remove title="Remove this duty">✕</button>
                    </div>
                  <?php endforeach; ?>
                </div>
                <div data-sched-flexwrap>
                  <div class="d-flex align-items-center gap-2">
                    <span class="small">Flexible, any time:</span>
                    <input type="number" class="form-control form-control-sm" style="width: 5.5rem;" min="0.5" max="24" step="0.5" name="sched[<?= $sd ?>][flex]" value="<?= $sdFlex ? htmlspecialchars(trim($sdLabel)) : '8' ?>" aria-label="<?= ucfirst($sd) ?> flexible hours" data-sched-flex <?= $sdFlex ? '' : 'disabled' ?>>
                    <span class="small">h</span>
                  </div>
                  <button type="button" class="btn btn-sm btn-link px-0" data-sched-unflex>Use start and end times</button>
                </div>
                <div class="sched-next" data-sched-next></div>
                <div class="d-flex justify-content-between align-items-center mt-1">
                  <button type="button" class="btn btn-sm btn-outline-primary py-0 sched-add" data-sched-add>+ Add duty</button>
                  <div class="form-check m-0">
                    <input class="form-check-input" type="checkbox" id="schedOff_<?= $sd ?>" name="sched[<?= $sd ?>][off]" value="1" <?= $sdOff ? 'checked' : '' ?> data-sched-off>
                    <label class="form-check-label small" for="schedOff_<?= $sd ?>">Day off<?= $sdWo ? ' <span class="text-muted">(weekly off)</span>' : '' ?></label>
                  </div>
                </div>
              </div>
            </div>
          <?php endforeach; ?>
          <div class="col sched-totalcol">
            <div class="sched-card p-2 justify-content-center text-center bg-light">
              <div class="small text-muted">Week total</div>
              <div class="fs-4 fw-bold" data-sched-total>0 h</div>
            </div>
          </div>
        </div>
        <div class="row g-2">
          <div class="col-md-4">
            <label class="form-label">Effective from</label>
            <input type="date" name="effective_from" class="form-control" value="<?= date('Y-m-d') ?>" required>
          </div>
          <div class="col-md-4">
            <label class="form-label">Effective to (optional)</label>
            <input type="date" name="effective_to" class="form-control">
          </div>
          <div class="col-md-4">
            <label class="form-label">Notes</label>
            <input type="text" name="notes" class="form-control" value="<?= htmlspecialchars((string)($workSchedule['notes'] ?? '')) ?>">
          </div>
        </div>
        <div class="small text-muted mt-2">Saving starts this schedule from the "Effective from" date; earlier dates keep the schedule they had. The type (regular, shift, part time, flexible) is set from the days.</div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary">Save schedule</button>
      </div>
    </form>
  </div>
</div>
<script>
(function () {
  // Schedule editor: add/remove duties, Day off, and live hours (overnight counts into the next day).
  function minutes(v) { var m = /^(\d{2}):(\d{2})$/.exec(v || ''); return m ? (+m[1]) * 60 + (+m[2]) : null; }
  function fmt(h) { return (Math.round(h * 100) / 100).toString() + ' h'; }
  function update(form) {
    var total = 0;
    form.querySelectorAll('[data-sched-day]').forEach(function (card) {
      var off = card.querySelector('[data-sched-off]').checked, hours = 0, night = false;
      card.classList.toggle('is-off', off);
      if (!off && card.classList.contains('is-flex')) {
        hours = parseFloat(card.querySelector('[data-sched-flex]').value) || 0;
      } else if (!off) {
        card.querySelectorAll('.sched-row').forEach(function (row) {
          var t = row.querySelectorAll('input[type=time]'), a = minutes(t[0].value), b = minutes(t[1].value);
          if (a === null || b === null || a === b) return;
          if (b < a) { night = true; b += 1440; }
          hours += (b - a) / 60;
        });
      }
      total += hours;
      card.querySelector('[data-sched-hours]').textContent = off ? 'Day off' : (hours ? fmt(hours) : '');
      card.querySelector('[data-sched-next]').textContent = night ? '(+1) runs into the next day' : '';
    });
    form.querySelector('[data-sched-total]').textContent = fmt(total);
  }
  var form = document.querySelector('form.sched-edit');
  if (!form) return;
  // A day's pencil shows only that day (the other days are still saved as they are).
  function show(day) {
    var title = form.querySelector('[data-sched-title]');
    form.classList.toggle('one-day', !!day);
    form.querySelectorAll('[data-sched-col]').forEach(function (c) { c.classList.toggle('is-picked', c.dataset.schedCol === day); });
    title.textContent = day ? 'Edit ' + day.charAt(0).toUpperCase() + day.slice(1) : title.dataset.all;
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-sched-open]');
    if (b) show(b.dataset.schedOpen);
    if (e.target.closest('[data-sched-all]')) show('');
  });
  form.addEventListener('input', function () { update(form); });
  form.addEventListener('change', function () { update(form); });
  form.addEventListener('click', function (e) {
    var add = e.target.closest('[data-sched-add]'), rem = e.target.closest('[data-sched-remove]');
    if (add) {
      var rows = add.closest('[data-sched-day]').querySelector('.sched-rows');
      var copy = rows.querySelector('.sched-row').cloneNode(true);
      copy.querySelectorAll('input').forEach(function (i) { i.value = ''; });
      rows.appendChild(copy);
      copy.querySelector('input').focus();
    }
    if (rem) {
      var all = rem.closest('.sched-rows').querySelectorAll('.sched-row');
      if (all.length > 1) { rem.closest('.sched-row').remove(); }
      else { rem.closest('.sched-row').querySelectorAll('input').forEach(function (i) { i.value = ''; }); }
    }
    if (add || rem) update(form);
  });
  // Shift templates: a pick fills a day's duties; Apply fills every working day
  // (the weekly off stays locked); Manage shifts saves templates without leaving.
  var tpls = JSON.parse(form.dataset.tpl || '[]');
  function setFlex(card, on, hours) {
    var input = card.querySelector('[data-sched-flex]');
    card.classList.toggle('is-flex', on);
    input.disabled = !on;
    if (on && hours) input.value = hours;
  }
  function fillDay(card, t) {
    var off = card.querySelector('[data-sched-off]');
    if (off.disabled) return;
    off.checked = !t;
    if (t) setFlex(card, !!t.flex, t.flex);
    var duties = t && !t.flex ? t.duties : null;
    if (duties) {
      var rows = card.querySelector('.sched-rows'), first = rows.querySelector('.sched-row');
      rows.querySelectorAll('.sched-row').forEach(function (r) { if (r !== first) r.remove(); });
      duties.forEach(function (d, i) {
        var row = i ? first.cloneNode(true) : first;
        var t = row.querySelectorAll('input[type=time]');
        t[0].value = d[0]; t[1].value = d[1];
        if (i) rows.appendChild(row);
      });
    }
  }
  function options(sel, first) {
    sel.innerHTML = '';
    sel.appendChild(new Option(first, ''));
    tpls.forEach(function (t) { sel.appendChild(new Option(t.name + ' · ' + t.label.replace(/:00 /g, ' '), String(t.id))); });
    sel.appendChild(new Option('Day off', 'off'));
  }
  function picked(v) { return v === 'off' ? null : tpls.filter(function (t) { return String(t.id) === v; })[0] || null; }
  function renderPickers() {
    form.querySelectorAll('[data-tpl-day]').forEach(function (s) { options(s, 'Shift…'); });
    var all = form.querySelector('[data-tpl-all]');
    if (all) options(all, 'Pick a shift');
  }
  form.addEventListener('change', function (e) {
    var s = e.target.closest('[data-tpl-day]');
    if (!s || s.value === '') return;
    fillDay(s.closest('[data-sched-day]'), picked(s.value));
    s.value = '';
    update(form);
  });
  form.addEventListener('click', function (e) {
    var u = e.target.closest('[data-sched-unflex]');
    if (u) { setFlex(u.closest('[data-sched-day]'), false); update(form); }
    if (!e.target.closest('[data-tpl-apply-all]')) return;
    var v = form.querySelector('[data-tpl-all]').value;
    if (v === '') return;
    form.querySelectorAll('[data-sched-day]').forEach(function (card) {
      if (card.querySelector('[data-sched-off]').checked) return; // working days only
      fillDay(card, picked(v));
    });
    update(form);
  });
  var panel = form.querySelector('[data-tpl-panel]');
  if (panel) {
    var err = panel.querySelector('[data-tpl-err]'), editId = 0;
    var nameIn = panel.querySelector('[data-tpl-name]'), starts = panel.querySelectorAll('[data-tpl-start]'), ends = panel.querySelectorAll('[data-tpl-end]');
    var flexBox = panel.querySelector('[data-tpl-flex]'), flexIn = panel.querySelector('[data-tpl-flexin]');
    flexBox.addEventListener('change', function () { panel.classList.toggle('is-flex', flexBox.checked); });
    function edit(t) {
      editId = t ? t.id : 0;
      panel.querySelector('[data-tpl-formtitle]').textContent = t ? 'Edit "' + t.name + '"' : 'New shift';
      nameIn.value = t ? t.name : '';
      starts.forEach(function (s, i) { s.value = t && t.duties[i] ? t.duties[i][0] : ''; ends[i].value = t && t.duties[i] ? t.duties[i][1] : ''; });
      flexBox.checked = !!(t && t.flex);
      flexIn.value = t && t.flex ? t.flex : 8;
      panel.classList.toggle('is-flex', flexBox.checked);
      err.textContent = '';
    }
    function renderList() {
      var body = panel.querySelector('[data-tpl-list]');
      body.innerHTML = '';
      if (!tpls.length) { body.innerHTML = '<tr><td class="text-muted">No saved shifts.</td></tr>'; }
      tpls.forEach(function (t) {
        var tr = document.createElement('tr');
        tr.innerHTML = '<td class="fw-semibold"></td><td></td><td class="text-muted"></td><td class="text-end text-nowrap">'
          + '<button type="button" class="btn btn-sm btn-link py-0" data-tpl-edit>Edit</button>'
          + '<button type="button" class="btn btn-sm btn-link text-danger py-0" data-tpl-del>Delete</button></td>';
        tr.children[0].textContent = t.name;
        tr.children[1].textContent = t.label;
        tr.children[2].textContent = fmt(t.hours);
        tr.querySelector('[data-tpl-edit]').addEventListener('click', function () { edit(t); nameIn.focus(); });
        tr.querySelector('[data-tpl-del]').addEventListener('click', function () {
          if (confirm('Delete the shift "' + t.name + '"? Saved schedules keep their times.')) send({ shift_template_delete: '1', template_id: t.id });
        });
        body.appendChild(tr);
      });
    }
    function send(data, extra) {
      var fd = new FormData();
      fd.append('_csrf', form.querySelector('input[name=_csrf]').value);
      Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
      (extra || []).forEach(function (p) { fd.append(p[0], p[1]); });
      err.textContent = '';
      fetch(location.pathname + location.search, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then(function (r) { return r.json(); })
        .then(function (res) {
          if (res.templates) { tpls = res.templates; renderList(); renderPickers(); }
          if (res.ok) { edit(null); } else { err.textContent = res.error || 'Not saved.'; }
        })
        .catch(function () { err.textContent = 'Not saved. Check your connection and try again.'; });
    }
    form.querySelector('[data-tpl-manage]').addEventListener('click', function () { panel.hidden = !panel.hidden; if (!panel.hidden) renderList(); });
    panel.querySelector('[data-tpl-close]').addEventListener('click', function () { panel.hidden = true; });
    panel.querySelector('[data-tpl-new]').addEventListener('click', function () { edit(null); });
    panel.querySelector('[data-tpl-save]').addEventListener('click', function () {
      var extra = [];
      if (flexBox.checked) { extra.push(['flex', flexIn.value]); }
      else { starts.forEach(function (s, i) { extra.push(['start[]', s.value]); extra.push(['end[]', ends[i].value]); }); }
      send({ shift_template_save: '1', template_id: editId, name: nameIn.value }, extra);
    });
    // Enter in the panel must not save the whole schedule.
    panel.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); panel.querySelector('[data-tpl-save]').click(); } });
  }
  renderPickers();
  update(form);
})();
</script>
<?php endif; ?>

<!-- Copy schedule to others -->
<?php if ($canManageOpsPin && $workSchedule):
  $cpRows = $conn->query("
    SELECT e.id, e.employee_code, e.full_name, c.name AS company, d.name AS dept, l.name AS loc
    FROM employees e
    LEFT JOIN companies c ON c.id = e.company_id
    LEFT JOIN departments d ON d.id = e.department_id
    LEFT JOIN locations l ON l.id = e.location_id
    WHERE e.status = 'active' AND e.id <> " . (int)$emp['id'] . "
    ORDER BY c.name, e.full_name
  ")->fetchAll(PDO::FETCH_ASSOC);
  // Each one's schedule today, newest first, for the one-line "now" column.
  $cpNow = [];
  foreach ($conn->query("
    SELECT * FROM employee_work_schedules
    WHERE effective_from <= CURDATE() AND (effective_to IS NULL OR effective_to >= CURDATE())
    ORDER BY employee_id, effective_from DESC, id DESC
  ") as $r) {
      $cpNow[(int)$r['employee_id']] ??= $r;
  }
  // "Mon–Sat 9:00 AM - 6:00 PM · Sun Off": runs of days with the same hours.
  $cpLine = static function (?array $r): string {
      if (!$r) {
          return 'No schedule';
      }
      $runs = [];
      foreach (hr_schedule_day_columns() as $col) {
          $label = trim((string)($r[$col] ?? '')) ?: 'Off';
          if (is_numeric($label) && (float)$label > 0) {
              $label = 'Flexible ' . $label . ' h';
          }
          $day = ucfirst(substr($col, 0, 3));
          $last = count($runs) - 1;
          if ($last >= 0 && $runs[$last][2] === $label) {
              $runs[$last][1] = $day;
          } else {
              $runs[] = [$day, $day, $label];
          }
      }
      return implode(' · ', array_map(static fn($x) => ($x[0] === $x[1] ? $x[0] : $x[0] . '–' . $x[1]) . ' ' . $x[2], $runs));
  };
  $cpOpts = static function (string $key) use ($cpRows): array {
      $v = array_unique(array_filter(array_map(static fn($r) => (string)($r[$key] ?? ''), $cpRows), 'strlen'));
      sort($v);
      return $v;
  };
?>
<div class="modal fade" id="copyScheduleModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-scrollable">
    <form class="modal-content" method="post" data-copy-sched>
      <?php csrf_field(); ?>
      <input type="hidden" name="copy_schedule" value="1">
      <div class="modal-header">
        <h5 class="modal-title">Copy schedule to others</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="p-2 mb-3 border rounded bg-light small">
          <strong>This schedule:</strong> <?= htmlspecialchars($cpLine($workSchedule)) ?>
        </div>
        <div class="row g-2 mb-2">
          <div class="col-md-3"><input type="search" class="form-control form-control-sm" placeholder="Search name or code" data-cp-search></div>
          <?php foreach (['company' => 'All companies', 'dept' => 'All departments', 'loc' => 'All locations'] as $cpKey => $cpAll): ?>
            <div class="col-md-3">
              <select class="form-select form-select-sm" data-cp-filter="<?= $cpKey ?>">
                <option value=""><?= $cpAll ?></option>
                <?php foreach ($cpOpts($cpKey) as $cpV): ?><option value="<?= htmlspecialchars($cpV) ?>"><?= htmlspecialchars($cpV) ?></option><?php endforeach; ?>
              </select>
            </div>
          <?php endforeach; ?>
        </div>
        <div class="table-responsive border rounded" style="max-height: 50vh;">
          <table class="table table-sm table-hover align-middle mb-0">
            <thead class="table-light" style="position: sticky; top: 0;">
              <tr>
                <th style="width: 2rem;"><input type="checkbox" class="form-check-input" data-cp-all title="Select all shown" aria-label="Select all shown"></th>
                <th>Employee</th><th>Company</th><th>Department</th><th>Location</th><th>Schedule now</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($cpRows as $r): ?>
                <tr data-cp-row data-company="<?= htmlspecialchars((string)$r['company']) ?>" data-dept="<?= htmlspecialchars((string)$r['dept']) ?>" data-loc="<?= htmlspecialchars((string)$r['loc']) ?>" data-text="<?= htmlspecialchars(strtolower($r['full_name'] . ' ' . $r['employee_code'])) ?>">
                  <td><input type="checkbox" class="form-check-input" name="copy_to[]" value="<?= (int)$r['id'] ?>" id="cp<?= (int)$r['id'] ?>"></td>
                  <td><label for="cp<?= (int)$r['id'] ?>" class="fw-semibold mb-0"><?= htmlspecialchars((string)$r['full_name']) ?></label> <span class="text-muted small"><?= htmlspecialchars((string)$r['employee_code']) ?></span></td>
                  <td class="small"><?= htmlspecialchars((string)$r['company']) ?></td>
                  <td class="small"><?= htmlspecialchars((string)$r['dept']) ?></td>
                  <td class="small"><?= htmlspecialchars((string)$r['loc']) ?></td>
                  <td class="small text-muted"><?= htmlspecialchars($cpLine($cpNow[(int)$r['id']] ?? null)) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <div class="row g-2 mt-2 align-items-end">
          <div class="col-md-3">
            <label class="form-label small mb-1">Start date</label>
            <input type="date" name="copy_from" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" required>
          </div>
          <div class="col-md-9 small text-muted">Applies from this date; earlier dates keep each employee's old schedule.</div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" data-cp-submit disabled>Apply to 0 employees</button>
      </div>
    </form>
  </div>
</div>
<script>
(function () {
  // Copy schedule: filter the list, select all shown, count on the button.
  var form = document.querySelector('[data-copy-sched]');
  if (!form) return;
  var rows = Array.prototype.slice.call(form.querySelectorAll('[data-cp-row]'));
  var search = form.querySelector('[data-cp-search]'), all = form.querySelector('[data-cp-all]'), btn = form.querySelector('[data-cp-submit]');
  var filters = Array.prototype.slice.call(form.querySelectorAll('[data-cp-filter]'));
  function shown() { return rows.filter(function (r) { return !r.hidden; }); }
  function count() {
    var n = form.querySelectorAll('input[name="copy_to[]"]:checked').length;
    btn.textContent = 'Apply to ' + n + ' employee' + (n === 1 ? '' : 's');
    btn.disabled = n === 0;
    var s = shown();
    all.checked = s.length > 0 && s.every(function (r) { return r.querySelector('input').checked; });
  }
  function filter() {
    var q = search.value.trim().toLowerCase();
    rows.forEach(function (r) {
      r.hidden = (q !== '' && r.dataset.text.indexOf(q) === -1)
        || filters.some(function (f) { return f.value !== '' && r.dataset[f.dataset.cpFilter] !== f.value; });
    });
    count();
  }
  search.addEventListener('input', filter);
  filters.forEach(function (f) { f.addEventListener('change', filter); });
  all.addEventListener('change', function () { shown().forEach(function (r) { r.querySelector('input').checked = all.checked; }); count(); });
  form.addEventListener('change', function (e) { if (e.target.name === 'copy_to[]') count(); });
  form.addEventListener('submit', function (e) {
    var n = form.querySelectorAll('input[name="copy_to[]"]:checked').length;
    if (!n || !confirm('Apply this schedule to ' + n + ' employee' + (n === 1 ? '' : 's') + '?')) e.preventDefault();
  });
})();
</script>
<?php endif; ?>

</div>
<?php
$pageScripts = <<<'HR_EMP_VIEW_JS'
<script>
function newDoc() {
    document.getElementById('docModalTitle').innerText = 'Add Document';
    document.getElementById('doc_action').value = 'create';
    document.getElementById('doc_id').value = '';
    document.getElementById('doc_type').value = '';
    document.getElementById('doc_number').value = '';
    document.getElementById('issued_at').value = '';
    document.getElementById('expires_at').value = '';
    document.getElementById('expiry_na').checked = false;
    document.getElementById('notes').value = '';
    if (window.hrExpiryRuleSync) hrExpiryRuleSync();
}
function editDoc(d) {
    document.getElementById('docModalTitle').innerText = 'Edit Document';
    document.getElementById('doc_action').value = 'update';
    document.getElementById('doc_id').value = d.id;
    document.getElementById('doc_type').value = d.doc_type || '';
    document.getElementById('doc_number').value = d.doc_number || '';
    document.getElementById('issued_at').value = (d.issued_at && d.issued_at !== '0000-00-00') ? d.issued_at : '';
    document.getElementById('expires_at').value = (d.expires_at && d.expires_at !== '0000-00-00') ? d.expires_at : '';
    // A saved document with no date was N/A, so it opens ticked and saves as before.
    document.getElementById('expiry_na').checked = !document.getElementById('expires_at').value;
    document.getElementById('notes').value = d.notes || '';
    if (window.hrExpiryRuleSync) hrExpiryRuleSync();
}

function newEmergencyContact() {
    const form = document.querySelector('#emergencyContactModal form');
    if (form) form.reset();
}

function newNote() {
    const form = document.querySelector('#noteModal form');
    if (form) form.reset();
    const select = form.querySelector('select[name="note_type"]');
    if (select) select.value = 'general';
}

function newHistory() {
    const form = document.querySelector('#historyModal form');
    if (form) form.reset();
    const dateInput = form.querySelector('input[name="event_date"]');
    if (dateInput) dateInput.value = new Date().toISOString().split('T')[0];
}

// Debug logging function
window.debugEmployeeView = function(msg, data) {
    console.log('[Employee View Debug]', msg, data || '');
};

// Function to switch tabs from buttons
function changeOverviewDateRange(range) {
    const url = new URL(window.location);
    url.searchParams.set('overview_range', range);
    window.location.href = url.toString();
}

function switchToTab(tabId) {
    const trigger = document.querySelector(`[data-bs-target="#${tabId}"]`);
    if (trigger) {
        const tab = new bootstrap.Tab(trigger);
        tab.show();
        // Update URL hash
        window.location.hash = tabId;
    }
}

// Receipts list on a loan / deduction row: drawn over the page, so the scrolling table does not cut it off.
document.addEventListener('DOMContentLoaded', function () {
    if (!window.bootstrap) return;
    document.querySelectorAll('.pay-receipts-toggle').forEach(function (el) {
        new bootstrap.Dropdown(el, { popperConfig: { strategy: 'fixed' } });
    });
});

// Profile tabs: the bar shows the ticked tabs; More lists every tab, to open it
// or tick it onto the bar. A view choice kept in this browser (localStorage).
// Built from the tabs already on the page, so it never offers a tab the
// person's role does not have. Overview always stays on the bar.
document.addEventListener('DOMContentLoaded', function () {
    const KEY = 'hr.employeeView.barTabs';
    // Money tabs (Payslips to Deductions) are all on the bar by default.
    const DEFAULT_BAR = ['#tab-docs', '#tab-leave', '#tab-attendance', '#tab-schedule',
        '#tab-payslips', '#tab-cashadv', '#tab-bonus', '#tab-bills', '#tab-deduct'];
    const list = document.getElementById('empTabsMoreList');
    const moreBtn = document.getElementById('empTabsMoreBtn');
    const moreLabel = document.getElementById('empTabsMoreLabel');
    if (!list || !moreBtn) return;

    const load = () => {
        try {
            const v = JSON.parse(localStorage.getItem(KEY) || 'null');
            return Array.isArray(v) ? v : DEFAULT_BAR.slice();
        } catch (e) { return DEFAULT_BAR.slice(); }
    };
    const save = () => { try { localStorage.setItem(KEY, JSON.stringify(onBar)); } catch (e) {} };

    const buttons = Array.from(document.querySelectorAll('#empTabs [data-bs-target]'))
        .filter(b => b.getAttribute('data-bs-target') !== '#tab-overview');
    const rows = new Map();
    let onBar = load();

    // When the open tab is not on the bar, More turns gold and carries its name.
    const render = () => {
        const active = document.querySelector('#empTabs .nav-link.active');
        const activeTarget = active ? active.getAttribute('data-bs-target') : '';
        buttons.forEach(btn => {
            const t = btn.getAttribute('data-bs-target');
            btn.closest('.nav-item').hidden = !onBar.includes(t);
            const row = rows.get(t);
            row.box.checked = onBar.includes(t);
            row.el.classList.toggle('current', t === activeTarget);
        });
        const offBar = !!active && active.closest('.nav-item').hidden;
        moreBtn.classList.toggle('active', offBar);
        moreLabel.textContent = offBar ? active.textContent.trim() : 'More';
    };

    buttons.forEach(btn => {
        const t = btn.getAttribute('data-bs-target');
        const name = btn.textContent.trim();
        const el = document.createElement('div');
        el.className = 'tab-row';

        const box = document.createElement('input');
        box.type = 'checkbox';
        box.className = 'form-check-input';
        box.title = 'Keep on the bar';
        box.setAttribute('aria-label', 'Keep ' + name + ' on the bar');
        box.addEventListener('change', () => {
            onBar = box.checked ? onBar.concat(t) : onBar.filter(x => x !== t);
            save();
            render();
        });

        const open = document.createElement('button');
        open.type = 'button';
        open.className = 'tab-open';
        open.textContent = name;
        open.addEventListener('click', () => {
            switchToTab(t.slice(1));
            bootstrap.Dropdown.getOrCreateInstance(moreBtn).hide();
        });

        el.append(box, open);
        list.appendChild(el);
        rows.set(t, { el, box });
    });

    const setBar = (targets) => { onBar = targets; save(); render(); };
    document.getElementById('empTabsAll').addEventListener('click', () => setBar(buttons.map(b => b.getAttribute('data-bs-target'))));
    document.getElementById('empTabsReset').addEventListener('click', () => setBar(DEFAULT_BAR.slice()));
    document.getElementById('empTabs').addEventListener('shown.bs.tab', render);

    render();
});

// Avatar upload auto-submit with loading indicator
document.addEventListener('DOMContentLoaded', function() {
    const avatarFileInput = document.getElementById('avatarFileInput');
    const avatarUploadBtn = document.querySelector('.avatar-action-btn[onclick*="avatarFileInput"]');
    
    if (avatarFileInput && avatarUploadBtn) {
        avatarFileInput.addEventListener('change', function() {
            if (this.files && this.files.length > 0) {
                // Show loading state
                const originalHTML = avatarUploadBtn.innerHTML;
                avatarUploadBtn.innerHTML = '<span class="spinner-border spinner-border-sm" style="width:10px;height:10px;border-width:2px;"></span>';
                avatarUploadBtn.style.pointerEvents = 'none';
                avatarUploadBtn.style.opacity = '0.6';
                
                const form = document.getElementById('avatarUploadForm');
                if (form) {
                    form.submit();
                } else {
                    // Restore button if form not found
                    setTimeout(() => {
                        avatarUploadBtn.innerHTML = originalHTML;
                        avatarUploadBtn.style.pointerEvents = '';
                        avatarUploadBtn.style.opacity = '';
                    }, 2000);
                }
            }
        });
    }
});

// Simple, direct approach - no complex handlers needed
// The form will submit directly, and the link will navigate directly
// Just ensure the form submission works correctly
document.addEventListener('DOMContentLoaded', function() {
    console.log('[Employee View Debug] DOMContentLoaded fired');
    
    // Initialize Bootstrap tooltips
    const tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
    tooltipTriggerList.map(function (tooltipTriggerEl) {
        return new bootstrap.Tooltip(tooltipTriggerEl);
    });
    
    // Handle hash navigation for tabs
    const hash = window.location.hash;
    if (hash) {
        const trigger = document.querySelector(`[data-bs-target="${hash}"]`);
        if (trigger) {
            // Use setTimeout to ensure Bootstrap is ready
            setTimeout(() => {
                const tab = new bootstrap.Tab(trigger);
                tab.show();
                // Scroll to top of tab content if needed
                const targetEl = document.querySelector(hash);
                if (targetEl) {
                    targetEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
            }, 100);
        }
    }
});

// Policy Information Collapse Icon Toggle
document.addEventListener('DOMContentLoaded', function() {
    const policyCollapse = document.getElementById('policyDetailsCollapse');
    const policyIcon = document.getElementById('policyDetailsIcon');
    
    if (policyCollapse && policyIcon) {
        policyCollapse.addEventListener('show.bs.collapse', function() {
            policyIcon.classList.remove('bi-chevron-down');
            policyIcon.classList.add('bi-chevron-up');
        });
        
        policyCollapse.addEventListener('hide.bs.collapse', function() {
            policyIcon.classList.remove('bi-chevron-up');
            policyIcon.classList.add('bi-chevron-down');
        });
    }
});

// Loading indicators for forms
document.addEventListener('DOMContentLoaded', function() {
    // Leave request form
    const leaveForm = document.querySelector('#leaveModal form');
    if (leaveForm) {
        leaveForm.addEventListener('submit', function(e) {
            const submitBtn = document.getElementById('leaveSubmitBtn');
            if (submitBtn) {
                const spinner = submitBtn.querySelector('.spinner-border');
                const btnText = submitBtn.querySelector('.btn-text');
                if (spinner && btnText) {
                    spinner.classList.remove('d-none');
                    btnText.textContent = 'Submitting...';
                    submitBtn.disabled = true;
                }
            }
        });
    }
    
    // Cash advance request form
    const cashAdvanceForm = document.querySelector('#cashAdvanceRequestForm');
    if (cashAdvanceForm) {
        const amountInput = document.getElementById('requestedAmountInput');
        const maxAmount = amountInput ? parseFloat(amountInput.getAttribute('max')) : null;
        
        // Validate amount on input
        if (amountInput && maxAmount) {
            amountInput.addEventListener('input', function() {
                const value = parseFloat(this.value);
                if (value > maxAmount) {
                    this.setCustomValidity('Amount cannot exceed ' + maxAmount.toFixed(2) + ' AED');
                    this.classList.add('is-invalid');
                } else {
                    this.setCustomValidity('');
                    this.classList.remove('is-invalid');
                }
            });
        }
        
        cashAdvanceForm.addEventListener('submit', function(e) {
            const submitBtn = document.getElementById('cashAdvanceSubmitBtn');
            if (submitBtn) {
                const spinner = submitBtn.querySelector('.spinner-border');
                const btnText = submitBtn.querySelector('.btn-text');
                if (spinner && btnText) {
                    spinner.classList.remove('d-none');
                    btnText.textContent = 'Submitting...';
                    submitBtn.disabled = true;
                }
            }
        });
    }
});
</script>
HR_EMP_VIEW_JS;
$pageScripts .= hr_required_docs_expiry_field_js();
// Documents tab: click a thumbnail to preview the file (image or PDF) in a pop-up.
$pageScripts .= <<<'HR_DV_JS'
<script>
// The files shown together: the current files of the card, or the previous
// copies when one of those was clicked. The pop-up steps through them (1 of 2).
var dvSet = [], dvAt = 0;
function dvFilesFor(t) {
  var scope = t.closest('details.dv-prev') || t.closest('.dv-id');
  if (!scope) return [t];
  var rows = scope.matches('details') ? scope.querySelectorAll('.dv-file-name[data-dv-preview]')
                                      : scope.querySelectorAll('.dv-id-foot > .dv-files .dv-file-name[data-dv-preview]');
  return rows.length ? Array.prototype.slice.call(rows) : [t];
}
function dvShow(i) {
  dvAt = (i + dvSet.length) % dvSet.length;
  var t = dvSet[dvAt], url = t.getAttribute('data-dv-preview'), body = document.getElementById('dvPreviewBody');
  var name = t.classList.contains('dv-file-name') ? t.textContent.trim() : '';
  document.getElementById('dvPreviewTitle').textContent = (t.getAttribute('data-dv-title') || 'Document') + (name ? ' — ' + name : '');
  document.getElementById('dvPreviewOpen').href = url;
  document.getElementById('dvPreviewNav').classList.toggle('d-none', dvSet.length < 2);
  document.getElementById('dvPreviewCount').textContent = (dvAt + 1) + ' of ' + dvSet.length;
  body.innerHTML = '';
  if (t.getAttribute('data-dv-kind') === 'image') {
    var img = document.createElement('img');
    img.src = url; img.alt = ''; img.style.maxWidth = '100%'; img.style.maxHeight = '75vh';
    img.onerror = function () { if (img.parentNode === body) body.innerHTML = '<p class="text-muted py-5">The file could not be loaded here. Try "Open in new tab".</p>'; };
    body.appendChild(img);
  } else {
    var f = document.createElement('iframe');
    f.src = url; f.style.width = '100%'; f.style.height = '75vh'; f.style.border = '0';
    body.appendChild(f);
  }
}
function dvOpenPreview(t) {
  dvSet = dvFilesFor(t);
  var url = t.getAttribute('data-dv-preview'), start = 0;
  dvSet.forEach(function (r, i) { if (r === t) start = i; });
  if (dvSet[start] !== t) dvSet.forEach(function (r, i) { if (r.getAttribute('data-dv-preview') === url) start = i; });
  dvShow(start);
  bootstrap.Modal.getOrCreateInstance(document.getElementById('dvPreviewModal')).show();
}
document.addEventListener('click', function (e) {
  if (e.target.closest('#dvPreviewPrev')) { dvShow(dvAt - 1); return; }
  if (e.target.closest('#dvPreviewNext')) { dvShow(dvAt + 1); return; }
  var t = e.target.closest('[data-dv-preview]');
  if (t) dvOpenPreview(t);
});
document.addEventListener('keydown', function (e) {
  if (dvSet.length < 2 || !document.getElementById('dvPreviewModal').classList.contains('show')) return;
  if (e.key === 'ArrowLeft') dvShow(dvAt - 1);
  if (e.key === 'ArrowRight') dvShow(dvAt + 1);
});
// Double-click anywhere on a card (not on its buttons) opens the card's files.
document.addEventListener('dblclick', function (e) {
  var card = e.target.closest('.dv-id');
  if (!card || e.target.closest('a, button, form, [data-dv-preview], details')) return;
  var t = card.querySelector('[data-dv-preview]');
  if (t) { window.getSelection && window.getSelection().removeAllRanges(); dvOpenPreview(t); }
});
// Documents: Cards | List. The choice is remembered in this browser.
(function () {
  var KEY = 'hr.docsView';
  function show(view) {
    var cards = document.getElementById('dvCards'), list = document.getElementById('dvList');
    if (!cards || !list) return;
    var isList = view === 'list';
    cards.classList.toggle('d-none', isList);
    list.classList.toggle('d-none', !isList);
    document.querySelectorAll('[data-dv-view]').forEach(function (b) { b.classList.toggle('active', b.getAttribute('data-dv-view') === (isList ? 'list' : 'cards')); });
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-dv-view]');
    if (!b) return;
    var view = b.getAttribute('data-dv-view');
    try { localStorage.setItem(KEY, view); } catch (err) {}
    show(view);
  });
  document.addEventListener('DOMContentLoaded', function () {
    var saved = null;
    try { saved = localStorage.getItem(KEY); } catch (err) {}
    show(saved === 'list' ? 'list' : 'cards');
  });
})();
</script>
HR_DV_JS;
require_once __DIR__ . '/includes/hr_layout_footer.php';

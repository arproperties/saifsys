<?php
/** Saves a booking's "Latest status" note (booking page, Overview). ARS office or operations team; CSRF checked. */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/includes/ars_helpers.php';
require_once __DIR__ . '/includes/ars_permissions.php';
require_once __DIR__ . '/includes/ars_booking_status.php';
require_once __DIR__ . '/includes/ars_booking_status_files.php';

header('Content-Type: application/json');
$arsCompanyId = arsPageAuth($conn);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'POST only']);
    exit;
}
ars_ajax_csrf_verify();
if (!ars_user_has_core($conn) && !ars_user_has_ops($conn)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'You cannot change this.']);
    exit;
}
try {
    $bookingId = (int)($_POST['booking_id'] ?? 0);
    $action = (string)($_POST['action'] ?? 'save');
    $text = (string)($_POST['status_text'] ?? '');
    $name = (string)($_SESSION['username'] ?? ($_SESSION['user']['name'] ?? 'Staff'));
    if ($action === 'choice') {
        ars_booking_choice_save($conn, $arsCompanyId, $bookingId, (string)($_POST['choice'] ?? ''), current_user_id(), $name);
        echo json_encode(['success' => true, 'choice' => (string)($_POST['choice'] ?? '')]);
        exit;
    }
    if ($action === 'vac_add' || $action === 'vac_remove') {
        require_once __DIR__ . '/includes/ars_calendar_info.php';
        ars_vacancy_pin_change($conn, $arsCompanyId, $bookingId, $action === 'vac_add' ? 'add' : 'remove', (int)current_user_id(), date('Y-m-d'));
        echo json_encode(['success' => true]);
        exit;
    }
    if ($action === 'early_calc') {
        // Read only: what an early check-out on a given day would leave unpaid for the unused nights.
        require_once __DIR__ . '/includes/ars_early_unused.php';
        $st = $conn->prepare('SELECT * FROM ars_bookings WHERE id = ? AND company_id = ?');
        $st->execute([$bookingId, $arsCompanyId]);
        $bk = $st->fetch(PDO::FETCH_ASSOC);
        if (!$bk) {
            throw new RuntimeException('Booking not found.');
        }
        $day = trim((string)($_POST['date'] ?? ''));
        $dt = DateTime::createFromFormat('Y-m-d', $day);
        if (!$dt || $dt->format('Y-m-d') !== $day) {
            throw new RuntimeException('Pick a valid date.');
        }
        $in = substr((string)$bk['check_in'], 0, 10);
        $out = substr((string)$bk['check_out'], 0, 10);
        if ($day <= $in || $day >= $out) {
            throw new RuntimeException('Pick a day after check-in (' . $in . ') and before the planned check-out (' . $out . ').');
        }
        $bk['is_early_checkout'] = 1;
        $bk['actual_check_out'] = $day;
        $r = ars_early_unused($conn, $arsCompanyId, $bk);
        $parts = [];
        foreach ($r['parts'] as $p) {
            $parts[] = ['number' => $p['document_number'], 'from' => $p['from'], 'to' => $p['to'],
                'unused_nights' => $p['unused_nights'], 'amount' => $p['amount']];
        }
        echo json_encode(['success' => true, 'date' => $day,
            'nights_stayed' => ars_early_unused_days($in, $day), 'nights_unused' => ars_early_unused_days($day, $out),
            'amount' => $r['amount'], 'parts' => $parts, 'decision' => $r['decision'], 'decided_amount' => $r['decided_amount']]);
        exit;
    }
    if ($action === 'leaving_on') {
        ars_leaving_on_save($conn, $arsCompanyId, $bookingId, (string)($_POST['leaving_on'] ?? ''), current_user_id(), $name);
        $d = ars_leaving_on_get($conn, $arsCompanyId, $bookingId);
        echo json_encode(['success' => true, 'leaving_on' => $d, 'label' => $d !== '' ? date('d M Y', strtotime($d)) : '']);
        exit;
    }
    if ($action === 'contract_status') {
        ars_contract_status_save($conn, $arsCompanyId, $bookingId, (string)($_POST['contract_status'] ?? ''), current_user_id(), $name);
        $c = ars_contract_status_get($conn, $arsCompanyId, $bookingId);
        echo json_encode(['success' => true, 'status' => $c['status'], 'by' => $c['by'], 'at' => $c['at'] !== '' ? date('j M Y, H:i', strtotime($c['at'])) : '']);
        exit;
    }
    if ($action === 'stay_type') {
        $type = (string)($_POST['stay_type'] ?? '');
        ars_booking_staytype_save($conn, $arsCompanyId, $bookingId, $type, current_user_id(), $name);
        echo json_encode(['success' => true, 'stay_type' => $type]);
        exit;
    }
    if ($action === 'upload') {
        $f = ars_bsf_upload($conn, $arsCompanyId, $bookingId, $_FILES['file'] ?? [], current_user_id());
        echo json_encode(['success' => true, 'file' => $f]);
        exit;
    }
    if ($action === 'delete_file') {
        ars_bsf_delete($conn, $arsCompanyId, (int)($_POST['file_id'] ?? 0));
        echo json_encode(['success' => true]);
        exit;
    }
    ars_booking_status_save($conn, $arsCompanyId, $bookingId, $text, current_user_id(), $name);
    $now = ars_booking_status_get($conn, $arsCompanyId, $bookingId);
    echo json_encode(['success' => true, 'text' => $now['text'] ?? '', 'by' => $now['by'] ?? '', 'at' => $now ? date('j M Y, H:i', strtotime($now['at'])) : '']);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

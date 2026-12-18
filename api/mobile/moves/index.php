<?php
/**
 * Moves API (staff app) — front controller.
 * Same envelope as the other staff APIs: {"ok":true,"data":…} / {"ok":false,"error":…}.
 *
 *   GET    start                                  move-ins and move-outs around today
 *   GET    units                                  short-term units for the New booking form
 *   POST   bookings                               creates a booking (Pending) from the form fields
 *   GET    moves/{booking}/{in|out}               one move: checklist, photos, videos (opened on first call)
 *   POST   moves/{booking}/{type}/items/{id}      {done, remarks}
 *   POST   moves/{booking}/{type}/notes           {notes}
 *   POST   moves/{booking}/{type}/photos          form: photos[]
 *   GET|POST guests/{id}  (ID details), POST guests/{id}/documents (ID photos, docs[]), DELETE guests/{id}/documents/{id}
 *   DELETE moves/{booking}/{type}/photos/{id}
 *   POST   moves/{booking}/{type}/videos/init     {name, size}
 *   POST   moves/{booking}/{type}/videos/chunk    form: token, offset, chunk
 *   POST   moves/{booking}/{type}/videos/finish   {token}
 *   POST   moves/{booking}/{type}/videos/cancel   {token}
 *   DELETE moves/{booking}/{type}/videos/{id}
 *   POST   moves/{booking}/{type}/submit          closes the inspection (required items ticked)
 *   GET    photos/{id}  |  GET videos/{id}        the file
 */

declare(strict_types=1);

require_once __DIR__ . '/moves_api.php';
require_once dirname(__DIR__, 3) . '/modules/ars/includes/ars_activity.php';

moves_api_boot($conn);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$route = moves_api_parse_route();

if ($route === 'health' && $method === 'GET') {
    customer_api_send_ok(['version' => 'moves-v1']);
}

$staff = moves_api_current_staff($conn);
$cid = $staff['company_id'];
$uid = $staff['user_id'];
if (function_exists('usage_track_identify')) {
    usage_track_identify('moves', $route, $uid);
}

/** A result of the ars_move_inspection_* functions: its error, or the given data. */
$answer = static function (array $res, array $data = []): void {
    if (empty($res['success'])) {
        customer_api_send_error('refused', (string)($res['error'] ?? 'That did not work.'), 422);
    }
    customer_api_send_ok($data);
};

/** Send a stored photo or video file. */
$sendFile = static function (array $res): void {
    if (empty($res['success'])) {
        customer_api_send_error('not_found', 'That file is not there any more.', 404);
    }
    header_remove('Content-Type');
    header('Content-Type: ' . $res['mime']);
    header('Content-Disposition: inline; filename="' . str_replace('"', '', (string)$res['filename']) . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header('Content-Length: ' . (string)filesize((string)$res['path']));
    readfile((string)$res['path']);
    exit;
};

try {
    if ($route === 'start' && $method === 'GET') {
        customer_api_send_ok(['moves' => asm_list($conn, $cid), 'staff' => ['id' => $uid, 'name' => $staff['name']], 'can_confirm' => moves_api_can_confirm($conn, $uid)]);
    }
    if ($route === 'pick-out' && $method === 'GET') {
        customer_api_send_ok(['guests' => asm_pick_out($conn, $cid)]);
    }
    if ($route === 'units' && $method === 'GET') {
        customer_api_send_ok(['units' => asm_units($conn, $cid)]);
    }
    if ($route === 'bookings' && $method === 'POST') {
        $res = asm_form_create($conn, $cid, moves_api_body(), $uid, getArsSettings($conn, $cid));
        if (!$res['ok']) {
            customer_api_send_error('refused', $res['error'], 422);
        }
        customer_api_send_ok(['booking_id' => $res['booking_id'], 'booking_number' => $res['booking_number'], 'total' => $res['total'], 'guest_id' => $res['guest_id'],
            'can_confirm' => moves_api_can_confirm($conn, $uid)]);
    }
    if ($method === 'POST' && preg_match('#^bookings/(\d+)/confirm$#', $route, $mc)) {
        if (!moves_api_can_confirm($conn, $uid)) {
            customer_api_send_error('forbidden', 'You are not allowed to confirm bookings. Ask the office.', 403);
        }
        require_once dirname(__DIR__, 3) . '/modules/ars/includes/ars_confirm_booking.php';
        require_once dirname(__DIR__, 3) . '/includes/AuditService.php';
        try {
            $done = ars_confirm_booking($conn, $cid, (int)$mc[1], $uid);
        } catch (RuntimeException $e) {
            customer_api_send_error('refused', $e->getMessage(), 422);
        }
        try {
            AuditService::logEvent([
                'action' => 'status_change', 'module' => 'ars', 'company_id' => $cid, 'object_type' => 'ars_bookings',
                'object_id' => (string)(int)$mc[1], 'object_ref' => (string)($done['booking']['booking_number'] ?? ''),
                'summary' => 'Confirmed booking ' . ($done['booking']['booking_number'] ?? '') . ' (staff app, ' . $staff['name'] . ')',
                'user_id' => $uid, 'source' => 'user', 'success' => true,
            ]);
        } catch (Throwable $ignored) {
        }
        customer_api_send_ok(['confirmed' => true, 'booking_number' => (string)($done['booking']['booking_number'] ?? '')]);
    }
    if (preg_match('#^guests/(\d+)(?:/(.*))?$#', $route, $mg)) {
        $guestId = (int)$mg[1];
        $grest = $mg[2] ?? '';
        $gst = $conn->prepare('SELECT COUNT(*) FROM ars_guests WHERE id = ? AND company_id = ?');
        $gst->execute([$guestId, $cid]);
        if (!(int)$gst->fetchColumn()) {
            customer_api_send_error('not_found', 'That guest is not there any more.', 404);
        }
        $logId = static function (string $text) use ($conn, $cid, $guestId, $uid): void {
            try {
                ars_activity_log_guest_change($conn, $cid, $guestId, $text, $uid);
            } catch (Throwable $ignored) {
            }
        };
        if ($grest === '' && $method === 'GET') {
            customer_api_send_ok(['guest_doc' => asm_guest_id($conn, $cid, $guestId)]);
        }
        if ($grest === '' && $method === 'POST') {
            $res = asm_guest_id_save($conn, $cid, $guestId, moves_api_body());
            if (!$res['ok']) {
                customer_api_send_error('refused', $res['error'], 422);
            }
            $logId('Guest ID details saved (staff app, ' . $staff['name'] . ').');
            customer_api_send_ok(['guest_doc' => asm_guest_id($conn, $cid, $guestId)]);
        }
        if ($grest === 'documents' && $method === 'POST') {
            $files = $_FILES['docs'] ?? null;
            $count = is_array($files['name'] ?? null) ? count($files['name']) : 0;
            if ($count === 0) {
                customer_api_send_error('refused', 'No photo came through.', 422);
            }
            $cat = (string)($_POST['doc_category'] ?? 'other');
            $saved = 0;
            $errors = [];
            for ($i = 0; $i < $count; $i++) {
                $one = ['name' => $files['name'][$i], 'type' => $files['type'][$i], 'tmp_name' => $files['tmp_name'][$i],
                    'error' => $files['error'][$i], 'size' => $files['size'][$i]];
                $ext = strtolower(pathinfo((string)$one['name'], PATHINFO_EXTENSION));
                if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'pdf'], true)) {
                    $errors[] = 'An ID must be a photo or a PDF.';
                    continue;
                }
                $up = ars_guest_attachment_upload($conn, $cid, $guestId, $one, $uid, $cat, null, null);
                if (!empty($up['success'])) {
                    $saved++;
                } else {
                    $errors[] = (string)$up['error'];
                }
            }
            if ($saved === 0) {
                customer_api_send_error('refused', $errors[0] ?? 'The photo could not be saved.', 422);
            }
            $logId($saved . ' guest ID photo(s) uploaded (staff app, ' . $staff['name'] . ').');
            customer_api_send_ok(['saved' => $saved, 'guest_doc' => asm_guest_id($conn, $cid, $guestId)]);
        }
        if ($method === 'DELETE' && preg_match('#^documents/(\d+)$#', $grest, $md)) {
            $res = ars_guest_attachment_delete($conn, $cid, $guestId, (int)$md[1]);
            if (empty($res['success'])) {
                customer_api_send_error('refused', (string)($res['error'] ?? 'Could not delete.'), 422);
            }
            $logId('Guest ID photo deleted (staff app, ' . $staff['name'] . ').');
            customer_api_send_ok(['guest_doc' => asm_guest_id($conn, $cid, $guestId)]);
        }
    }

    if ($method === 'GET' && preg_match('#^photos/(\d+)$#', $route, $m)) {
        $sendFile(ars_move_inspection_photo_resolve($conn, $cid, (int)$m[1]));
    }
    if ($method === 'GET' && preg_match('#^videos/(\d+)$#', $route, $m)) {
        $sendFile(ars_move_inspection_video_resolve($conn, $cid, (int)$m[1]));
    }

    if (preg_match('#^moves/(\d+)/(in|out)(?:/(.*))?$#', $route, $m)) {
        $bookingId = (int)$m[1];
        $type = $m[2];
        $rest = $m[3] ?? '';

        if ($rest === '' && $method === 'GET') {
            $detail = asm_detail($conn, $cid, $bookingId, $type, $uid);
            if ($detail === null) {
                customer_api_send_error('not_found', 'That booking is not there any more.', 404);
            }
            customer_api_send_ok($detail);
        }

        $insp = asm_inspection($conn, $cid, $bookingId, $type);
        if ($insp === null) {
            customer_api_send_error('not_found', 'Open the move first.', 404);
        }
        $inspId = (int)$insp['id'];
        $body = $method === 'POST' ? moves_api_body() : [];
        $progress = static fn(): array => ['progress' => ars_move_inspection_progress($conn, $inspId)];

        if ($method === 'POST' && preg_match('#^items/(\d+)$#', $rest, $mi)) {
            $res = ars_move_inspection_save_item($conn, $insp, (int)$mi[1], !empty($body['done']), (string)($body['remarks'] ?? ''), $uid);
            $answer($res, $progress());
        }
        if ($method === 'POST' && $rest === 'notes') {
            if ($insp['status'] === 'completed') {
                customer_api_send_error('refused', 'This move is already submitted.', 422);
            }
            $notes = mb_substr(trim((string)($body['notes'] ?? '')), 0, 5000);
            $conn->prepare("UPDATE ars_move_inspections SET notes = ?, updated_at = NOW() WHERE id = ?")
                ->execute([$notes !== '' ? $notes : null, $inspId]);
            customer_api_send_ok(['saved' => true]);
        }
        if ($method === 'POST' && $rest === 'photos') {
            if ($insp['status'] === 'completed') {
                customer_api_send_error('refused', 'This move is already submitted.', 422);
            }
            $files = $_FILES['photos'] ?? null;
            $count = is_array($files['name'] ?? null) ? count($files['name']) : 0;
            if ($count === 0) {
                customer_api_send_error('refused', 'No photo came through.', 422);
            }
            $saved = 0;
            $errors = [];
            for ($i = 0; $i < $count; $i++) {
                $res = ars_move_inspection_photo_upload($conn, $insp, [
                    'name' => $files['name'][$i], 'tmp_name' => $files['tmp_name'][$i],
                    'error' => $files['error'][$i], 'size' => $files['size'][$i],
                ], '', $uid);
                $res['success'] ? $saved++ : $errors[] = $files['name'][$i] . ': ' . $res['error'];
            }
            if ($saved > 0) {
                ars_move_inspection_sync_photo_items($conn, $inspId, $uid);
            }
            if ($saved === 0) {
                customer_api_send_error('refused', implode(' ', $errors), 422);
            }
            customer_api_send_ok(['saved' => $saved, 'errors' => $errors]);
        }
        if ($method === 'DELETE' && preg_match('#^photos/(\d+)$#', $rest, $mp)) {
            $answer(ars_move_inspection_photo_delete($conn, $insp, (int)$mp[1]));
        }
        if ($method === 'DELETE' && preg_match('#^videos/(\d+)$#', $rest, $mv)) {
            $answer(ars_move_inspection_video_delete($conn, $insp, (int)$mv[1]));
        }
        if ($method === 'POST' && $rest === 'videos/init') {
            $res = ars_move_inspection_video_init($conn, $insp, (string)($body['name'] ?? ''), (int)($body['size'] ?? 0), '', $uid);
            $answer($res, $res);
        }
        if ($method === 'POST' && $rest === 'videos/chunk') {
            $res = ars_move_inspection_video_chunk($insp, (string)($_POST['token'] ?? ''), (int)($_POST['offset'] ?? -1), $_FILES['chunk'] ?? [], $uid);
            $answer($res, $res);
        }
        if ($method === 'POST' && $rest === 'videos/finish') {
            $res = ars_move_inspection_video_finish($conn, $insp, (string)($body['token'] ?? ''), $uid);
            if (!empty($res['success'])) {
                ars_move_inspection_sync_photo_items($conn, $inspId, $uid);
            }
            $answer($res, $res);
        }
        if ($method === 'POST' && $rest === 'videos/cancel') {
            $token = (string)($body['token'] ?? '');
            if (ars_move_inspection_video_session($insp, $token, $uid)[0]) {
                ars_move_inspection_video_discard($token);
            }
            customer_api_send_ok(['cancelled' => true]);
        }
        if ($method === 'POST' && $rest === 'checkout' && $type === 'out') {
            $res = asm_out_finish($conn, $cid, $bookingId, $uid, (string)$staff['name'], $body);
            if (!$res['ok']) {
                customer_api_send_error('refused', $res['error'], 422);
            }
            customer_api_send_ok(['checked_out' => true, 'early' => !empty($res['result']['is_early_checkout']), 'actual' => $res['result']['actual_check_out'] ?? null]);
        }
        if ($method === 'POST' && $rest === 'checkin' && $type === 'in') {
            $res = asm_in_finish($conn, $cid, $bookingId, $uid, (string)$staff['name'], $body);
            if (!$res['ok']) {
                customer_api_send_error('refused', $res['error'], 422);
            }
            customer_api_send_ok(['checked_in' => true]);
        }
        if ($method === 'POST' && $rest === 'submit') {
            $already = $insp['status'] === 'completed';
            $res = ars_move_inspection_complete($conn, $insp, $uid);
            if (!empty($res['success']) && !$already) {
                $booking = asm_booking($conn, $cid, $bookingId);
                $p = ars_move_inspection_progress($conn, $inspId);
                ars_booking_activity_log($conn, [
                    'company_id' => $cid,
                    'booking_id' => $bookingId,
                    'booking_number' => $booking['booking_number'] ?? null,
                    'event_category' => 'operational',
                    'event_type' => $type === 'out' ? 'move_out_inspection' : 'move_in_inspection',
                    'title' => ars_move_inspection_type_label($type) . ' inspection completed (staff app)',
                    'description' => $staff['name'] . ': ' . $p['done'] . ' of ' . $p['total'] . ' checklist items ticked.',
                    'related_entity_type' => 'ars_move_inspection',
                    'related_entity_id' => $inspId,
                    'created_by' => $uid,
                ]);
            }
            $answer($res, ['submitted' => true]);
        }
    }
} catch (Throwable $e) {
    error_log('moves api ' . $method . ' ' . $route . ': ' . $e->getMessage());
    customer_api_send_error('server', 'Please try again in a moment.', 500);
}

customer_api_send_error('not_found', 'Not found', 404);

<?php
/**
 * Confirm a pending ARS booking: re-check availability, post the revenue journal, set the status to confirmed,
 * engage the financial lock, queue the guest notifications and log the activity. Used by the website's
 * ajax_booking_actions.php (action "confirm") and the staff app. Throws RuntimeException with the message to show.
 *
 * @return array{journal:?array,booking:array}
 */
require_once __DIR__ . '/ars_helpers.php';
require_once __DIR__ . '/ars_availability.php';
require_once __DIR__ . '/ars_guest_notifications.php';
require_once __DIR__ . '/ars_financial_lock.php';
require_once __DIR__ . '/ars_activity.php';

if (!function_exists('ars_confirm_booking')) {
function ars_confirm_booking(PDO $conn, int $companyId, int $bookingId, ?int $userId): array
{
    $stmt = $conn->prepare("SELECT * FROM ars_bookings WHERE id = ? AND company_id = ?");
    $stmt->execute([$bookingId, $companyId]);
    $booking = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$booking) {
        throw new RuntimeException('Booking not found');
    }
    if ($booking['status'] !== 'pending') {
        throw new RuntimeException('Only pending bookings can be confirmed.');
    }

    $conn->beginTransaction();
    try {
        $lockStmt = $conn->prepare("SELECT * FROM ars_bookings WHERE id = ? AND company_id = ? FOR UPDATE");
        $lockStmt->execute([$bookingId, $companyId]);
        $booking = $lockStmt->fetch(PDO::FETCH_ASSOC) ?: $booking;
        if ($booking['status'] !== 'pending') {
            throw new RuntimeException('Only pending bookings can be confirmed.');
        }

        $conn->prepare("SELECT id FROM re_units WHERE id = ? FOR UPDATE")->execute([(int)$booking['unit_id']]);
        $avail = ars_check_availability(
            $conn,
            (int)$booking['unit_id'],
            (string)$booking['check_in'],
            (string)$booking['check_out'],
            $bookingId
        );
        if (empty($avail['available'])) {
            $labels = array_map(static fn($c) => $c['label'] ?? 'conflict', $avail['conflicts'] ?? []);
            throw new RuntimeException('Unit not available: ' . implode(', ', $labels));
        }

        // Idempotent: if revenue journal already exists, reuse it (do not double-post).
        $journalResult = null;
        if (!empty($booking['journal_id'])) {
            $journalResult = [
                'success' => true,
                'journal_id' => (int) $booking['journal_id'],
                'reused' => true,
                'error' => null,
            ];
        } else {
            require_once __DIR__ . '/ars_accounting.php';
            $journalResult = ars_post_booking_revenue($conn, $booking, $userId);
            if (empty($journalResult['success'])) {
                throw new RuntimeException('Accounting post failed: ' . ($journalResult['error'] ?? 'Unknown error'));
            }
        }

        $conn->prepare("UPDATE ars_bookings SET status = 'confirmed', expires_at = NULL, updated_at = NOW() WHERE id = ? AND company_id = ?")
             ->execute([$bookingId, $companyId]);

        $freshStmt = $conn->prepare("SELECT * FROM ars_bookings WHERE id = ? AND company_id = ?");
        $freshStmt->execute([$bookingId, $companyId]);
        $booking = $freshStmt->fetch(PDO::FETCH_ASSOC) ?: $booking;

        ars_booking_engage_financial_lock(
            $conn,
            $booking,
            'Revenue journal posted on confirm',
            $userId,
            'invoice_created'
        );

        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        throw $e;
    }

    ars_guest_notification_create($conn, [
        'company_id' => $companyId,
        'guest_id' => (int)$booking['guest_id'],
        'booking_id' => $bookingId,
        'event_type' => 'booking_confirmed',
        'title' => 'Booking confirmed',
        'message' => 'Your booking ' . (string)($booking['booking_number'] ?? ('#' . $bookingId)) . ' has been confirmed.',
        'cta_route' => '/guest/bookings/' . $bookingId,
    ]);
    ars_guest_notification_create($conn, [
        'company_id' => $companyId,
        'guest_id' => (int)$booking['guest_id'],
        'booking_id' => $bookingId,
        'event_type' => 'document_available',
        'title' => 'Booking document available',
        'message' => 'Your booking confirmation document is now available.',
        'cta_route' => '/guest/bookings/' . $bookingId,
        'meta' => ['entity_type' => 'document', 'entity_id' => $bookingId],
    ]);
    ars_guest_notifications_schedule_booking_reminders($conn, array_merge($booking, ['id' => $bookingId, 'company_id' => $companyId]));
    ars_booking_activity_log($conn, [
        'company_id' => $companyId,
        'booking_id' => $bookingId,
        'booking_number' => $booking['booking_number'] ?? null,
        'event_category' => 'operational',
        'event_type' => 'booking_confirmed',
        'title' => 'Booking confirmed',
        'related_journal_id' => $journalResult['journal_id'] ?? null,
        'status' => 'confirmed',
        'created_by' => $userId,
    ]);
    return ['journal' => $journalResult, 'booking' => $booking];
}
}

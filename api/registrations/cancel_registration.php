
<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/ticket_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Only POST requests are allowed.', null, 405);
}

$user = authorizeRoles(['student']);

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    sendResponse(false, 'Invalid JSON request.', null, 400);
}

$eventId = filter_var(
    $input['event_id'] ?? null,
    FILTER_VALIDATE_INT
);

if (!$eventId || $eventId < 1) {
    sendResponse(false, 'A valid event ID is required.', null, 400);
}

try {
    $pdo->beginTransaction();

    // Lock the event to prevent conflicting seat updates.
    $eventStmt = $pdo->prepare(
        "SELECT event_id, title, start_time
         FROM events
         WHERE event_id = ?
         FOR UPDATE"
    );

    $eventStmt->execute([$eventId]);
    $event = $eventStmt->fetch();

    if (!$event) {
        $pdo->rollBack();
        sendResponse(false, 'Event not found.', null, 404);
    }

    if (strtotime($event['start_time']) <= time()) {
        $pdo->rollBack();
        sendResponse(false, 'Registration cannot be cancelled after the event starts.', null, 400);
    }

    $registrationStmt = $pdo->prepare(
        "SELECT registration_id, status
         FROM registrations
         WHERE event_id = ? AND user_id = ?
         FOR UPDATE"
    );

    $registrationStmt->execute([$eventId, $user->user_id]);
    $registration = $registrationStmt->fetch();

    $waitlistStmt = $pdo->prepare(
        "SELECT waitlist_id, status
         FROM waitlist
         WHERE event_id = ? AND user_id = ?
         FOR UPDATE"
    );

    $waitlistStmt->execute([$eventId, $user->user_id]);
    $waitlist = $waitlistStmt->fetch();

    if ($registration && $registration['status'] === 'registered') {

        // Cancel the confirmed registration.
        $cancelStmt = $pdo->prepare(
            "UPDATE registrations
             SET status = 'cancelled'
             WHERE registration_id = ?"
        );

        $cancelStmt->execute([$registration['registration_id']]);

        // Revoke the active ticket for this cancelled registration
        TicketHelper::revokeTicketForRegistration(
            $pdo,
            (int) $registration['registration_id'],
            'cancelled_by_user'
        );

        // Phase 2: Create a time-limited seat offer for the next eligible waiting student
        require_once __DIR__ . '/../../utils/waitlist_helper.php';
        $offerResult = WaitlistHelper::offerSeatToNextStudent($pdo, (int) $eventId);

        $pdo->commit();

        sendResponse(
            true,
            'Registration cancelled successfully.',
            [
                'event_id' => (int) $eventId,
                'event_title' => $event['title'],
                'registration_status' => 'cancelled',
                'offered_student_id' => $offerResult ? $offerResult['user_id'] : null,
                'offer_expires_at' => $offerResult ? $offerResult['expires_at'] : null,
            ]
        );

    } elseif ($waitlist && $waitlist['status'] === 'waiting') {

        // Cancel a waitlist entry.
        $cancelWaitlist = $pdo->prepare(
            "UPDATE waitlist
             SET status = 'cancelled'
             WHERE waitlist_id = ?"
        );

        $cancelWaitlist->execute([$waitlist['waitlist_id']]);

        $pdo->commit();

        sendResponse(
            true,
            'Your waitlist entry has been cancelled.',
            [
                'event_id' => (int) $eventId,
                'waitlist_status' => 'cancelled'
            ]
        );

    } else {
        $pdo->rollBack();
        sendResponse(
            false,
            'No active registration or waitlist entry was found.',
            null,
            404
        );
    }

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Registration cancellation error: ' . $e->getMessage());
    sendResponse(false, 'Unable to cancel registration.', null, 500);
}

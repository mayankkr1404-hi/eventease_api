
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

    // Lock the event while processing registrations.
    $eventStmt = $pdo->prepare(
        "SELECT event_id, title, capacity, status,
                registration_deadline, start_time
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

    if ($event['status'] !== 'published') {
        $pdo->rollBack();
        sendResponse(false, 'This event is not open for registration.', null, 400);
    }

    if (strtotime($event['registration_deadline']) <= time()) {
        $pdo->rollBack();
        sendResponse(false, 'The registration deadline has passed.', null, 400);
    }

    if (strtotime($event['start_time']) <= time()) {
        $pdo->rollBack();
        sendResponse(false, 'Registration for this event is closed.', null, 400);
    }

    // Check previous registration.
    $registrationStmt = $pdo->prepare(
        "SELECT registration_id, status
         FROM registrations
         WHERE event_id = ? AND user_id = ?
         FOR UPDATE"
    );

    $registrationStmt->execute([$eventId, $user->user_id]);
    $registration = $registrationStmt->fetch();

    if ($registration && $registration['status'] === 'registered') {
        $pdo->rollBack();
        sendResponse(false, 'You are already registered for this event.', null, 409);
    }

    // Check previous waitlist entry.
    $waitlistStmt = $pdo->prepare(
        "SELECT waitlist_id, status
         FROM waitlist
         WHERE event_id = ? AND user_id = ?
         FOR UPDATE"
    );

    $waitlistStmt->execute([$eventId, $user->user_id]);
    $waitlist = $waitlistStmt->fetch();

    if ($waitlist && $waitlist['status'] === 'waiting') {
        $pdo->rollBack();
        sendResponse(false, 'You are already on the waitlist.', null, 409);
    }

    if ($waitlist && $waitlist['status'] === 'promoted') {
        $pdo->rollBack();
        sendResponse(false, 'You have already been promoted from the waitlist.', null, 409);
    }

    // Count currently active registrations.
    $countStmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM registrations
         WHERE event_id = ? AND status = 'registered'"
    );

    $countStmt->execute([$eventId]);
    $registeredCount = (int) $countStmt->fetchColumn();

    if ($registeredCount < (int) $event['capacity']) {

        // A seat is available.
        $regId = null;
        if ($registration) {
            $insertStmt = $pdo->prepare(
                "UPDATE registrations
                 SET status = 'registered', registered_at = NOW()
                 WHERE registration_id = ?"
            );

            $insertStmt->execute([$registration['registration_id']]);
            $regId = (int) $registration['registration_id'];
        } else {
            $insertStmt = $pdo->prepare(
                "INSERT INTO registrations (event_id, user_id, status)
                 VALUES (?, ?, 'registered')"
            );

            $insertStmt->execute([$eventId, $user->user_id]);
            $regId = (int) $pdo->lastInsertId();
        }

        // Record that a previously waitlisted student was promoted.
        if ($waitlist && $waitlist['status'] === 'cancelled') {
            $promoteStmt = $pdo->prepare(
                "UPDATE waitlist
                 SET status = 'promoted'
                 WHERE waitlist_id = ?"
            );

            $promoteStmt->execute([$waitlist['waitlist_id']]);
        }

        // Issue dedicated QR ticket
        $ticket = TicketHelper::issueTicketForRegistration(
            $pdo,
            $regId,
            (int) $eventId,
            (int) $user->user_id,
            $event['end_time'] ?? null
        );

        $pdo->commit();

        sendResponse(
            true,
            'You have successfully registered for the event!',
            [
                'event_id' => (int) $eventId,
                'event_title' => $event['title'],
                'registration_status' => 'registered',
                'ticket_number' => $ticket['ticket_number'],
                'ticket_code' => $ticket['ticket_code'],
                'qr_token' => $ticket['qr_token'],
                'ticket_status' => $ticket['status']
            ],
            201
        );

    } else {

        // Event is full. Calculate the next waitlist position.
        $positionStmt = $pdo->prepare(
            "SELECT COALESCE(MAX(queue_position), 0) + 1
             FROM waitlist
             WHERE event_id = ? AND status = 'waiting'"
        );

        $positionStmt->execute([$eventId]);
        $queuePosition = (int) $positionStmt->fetchColumn();

        if ($waitlist) {
            $insertStmt = $pdo->prepare(
                "UPDATE waitlist
                 SET status = 'waiting',
                     queue_position = ?,
                     joined_at = NOW()
                 WHERE waitlist_id = ?"
            );

            $insertStmt->execute([
                $queuePosition,
                $waitlist['waitlist_id']
            ]);
        } else {
            $insertStmt = $pdo->prepare(
                "INSERT INTO waitlist
                 (event_id, user_id, queue_position, status)
                 VALUES (?, ?, ?, 'waiting')"
            );

            $insertStmt->execute([
                $eventId,
                $user->user_id,
                $queuePosition
            ]);
        }

        $pdo->commit();

        sendResponse(
            true,
            'Event is full. You have been added to the waitlist.',
            [
                'event_id' => (int) $eventId,
                'event_title' => $event['title'],
                'registration_status' => 'waiting',
                'queue_position' => $queuePosition
            ],
            201
        );
    }

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Event registration error: ' . $e->getMessage());
    sendResponse(false, 'Unable to process your registration.', null, 500);
}

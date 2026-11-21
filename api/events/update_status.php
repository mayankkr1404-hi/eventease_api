
<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Only POST requests are allowed.', null, 405);
}

$user = authorizeRoles(['organizer']);

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    sendResponse(false, 'Invalid JSON request.', null, 400);
}

$eventId = filter_var($input['event_id'] ?? null, FILTER_VALIDATE_INT);
$newStatus = strtolower(trim($input['status'] ?? ''));

if (!$eventId || $eventId < 1) {
    sendResponse(false, 'A valid event ID is required.', null, 400);
}

if (!in_array($newStatus, ['cancelled', 'completed'], true)) {
    sendResponse(false, 'Status must be cancelled or completed.', null, 400);
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        "SELECT event_id, title, status, start_time, end_time
         FROM events
         WHERE event_id = ? AND organizer_id = ?
         FOR UPDATE"
    );

    $stmt->execute([$eventId, $user->user_id]);
    $event = $stmt->fetch();

    if (!$event) {
        $pdo->rollBack();
        sendResponse(false, 'Event not found or you do not own this event.', null, 404);
    }

    if (!in_array($event['status'], ['published'], true)) {
        $pdo->rollBack();
        sendResponse(false, 'Only published events can be updated this way.', null, 409);
    }

    if ($newStatus === 'cancelled' && strtotime($event['start_time']) <= time()) {
        $pdo->rollBack();
        sendResponse(false, 'An event cannot be cancelled after it has started.', null, 400);
    }

    if ($newStatus === 'completed' && strtotime($event['end_time']) > time()) {
        $pdo->rollBack();
        sendResponse(false, 'An event can only be marked completed after its end time.', null, 400);
    }

    $update = $pdo->prepare(
        "UPDATE events SET status = ? WHERE event_id = ?"
    );

    $update->execute([$newStatus, $eventId]);

    $pdo->commit();

    sendResponse(
        true,
        $newStatus === 'cancelled'
            ? 'Event cancelled successfully.'
            : 'Event marked as completed successfully.',
        [
            'event_id' => (int) $eventId,
            'title' => $event['title'],
            'status' => $newStatus
        ]
    );

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Event status update error: ' . $e->getMessage());
    sendResponse(false, 'Unable to update event status.', null, 500);
}

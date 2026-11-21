
<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authorizeRoles(['organizer', 'admin']);

$eventId = filter_var(
    $_GET['event_id'] ?? null,
    FILTER_VALIDATE_INT
);

if (!$eventId || $eventId < 1) {
    sendResponse(false, 'A valid event ID is required.', null, 400);
}

try {
    $eventStmt = $pdo->prepare(
        "SELECT event_id, title, organizer_id
         FROM events
         WHERE event_id = ?"
    );

    $eventStmt->execute([$eventId]);
    $event = $eventStmt->fetch();

    if (!$event) {
        sendResponse(false, 'Event not found.', null, 404);
    }

    if (
        $user->role === 'organizer' &&
        (int) $event['organizer_id'] !== (int) $user->user_id
    ) {
        sendResponse(false, 'You cannot view feedback for this event.', null, 403);
    }

    $sql = "
        SELECT
            f.feedback_id,
            f.rating,
            f.comments,
            f.submitted_at AS created_at,
            u.name AS student_name
        FROM feedback f
        INNER JOIN users u ON f.user_id = u.user_id
        WHERE f.event_id = ?
        ORDER BY f.submitted_at DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$eventId]);
    $feedback = $stmt->fetchAll();

    $averageRating = null;

    if (count($feedback) > 0) {
        $totalRating = array_sum(
            array_column($feedback, 'rating')
        );

        $averageRating = round(
            $totalRating / count($feedback),
            2
        );
    }

    sendResponse(
        true,
        'Event feedback retrieved successfully.',
        [
            'event_id' => (int) $event['event_id'],
            'event_title' => $event['title'],
            'total_feedback' => count($feedback),
            'average_rating' => $averageRating,
            'feedback' => $feedback
        ]
    );

} catch (PDOException $e) {
    error_log('Event feedback retrieval error: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve event feedback.', null, 500);
}

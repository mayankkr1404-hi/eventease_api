
<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Only POST requests are allowed.', null, 405);
}

$user = authorizeRoles(['student']);

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    sendResponse(false, 'Invalid JSON request.', null, 400);
}

$eventId = filter_var($input['event_id'] ?? null, FILTER_VALIDATE_INT);
$rating = filter_var($input['rating'] ?? null, FILTER_VALIDATE_INT);
$comments = trim($input['comments'] ?? '');

if (!$eventId || $eventId < 1) {
    sendResponse(false, 'A valid event ID is required.', null, 400);
}

if ($rating === false || $rating < 1 || $rating > 5) {
    sendResponse(false, 'Rating must be between 1 and 5.', null, 400);
}

if (strlen($comments) > 2000) {
    sendResponse(false, 'Feedback cannot exceed 2000 characters.', null, 400);
}

try {
    $eventStmt = $pdo->prepare(
        "SELECT event_id, title, status, end_time
         FROM events
         WHERE event_id = ?"
    );

    $eventStmt->execute([$eventId]);
    $event = $eventStmt->fetch();

    if (!$event) {
        sendResponse(false, 'Event not found.', null, 404);
    }

    if (
        $event['status'] !== 'completed' ||
        strtotime($event['end_time']) > time()
    ) {
        sendResponse(false, 'Feedback is available only after the event is completed.', null, 400);
    }

    $attendanceStmt = $pdo->prepare(
        "SELECT attendance_id
         FROM attendance
         WHERE event_id = ?
           AND user_id = ?
           AND attendance_status = 'present'"
    );

    $attendanceStmt->execute([$eventId, $user->user_id]);

    if (!$attendanceStmt->fetch()) {
        sendResponse(false, 'Only students who attended this event can submit feedback.', null, 403);
    }

    $insertStmt = $pdo->prepare(
        "INSERT INTO feedback (event_id, user_id, rating, comments)
         VALUES (?, ?, ?, ?)"
    );

    $insertStmt->execute([
        $eventId,
        $user->user_id,
        $rating,
        $comments !== '' ? $comments : null
    ]);

    // Phase 2: Award Feedback Campus XP
    require_once __DIR__ . '/../../utils/xp_helper.php';
    $xpSummary = XpHelper::awardFeedbackXp($pdo, (int) $user->user_id, (int) $eventId);

    sendResponse(
        true,
        'Your feedback has been submitted successfully.',
        [
            'event_id' => (int) $eventId,
            'event_title' => $event['title'],
            'rating' => $rating,
            'comments' => $comments,
            'xp_awarded' => $xpSummary['xp_gained'],
            'new_achievements' => $xpSummary['new_achievements'],
        ],
        201
    );

} catch (PDOException $e) {
    if ($e->getCode() === '23000') {
        sendResponse(false, 'You have already submitted feedback for this event.', null, 409);
    }

    error_log('Feedback submission error: ' . $e->getMessage());
    sendResponse(false, 'Unable to submit feedback.', null, 500);
}


<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authorizeRoles(['organizer']);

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

    if ((int) $event['organizer_id'] !== (int) $user->user_id) {
        sendResponse(false, 'You cannot view attendance for this event.', null, 403);
    }

    $sql = "
        SELECT
            u.user_id AS student_id,
            u.name AS student_name,
            u.email,
            CASE
                WHEN a.attendance_id IS NOT NULL THEN 'present'
                ELSE 'not_attended'
            END AS attendance_status,
            a.check_in_time
        FROM registrations r
        INNER JOIN users u ON r.user_id = u.user_id
        LEFT JOIN attendance a
            ON a.event_id = r.event_id
            AND a.user_id = r.user_id
        WHERE r.event_id = ?
          AND r.status = 'registered'
        ORDER BY u.name ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$eventId]);
    $students = $stmt->fetchAll();

    $present = 0;
    $absent = 0;

    foreach ($students as $student) {
        if ($student['attendance_status'] === 'present') {
            $present++;
        } else {
            $absent++;
        }
    }

    sendResponse(
        true,
        'Event attendance retrieved successfully.',
        [
            'event_id' => (int) $event['event_id'],
            'event_title' => $event['title'],
            'total_registered' => count($students),
            'present' => $present,
            'not_attended' => $absent,
            'students' => $students
        ]
    );

} catch (PDOException $e) {
    error_log('Event attendance retrieval error: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve event attendance.', null, 500);
}


<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authorizeRoles(['organizer']);

try {
    $sql = "
        SELECT
            e.event_id,
            e.title,
            e.description,
            e.department,
            e.venue,
            e.start_time,
            e.end_time,
            e.registration_deadline,
            e.capacity,
            e.status,
            c.category_name,
            (
                SELECT COUNT(*)
                FROM registrations r
                WHERE r.event_id = e.event_id
                  AND r.status = 'registered'
            ) AS registered_count
        FROM events e
        INNER JOIN categories c
            ON e.category_id = c.category_id
        WHERE e.organizer_id = ?
        ORDER BY e.created_at DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$user->user_id]);

    $events = $stmt->fetchAll();

    sendResponse(
        true,
        'Your events retrieved successfully.',
        [
            'total' => count($events),
            'events' => $events
        ]
    );

} catch (PDOException $e) {
    error_log('Organizer events error: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve your events.', null, 500);
}

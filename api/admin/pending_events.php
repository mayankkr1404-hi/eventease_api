
<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authorizeRoles(['admin']);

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
            e.created_at,
            c.category_name,
            u.name AS organizer_name,
            u.email AS organizer_email
        FROM events e
        INNER JOIN categories c
            ON e.category_id = c.category_id
        INNER JOIN users u
            ON e.organizer_id = u.user_id
        WHERE e.status = 'pending'
        ORDER BY e.created_at ASC
    ";

    $stmt = $pdo->query($sql);
    $events = $stmt->fetchAll();

    sendResponse(
        true,
        'Pending events retrieved successfully.',
        [
            'total' => count($events),
            'events' => $events
        ]
    );

} catch (PDOException $e) {
    error_log('Pending events error: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve pending events.', null, 500);
}

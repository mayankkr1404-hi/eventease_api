
<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authorizeRoles(['student']);

try {
    $sql = "
        SELECT
            r.registration_id AS record_id,
            r.event_id,
            e.title AS event_title,
            e.department,
            e.venue,
            e.start_time,
            e.end_time,
            e.status AS event_status,
            r.status AS participation_status,
            'registration' AS record_type,
            r.registered_at AS created_at,
            NULL AS queue_position
        FROM registrations r
        INNER JOIN events e ON r.event_id = e.event_id
        WHERE r.user_id = ?

        UNION ALL

        SELECT
            w.waitlist_id AS record_id,
            w.event_id,
            e.title AS event_title,
            e.department,
            e.venue,
            e.start_time,
            e.end_time,
            e.status AS event_status,
            w.status AS participation_status,
            'waitlist' AS record_type,
            w.joined_at AS created_at,
            w.queue_position
        FROM waitlist w
        INNER JOIN events e ON w.event_id = e.event_id
        WHERE w.user_id = ?

        ORDER BY created_at DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$user->user_id, $user->user_id]);

    $records = $stmt->fetchAll();

    sendResponse(
        true,
        'Your event records were retrieved successfully.',
        [
            'total' => count($records),
            'records' => $records
        ]
    );

} catch (PDOException $e) {
    error_log('Student registrations error: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve your event records.', null, 500);
}

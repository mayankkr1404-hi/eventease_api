<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';

$user = authorizeRoles(['student']);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

try {
    $sql = "
        SELECT
            a.attendance_id,
            a.attendance_status,
            a.check_in_time,
            e.event_id,
            e.title AS event_title,
            e.department,
            e.venue,
            e.start_time,
            e.end_time,
            e.status AS event_status,
            c.category_name,
            (
                SELECT f.feedback_id
                FROM feedback f
                WHERE f.event_id = e.event_id AND f.user_id = ?
                LIMIT 1
            ) AS feedback_id
        FROM attendance a
        INNER JOIN events e ON a.event_id = e.event_id
        INNER JOIN categories c ON e.category_id = c.category_id
        WHERE a.user_id = ?
        ORDER BY a.check_in_time DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$user->user_id, $user->user_id]);
    $records = $stmt->fetchAll();

    sendResponse(
        true,
        'Your attendance history retrieved successfully.',
        [
            'total' => count($records),
            'records' => $records
        ]
    );

} catch (PDOException $e) {
    error_log('Student attendance history error: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve your attendance history.', null, 500);
}

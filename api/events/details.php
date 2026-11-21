<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../utils/jwt.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$eventId = filter_var(
    $_GET['event_id'] ?? null,
    FILTER_VALIDATE_INT
);

if (!$eventId || $eventId < 1) {
    sendResponse(false, 'A valid event ID is required.', null, 400);
}

// Optional token verification for organizer/admin access
$currentUser = null;
$headers = function_exists('getallheaders') ? getallheaders() : [];
$authHeader = $_SERVER['HTTP_AUTHORIZATION']
    ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
    ?? $headers['Authorization']
    ?? $headers['authorization']
    ?? '';

if (preg_match('/^Bearer\s+(\S+)$/i', $authHeader, $matches)) {
    $currentUser = verifyToken($matches[1]);
}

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
            c.category_id,
            c.category_name,
            u.user_id AS organizer_id,
            u.name AS organizer_name,
            (
                SELECT COUNT(*)
                FROM registrations r
                WHERE r.event_id = e.event_id
                  AND r.status = 'registered'
            ) AS registered_count
        FROM events e
        INNER JOIN categories c
            ON e.category_id = c.category_id
        INNER JOIN users u
            ON e.organizer_id = u.user_id
        WHERE e.event_id = ?
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$eventId]);
    $event = $stmt->fetch();

    if (!$event) {
        sendResponse(false, 'Event not found.', null, 404);
    }

    $isOwner = $currentUser && ((int) $event['organizer_id'] === (int) $currentUser->user_id);
    $isAdmin = $currentUser && ($currentUser->role === 'admin');

    if ($event['status'] !== 'published' && !$isOwner && !$isAdmin) {
        sendResponse(false, 'Published event not found.', null, 404);
    }

    $event['available_seats'] = max(
        0,
        (int) $event['capacity'] - (int) $event['registered_count']
    );

    sendResponse(
        true,
        'Event details retrieved successfully.',
        $event
    );

} catch (PDOException $e) {
    error_log('Event details error: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve event details.', null, 500);
}

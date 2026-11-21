<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';

// Organizers and admins can view registrations
$user = authorizeRoles(['organizer', 'admin']);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$eventId = filter_var($_GET['event_id'] ?? null, FILTER_VALIDATE_INT);

if (!$eventId || $eventId < 1) {
    sendResponse(false, 'A valid event ID is required.', null, 400);
}

try {
    $eventStmt = $pdo->prepare(
        "SELECT event_id, organizer_id, title, capacity, status, start_time, end_time
         FROM events
         WHERE event_id = ?"
    );
    $eventStmt->execute([$eventId]);
    $event = $eventStmt->fetch();

    if (!$event) {
        sendResponse(false, 'Event not found.', null, 404);
    }

    if ($user->role === 'organizer' && (int) $event['organizer_id'] !== (int) $user->user_id) {
        sendResponse(false, 'You do not have permission to view registrations for this event.', null, 403);
    }

    // Fetch confirmed registrations
    $regStmt = $pdo->prepare(
        "SELECT
            r.registration_id,
            r.user_id,
            r.registered_at,
            r.status AS registration_status,
            u.name,
            u.email,
            u.department,
            CASE WHEN a.attendance_id IS NOT NULL THEN 'present' ELSE 'not_attended' END AS attendance_status,
            a.check_in_time
         FROM registrations r
         INNER JOIN users u ON r.user_id = u.user_id
         LEFT JOIN attendance a ON a.event_id = r.event_id AND a.user_id = r.user_id
         WHERE r.event_id = ?
         ORDER BY r.registered_at ASC"
    );
    $regStmt->execute([$eventId]);
    $registrations = $regStmt->fetchAll();

    // Fetch waitlist
    $waitStmt = $pdo->prepare(
        "SELECT
            w.waitlist_id,
            w.user_id,
            w.queue_position,
            w.status AS waitlist_status,
            w.joined_at,
            u.name,
            u.email,
            u.department
         FROM waitlist w
         INNER JOIN users u ON w.user_id = u.user_id
         WHERE w.event_id = ?
         ORDER BY w.queue_position ASC, w.joined_at ASC"
    );
    $waitStmt->execute([$eventId]);
    $waitlist = $waitStmt->fetchAll();

    $confirmedCount = 0;
    $cancelledCount = 0;
    foreach ($registrations as $r) {
        if ($r['registration_status'] === 'registered') {
            $confirmedCount++;
        } else {
            $cancelledCount++;
        }
    }

    sendResponse(
        true,
        'Event participants retrieved successfully.',
        [
            'event_id' => (int) $event['event_id'],
            'title' => $event['title'],
            'capacity' => (int) $event['capacity'],
            'confirmed_count' => $confirmedCount,
            'cancelled_count' => $cancelledCount,
            'waitlist_count' => count($waitlist),
            'registrations' => $registrations,
            'waitlist' => $waitlist
        ]
    );

} catch (PDOException $e) {
    error_log('Event registrations error: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve event registrations.', null, 500);
}

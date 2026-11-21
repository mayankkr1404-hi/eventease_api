<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';

$user = authorizeRoles(['organizer']);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

try {
    // Counts by status
    $countsStmt = $pdo->prepare(
        "SELECT
            COUNT(*) AS total_events,
            SUM(CASE WHEN status = 'published' THEN 1 ELSE 0 END) AS published_events,
            SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_events,
            SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) AS rejected_events,
            SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed_events,
            SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_events
         FROM events
         WHERE organizer_id = ?"
    );
    $countsStmt->execute([$user->user_id]);
    $counts = $countsStmt->fetch();

    // Total registrations across all events of this organizer
    $regStmt = $pdo->prepare(
        "SELECT COUNT(*) AS total_registrations
         FROM registrations r
         INNER JOIN events e ON r.event_id = e.event_id
         WHERE e.organizer_id = ? AND r.status = 'registered'"
    );
    $regStmt->execute([$user->user_id]);
    $totalRegistrations = (int) $regStmt->fetchColumn();

    // Upcoming events
    $upcomingStmt = $pdo->prepare(
        "SELECT
            e.event_id,
            e.title,
            e.department,
            e.venue,
            e.start_time,
            e.end_time,
            e.capacity,
            e.status,
            c.category_name,
            (SELECT COUNT(*) FROM registrations r WHERE r.event_id = e.event_id AND r.status = 'registered') AS registered_count
         FROM events e
         INNER JOIN categories c ON e.category_id = c.category_id
         WHERE e.organizer_id = ? AND e.start_time >= NOW() AND e.status != 'cancelled'
         ORDER BY e.start_time ASC
         LIMIT 5"
    );
    $upcomingStmt->execute([$user->user_id]);
    $upcomingEvents = $upcomingStmt->fetchAll();

    // Recent events
    $recentStmt = $pdo->prepare(
        "SELECT
            e.event_id,
            e.title,
            e.department,
            e.venue,
            e.start_time,
            e.end_time,
            e.capacity,
            e.status,
            c.category_name,
            (SELECT COUNT(*) FROM registrations r WHERE r.event_id = e.event_id AND r.status = 'registered') AS registered_count
         FROM events e
         INNER JOIN categories c ON e.category_id = c.category_id
         WHERE e.organizer_id = ?
         ORDER BY e.created_at DESC
         LIMIT 5"
    );
    $recentStmt->execute([$user->user_id]);
    $recentEvents = $recentStmt->fetchAll();

    sendResponse(
        true,
        'Organizer dashboard data retrieved successfully.',
        [
            'total_events' => (int) ($counts['total_events'] ?? 0),
            'published_events' => (int) ($counts['published_events'] ?? 0),
            'pending_events' => (int) ($counts['pending_events'] ?? 0),
            'rejected_events' => (int) ($counts['rejected_events'] ?? 0),
            'completed_events' => (int) ($counts['completed_events'] ?? 0),
            'cancelled_events' => (int) ($counts['cancelled_events'] ?? 0),
            'total_registrations' => $totalRegistrations,
            'upcoming_events' => $upcomingEvents,
            'recent_events' => $recentEvents
        ]
    );

} catch (PDOException $e) {
    error_log('Organizer dashboard error: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve organizer dashboard data.', null, 500);
}

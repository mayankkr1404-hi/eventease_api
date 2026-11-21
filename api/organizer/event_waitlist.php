<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/waitlist_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authorizeRoles(['organizer', 'admin']);

$eventId = filter_var($_GET['event_id'] ?? null, FILTER_VALIDATE_INT);
if (!$eventId || $eventId < 1) {
    sendResponse(false, 'A valid event_id is required.', null, 400);
}

try {
    // Check event ownership
    $eventStmt = $pdo->prepare("SELECT event_id, title, organizer_id, capacity FROM events WHERE event_id = ?");
    $eventStmt->execute([$eventId]);
    $event = $eventStmt->fetch(PDO::FETCH_ASSOC);

    if (!$event) {
        sendResponse(false, 'Event not found.', null, 404);
    }

    if ($user->role !== 'admin' && (int) $event['organizer_id'] !== (int) $user->user_id) {
        sendResponse(false, 'You do not have permission to view waitlist for this event.', null, 403);
    }

    // Process expired offers
    WaitlistHelper::processExpiredOffers($pdo, $eventId);

    // Summary counts
    $statsStmt = $pdo->prepare(
        "SELECT 
            COUNT(*) AS total_waitlist,
            SUM(CASE WHEN status = 'waiting' THEN 1 ELSE 0 END) AS waiting_count,
            SUM(CASE WHEN status = 'offered' AND offer_expires_at > NOW() THEN 1 ELSE 0 END) AS active_offers_count,
            SUM(CASE WHEN status = 'accepted' THEN 1 ELSE 0 END) AS accepted_count,
            SUM(CASE WHEN status = 'expired' THEN 1 ELSE 0 END) AS expired_count,
            SUM(CASE WHEN status = 'declined' THEN 1 ELSE 0 END) AS declined_count,
            SUM(CASE WHEN status = 'promoted' THEN 1 ELSE 0 END) AS promoted_count,
            SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_count
         FROM waitlist
         WHERE event_id = ?"
    );
    $statsStmt->execute([$eventId]);
    $stats = $statsStmt->fetch(PDO::FETCH_ASSOC);

    // List of waitlisted students
    $listStmt = $pdo->prepare(
        "SELECT w.waitlist_id, w.queue_position, w.status, w.joined_at, w.offered_at,
                w.offer_expires_at, w.response_at,
                u.user_id, u.name AS student_name, u.email AS student_email, u.department
         FROM waitlist w
         JOIN users u ON w.user_id = u.user_id
         WHERE w.event_id = ?
         ORDER BY 
            CASE w.status 
                WHEN 'offered' THEN 1 
                WHEN 'waiting' THEN 2 
                WHEN 'accepted' THEN 3 
                WHEN 'promoted' THEN 4
                ELSE 5 
            END,
            w.queue_position ASC, w.joined_at ASC"
    );
    $listStmt->execute([$eventId]);
    $students = $listStmt->fetchAll(PDO::FETCH_ASSOC);

    sendResponse(true, 'Event waitlist retrieved successfully.', [
        'event_id' => (int) $eventId,
        'event_title' => $event['title'],
        'capacity' => (int) $event['capacity'],
        'stats' => [
            'total' => (int) ($stats['total_waitlist'] ?? 0),
            'waiting' => (int) ($stats['waiting_count'] ?? 0),
            'offered' => (int) ($stats['active_offers_count'] ?? 0),
            'accepted' => (int) ($stats['accepted_count'] ?? 0),
            'expired' => (int) ($stats['expired_count'] ?? 0),
            'declined' => (int) ($stats['declined_count'] ?? 0),
            'promoted' => (int) ($stats['promoted_count'] ?? 0),
            'cancelled' => (int) ($stats['cancelled_count'] ?? 0),
        ],
        'students' => $students,
    ]);

} catch (Exception $e) {
    error_log('Error in event_waitlist.php: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve event waitlist.', null, 500);
}

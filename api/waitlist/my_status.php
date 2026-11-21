<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/waitlist_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authorizeRoles(['student']);

try {
    // Process any expired offers before returning status
    WaitlistHelper::processExpiredOffers($pdo);

    $stmt = $pdo->prepare(
        "SELECT w.waitlist_id, w.event_id, w.queue_position, w.status,
                w.joined_at, w.offered_at, w.offer_expires_at, w.response_at,
                e.title AS event_title, e.venue, e.start_time, e.end_time, e.capacity,
                (NOW() < w.offer_expires_at) AS is_offer_active,
                TIMESTAMPDIFF(SECOND, NOW(), w.offer_expires_at) AS seconds_remaining
         FROM waitlist w
         JOIN events e ON w.event_id = e.event_id
         WHERE w.user_id = ?
         ORDER BY w.joined_at DESC"
    );
    $stmt->execute([$user->user_id]);
    $entries = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $formatted = [];
    foreach ($entries as $e) {
        $formatted[] = [
            'waitlist_id' => (int) $e['waitlist_id'],
            'event_id' => (int) $e['event_id'],
            'event_title' => $e['event_title'],
            'venue' => $e['venue'],
            'start_time' => $e['start_time'],
            'end_time' => $e['end_time'],
            'queue_position' => (int) $e['queue_position'],
            'status' => $e['status'],
            'joined_at' => $e['joined_at'],
            'offered_at' => $e['offered_at'],
            'offer_expires_at' => $e['offer_expires_at'],
            'is_offer_active' => (bool) $e['is_offer_active'] && $e['status'] === 'offered',
            'seconds_remaining' => max(0, (int) ($e['seconds_remaining'] ?? 0)),
        ];
    }

    sendResponse(true, 'Waitlist status retrieved successfully.', [
        'count' => count($formatted),
        'entries' => $formatted,
    ]);

} catch (Exception $e) {
    error_log('Error in my_status.php: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve waitlist status.', null, 500);
}

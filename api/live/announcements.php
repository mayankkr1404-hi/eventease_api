<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../utils/jwt.php';
require_once __DIR__ . '/../../utils/live_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$eventId = filter_var($_GET['event_id'] ?? null, FILTER_VALIDATE_INT);
if (!$eventId || $eventId < 1) {
    sendResponse(false, 'A valid event_id is required.', null, 400);
}

try {
    LiveHelper::checkEventAccess($pdo, $eventId);
    $announcements = LiveHelper::getAnnouncements($pdo, $eventId, true);

    sendResponse(true, 'Live announcements retrieved successfully.', [
        'event_id' => $eventId,
        'total' => count($announcements),
        'announcements' => $announcements,
    ]);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Exception $e) {
    error_log('Error retrieving announcements: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve announcements.', null, 500);
}

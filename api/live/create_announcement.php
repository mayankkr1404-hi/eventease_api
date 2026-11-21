<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/live_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Only POST requests are allowed.', null, 405);
}

$user = authorizeRoles(['organizer', 'admin']);
$input = json_decode(file_get_contents('php://input'), true) ?? [];

$eventId = filter_var($input['event_id'] ?? null, FILTER_VALIDATE_INT);
$title = trim($input['title'] ?? '');
$message = trim($input['message'] ?? '');
$type = trim($input['announcement_type'] ?? 'general');

if (!$eventId || $eventId < 1) {
    sendResponse(false, 'A valid event_id is required.', null, 400);
}

try {
    LiveHelper::checkOrganizerOwnership($pdo, $eventId, $user);
    $announcement = LiveHelper::createAnnouncement(
        $pdo,
        $eventId,
        (int) $user->user_id,
        $title,
        $message,
        $type
    );

    sendResponse(true, 'Live announcement published successfully! 📢', $announcement, 201);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Exception $e) {
    error_log('Error creating announcement: ' . $e->getMessage());
    sendResponse(false, 'Unable to publish announcement.', null, 500);
}

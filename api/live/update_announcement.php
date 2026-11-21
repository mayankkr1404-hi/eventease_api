<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/live_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'PUT') {
    sendResponse(false, 'Only POST or PUT requests are allowed.', null, 405);
}

$user = authorizeRoles(['organizer', 'admin']);
$input = json_decode(file_get_contents('php://input'), true) ?? [];

$announcementId = filter_var($input['announcement_id'] ?? null, FILTER_VALIDATE_INT);
$title = trim($input['title'] ?? '');
$message = trim($input['message'] ?? '');
$type = trim($input['announcement_type'] ?? 'general');

if (!$announcementId || $announcementId < 1) {
    sendResponse(false, 'A valid announcement_id is required.', null, 400);
}

try {
    $result = LiveHelper::updateAnnouncement(
        $pdo,
        $announcementId,
        (int) $user->user_id,
        ($user->role === 'admin'),
        $title,
        $message,
        $type
    );

    sendResponse(true, 'Live announcement updated successfully.', $result, 200);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Exception $e) {
    error_log('Error updating announcement: ' . $e->getMessage());
    sendResponse(false, 'Unable to update announcement.', null, 500);
}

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

$announcementId = filter_var($input['announcement_id'] ?? null, FILTER_VALIDATE_INT);

if (!$announcementId || $announcementId < 1) {
    sendResponse(false, 'A valid announcement_id is required.', null, 400);
}

try {
    $deleted = LiveHelper::deleteAnnouncement(
        $pdo,
        $announcementId,
        (int) $user->user_id,
        ($user->role === 'admin')
    );

    sendResponse(true, 'Live announcement deleted successfully.', ['deleted' => $deleted], 200);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Exception $e) {
    error_log('Error deleting announcement: ' . $e->getMessage());
    sendResponse(false, 'Unable to delete announcement.', null, 500);
}

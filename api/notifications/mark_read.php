<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/notification_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Only POST requests are allowed.', null, 405);
}

$user = authorizeRoles(['student', 'organizer', 'admin']);

try {
    $count = NotificationHelper::markAllRead($pdo, (int) $user->user_id);

    sendResponse(true, 'All notifications marked as read.', [
        'marked_count' => $count,
    ]);

} catch (Exception $e) {
    error_log('Error in notifications/mark_read.php: ' . $e->getMessage());
    sendResponse(false, 'Unable to mark notifications as read.', null, 500);
}

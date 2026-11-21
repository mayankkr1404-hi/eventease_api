<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/notification_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authorizeRoles(['student', 'organizer', 'admin']);

try {
    $notifications = NotificationHelper::getUserNotifications($pdo, (int) $user->user_id, 30);
    $unreadCount = NotificationHelper::getUnreadCount($pdo, (int) $user->user_id);

    sendResponse(true, 'Notifications retrieved successfully.', [
        'unread_count' => $unreadCount,
        'notifications' => $notifications,
    ]);

} catch (Exception $e) {
    error_log('Error in notifications/list.php: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve notifications.', null, 500);
}

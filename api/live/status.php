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

// Optional auth token to determine owner/admin privileges
$user = null;
$headers = function_exists('getallheaders') ? getallheaders() : [];
$authHeader = $_SERVER['HTTP_AUTHORIZATION']
    ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
    ?? $headers['Authorization']
    ?? $headers['authorization']
    ?? '';

if (preg_match('/^Bearer\s+(\S+)$/i', $authHeader, $matches)) {
    $user = verifyToken($matches[1]);
}

try {
    $event = LiveHelper::checkEventAccess($pdo, $eventId, $user);
    $liveStatus = LiveHelper::getLiveStatus($pdo, $eventId);
    $stats = LiveHelper::getLiveStatistics($pdo, $eventId);
    $scheduleData = LiveHelper::getSchedule($pdo, $eventId);
    $announcements = LiveHelper::getAnnouncements($pdo, $eventId, true);

    sendResponse(true, 'Live event status retrieved successfully.', [
        'event' => $event,
        'live_session' => $liveStatus,
        'statistics' => $stats,
        'ongoing_session' => $scheduleData['ongoing_session'],
        'next_session' => $scheduleData['next_session'],
        'latest_announcement' => !empty($announcements) ? $announcements[0] : null,
        'announcements_count' => count($announcements),
        'sessions_count' => $scheduleData['total_sessions'],
        'is_organizer' => ($user && ((int) $user->user_id === (int) $event['organizer_id'] || $user->role === 'admin')),
    ]);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Exception $e) {
    error_log('Error retrieving live event status: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve live event status.', null, 500);
}

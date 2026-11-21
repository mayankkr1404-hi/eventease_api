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

$itemId = filter_var($input['item_id'] ?? null, FILTER_VALIDATE_INT);
$eventId = filter_var($input['event_id'] ?? null, FILTER_VALIDATE_INT);

if (!$itemId || $itemId < 1 || !$eventId || $eventId < 1) {
    sendResponse(false, 'Valid item_id and event_id are required.', null, 400);
}

try {
    LiveHelper::checkOrganizerOwnership($pdo, $eventId, $user);
    $deleted = LiveHelper::deleteScheduleItem($pdo, $itemId, $eventId);

    sendResponse(true, 'Schedule item deleted successfully.', ['deleted' => $deleted], 200);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Exception $e) {
    error_log('Error deleting schedule item: ' . $e->getMessage());
    sendResponse(false, 'Unable to delete schedule session.', null, 500);
}

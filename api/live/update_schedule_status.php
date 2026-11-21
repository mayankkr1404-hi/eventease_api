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
$status = trim($input['status'] ?? '');

if (!$itemId || $itemId < 1 || !$eventId || $eventId < 1 || empty($status)) {
    sendResponse(false, 'Valid item_id, event_id, and status are required.', null, 400);
}

try {
    LiveHelper::checkOrganizerOwnership($pdo, $eventId, $user);
    $updated = LiveHelper::updateScheduleStatus($pdo, $itemId, $eventId, $status);

    sendResponse(true, 'Session status updated successfully.', ['updated' => $updated, 'status' => $status], 200);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Exception $e) {
    error_log('Error updating schedule status: ' . $e->getMessage());
    sendResponse(false, 'Unable to update session status.', null, 500);
}

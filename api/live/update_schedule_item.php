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

$itemId = filter_var($input['item_id'] ?? null, FILTER_VALIDATE_INT);
$eventId = filter_var($input['event_id'] ?? null, FILTER_VALIDATE_INT);
$title = trim($input['title'] ?? '');
$description = trim($input['description'] ?? '');
$venue = trim($input['venue'] ?? '');
$startAt = trim($input['start_at'] ?? '');
$endAt = trim($input['end_at'] ?? '');
$displayOrder = (int) ($input['display_order'] ?? 0);
$status = trim($input['status'] ?? 'upcoming');

if (!$itemId || $itemId < 1 || !$eventId || $eventId < 1) {
    sendResponse(false, 'Valid item_id and event_id are required.', null, 400);
}

try {
    LiveHelper::checkOrganizerOwnership($pdo, $eventId, $user);
    $item = LiveHelper::updateScheduleItem(
        $pdo,
        $itemId,
        $eventId,
        $title,
        $description ?: null,
        $venue ?: null,
        $startAt,
        $endAt,
        $displayOrder,
        $status
    );

    sendResponse(true, 'Schedule session updated successfully.', $item, 200);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Exception $e) {
    error_log('Error updating schedule item: ' . $e->getMessage());
    sendResponse(false, 'Unable to update schedule session.', null, 500);
}

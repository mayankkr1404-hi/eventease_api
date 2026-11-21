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
$description = trim($input['description'] ?? '');
$venue = trim($input['venue'] ?? '');
$startAt = trim($input['start_at'] ?? '');
$endAt = trim($input['end_at'] ?? '');
$displayOrder = (int) ($input['display_order'] ?? 0);
$status = trim($input['status'] ?? 'upcoming');

if (!$eventId || $eventId < 1) {
    sendResponse(false, 'A valid event_id is required.', null, 400);
}

try {
    LiveHelper::checkOrganizerOwnership($pdo, $eventId, $user);
    $item = LiveHelper::createScheduleItem(
        $pdo,
        $eventId,
        $title,
        $description ?: null,
        $venue ?: null,
        $startAt,
        $endAt,
        $displayOrder,
        $status
    );

    sendResponse(true, 'Schedule session created successfully.', $item, 201);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Exception $e) {
    error_log('Error creating schedule item: ' . $e->getMessage());
    sendResponse(false, 'Unable to create schedule session.', null, 500);
}

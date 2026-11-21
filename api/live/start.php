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

if (!$eventId || $eventId < 1) {
    sendResponse(false, 'A valid event_id is required.', null, 400);
}

try {
    $pdo->beginTransaction();
    LiveHelper::checkOrganizerOwnership($pdo, $eventId, $user);
    $result = LiveHelper::startLiveMode($pdo, $eventId, (int) $user->user_id);
    $pdo->commit();

    sendResponse(true, 'Live Event Mode started successfully! 🚀', $result, 200);
} catch (RuntimeException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Error starting live mode: ' . $e->getMessage());
    sendResponse(false, 'Unable to start Live Mode.', null, 500);
}

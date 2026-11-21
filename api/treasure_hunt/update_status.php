<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/treasure_hunt_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Only POST requests are allowed.', null, 405);
}

$user = authorizeRoles(['organizer', 'admin']);
$input = json_decode(file_get_contents('php://input'), true) ?? [];

$huntId = filter_var($input['hunt_id'] ?? null, FILTER_VALIDATE_INT);
$status = trim((string)($input['hunt_status'] ?? $input['status'] ?? ''));

if (!$huntId || $huntId < 1) {
    sendResponse(false, 'A valid hunt_id is required.', null, 400);
}
if (empty($status)) {
    sendResponse(false, 'A new hunt_status is required.', null, 400);
}

try {
    $result = TreasureHuntHelper::updateHuntStatus($pdo, $huntId, (int)$user->user_id, (string)$user->role, $status);
    sendResponse(true, $result['message'], $result);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Throwable $e) {
    sendResponse(false, $e->getMessage(), null, 500);
}

<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/treasure_hunt_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authorizeRoles(['organizer', 'admin']);

$huntId = filter_var($_GET['hunt_id'] ?? null, FILTER_VALIDATE_INT);
if (!$huntId || $huntId < 1) {
    sendResponse(false, 'A valid hunt_id query parameter is required.', null, 400);
}

try {
    $data = TreasureHuntHelper::getOrganizerHuntDetails($pdo, $huntId, (int)$user->user_id, (string)$user->role);
    sendResponse(true, 'Treasure hunt details retrieved successfully.', $data);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Throwable $e) {
    sendResponse(false, $e->getMessage(), null, 500);
}

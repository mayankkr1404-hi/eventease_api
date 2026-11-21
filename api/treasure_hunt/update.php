<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/treasure_hunt_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'PUT') {
    sendResponse(false, 'Only POST or PUT requests are allowed.', null, 405);
}

$user = authorizeRoles(['organizer', 'admin']);
$input = json_decode(file_get_contents('php://input'), true) ?? [];

$huntId = filter_var($input['hunt_id'] ?? $_GET['hunt_id'] ?? null, FILTER_VALIDATE_INT);
if (!$huntId || $huntId < 1) {
    sendResponse(false, 'A valid hunt_id is required.', null, 400);
}

try {
    $hunt = TreasureHuntHelper::updateHunt($pdo, $huntId, (int)$user->user_id, (string)$user->role, $input);
    sendResponse(true, 'Treasure hunt updated successfully.', $hunt);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Throwable $e) {
    sendResponse(false, $e->getMessage(), null, 500);
}

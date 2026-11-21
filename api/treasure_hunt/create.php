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

try {
    $hunt = TreasureHuntHelper::createHunt($pdo, (int)$user->user_id, (string)$user->role, $input);
    sendResponse(true, 'Treasure hunt created successfully.', $hunt, 201);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Throwable $e) {
    sendResponse(false, $e->getMessage(), null, 500);
}

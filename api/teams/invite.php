<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/team_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Only POST requests are allowed.', null, 405);
}

$user = authorizeRoles(['student', 'admin']);

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$teamId = filter_var($input['team_id'] ?? null, FILTER_VALIDATE_INT);
$targetUserId = filter_var($input['user_id'] ?? null, FILTER_VALIDATE_INT);
$message = isset($input['message']) ? trim((string)$input['message']) : null;

if (!$teamId || $teamId < 1) {
    sendResponse(false, 'A valid team_id is required.', null, 400);
}
if (!$targetUserId || $targetUserId < 1) {
    sendResponse(false, 'A valid target user_id is required.', null, 400);
}

try {
    $result = TeamHelper::inviteStudent($pdo, $teamId, (int)$user->user_id, $targetUserId, $message);
    sendResponse(true, 'Invitation sent successfully.', $result, 201);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Throwable $e) {
    sendResponse(false, $e->getMessage(), null, 500);
}

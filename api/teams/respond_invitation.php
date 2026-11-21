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
$requestId = filter_var($input['request_id'] ?? null, FILTER_VALIDATE_INT);
$action = strtolower(trim((string)($input['action'] ?? '')));
if ($action === 'accept') $action = 'accepted';
if ($action === 'reject') $action = 'rejected';

if (!$requestId || $requestId < 1) {
    sendResponse(false, 'A valid request_id is required.', null, 400);
}
if (!in_array($action, ['accepted', 'rejected'], true)) {
    sendResponse(false, 'Action must be "accept" or "reject".', null, 400);
}

try {
    $result = TeamHelper::respondInvitation($pdo, $requestId, (int)$user->user_id, $action);
    sendResponse(true, "Invitation {$action} successfully.", $result);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Throwable $e) {
    sendResponse(false, $e->getMessage(), null, 500);
}

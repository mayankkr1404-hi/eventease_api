<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/team_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authorizeRoles(['student', 'admin']);

$teamId = filter_var($_GET['team_id'] ?? null, FILTER_VALIDATE_INT);
if (!$teamId || $teamId < 1) {
    sendResponse(false, 'A valid team_id parameter is required.', null, 400);
}

try {
    $requests = TeamHelper::getTeamPendingRequests($pdo, $teamId, (int)$user->user_id);
    sendResponse(true, 'Pending requests retrieved successfully.', $requests);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Throwable $e) {
    sendResponse(false, $e->getMessage(), null, 500);
}

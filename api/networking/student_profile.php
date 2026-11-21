<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/team_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authorizeRoles(['student', 'admin', 'organizer']);

$targetUserId = filter_var($_GET['user_id'] ?? null, FILTER_VALIDATE_INT);
if (!$targetUserId || $targetUserId < 1) {
    sendResponse(false, 'A valid user_id query parameter is required.', null, 400);
}

try {
    $data = TeamHelper::getStudentProfile($pdo, $targetUserId);
    sendResponse(true, 'Student profile retrieved successfully.', $data);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Throwable $e) {
    sendResponse(false, $e->getMessage(), null, 500);
}

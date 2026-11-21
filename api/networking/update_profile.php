<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/team_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'PUT') {
    sendResponse(false, 'Only POST or PUT requests are allowed.', null, 405);
}

$user = authorizeRoles(['student', 'admin', 'organizer']);

$input = json_decode(file_get_contents('php://input'), true) ?? [];

try {
    $data = TeamHelper::updateStudentProfile($pdo, (int)$user->user_id, $input);
    sendResponse(true, 'Profile updated successfully.', $data);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Throwable $e) {
    sendResponse(false, $e->getMessage(), null, 500);
}

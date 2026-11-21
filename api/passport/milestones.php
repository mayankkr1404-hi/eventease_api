<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/passport_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authorizeRoles(['student']);

try {
    $milestones = PassportHelper::getPassportMilestones($pdo, (int) $user->user_id);
    sendResponse(true, 'Passport milestones retrieved successfully.', $milestones);
} catch (Exception $e) {
    error_log('Error retrieving passport milestones: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve passport milestones.', null, 500);
}

<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../utils/passport_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$token = trim($_GET['token'] ?? '');

if (empty($token) || strlen($token) < 32) {
    sendResponse(false, 'A valid share token is required.', null, 400);
}

try {
    $sharedData = PassportHelper::getSharedPassport($pdo, $token);

    if (!$sharedData) {
        sendResponse(false, 'This shared passport link is invalid, expired, or has been revoked by the owner.', null, 404);
    }

    sendResponse(true, 'Shared Digital Campus Passport retrieved successfully.', $sharedData);
} catch (Exception $e) {
    error_log('Error retrieving shared passport: ' . $e->getMessage());
    sendResponse(false, 'Unable to load shared passport.', null, 500);
}

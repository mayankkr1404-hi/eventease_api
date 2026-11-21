<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authenticateUser();

try {
    $stmt = $pdo->prepare(
        "SELECT user_id, name, email, role, department, created_at, account_status
         FROM users
         WHERE user_id = ?"
    );

    $stmt->execute([$user->user_id]);
    $profile = $stmt->fetch();

    if (!$profile) {
        sendResponse(false, 'User account not found.', null, 404);
    }

    if ($profile['account_status'] !== 'active') {
        sendResponse(false, 'Your account is suspended.', null, 403);
    }

    sendResponse(
        true,
        'Profile retrieved successfully.',
        $profile
    );

} catch (PDOException $e) {
    error_log('Profile retrieval error: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve profile.', null, 500);
}

<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/passport_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Only POST requests are allowed.', null, 405);
}

$user = authorizeRoles(['student']);

try {
    $passport = PassportHelper::getOrCreatePassport($pdo, (int) $user->user_id);
    $passportId = (int) $passport['passport_id'];

    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $expiryDays = max(1, min(365, filter_var($input['expiry_days'] ?? 30, FILTER_VALIDATE_INT) ?: 30));

    $share = PassportHelper::createShareToken($pdo, $passportId, $expiryDays);
    sendResponse(true, 'Passport share link generated successfully.', $share, 201);
} catch (Exception $e) {
    error_log('Error creating passport share: ' . $e->getMessage());
    sendResponse(false, 'Unable to create passport share link.', null, 500);
}

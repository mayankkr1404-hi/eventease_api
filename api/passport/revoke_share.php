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

    $revoked = PassportHelper::revokeShareToken($pdo, $passportId);

    sendResponse(true, 'Passport sharing link revoked successfully.', [
        'passport_id' => $passportId,
        'revoked' => $revoked,
    ]);
} catch (Exception $e) {
    error_log('Error revoking passport share: ' . $e->getMessage());
    sendResponse(false, 'Unable to revoke passport share link.', null, 500);
}

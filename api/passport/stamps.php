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
    $passport = PassportHelper::getOrCreatePassport($pdo, (int) $user->user_id);
    $passportId = (int) $passport['passport_id'];

    $category = $_GET['category'] ?? null;
    $search = $_GET['search'] ?? null;
    $sort = ($_GET['sort'] ?? 'newest') === 'oldest' ? 'oldest' : 'newest';
    $page = max(1, filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1);
    $limit = min(100, max(1, filter_var($_GET['limit'] ?? 20, FILTER_VALIDATE_INT) ?: 20));

    $result = PassportHelper::getPassportStamps($pdo, $passportId, $category, $search, $sort, $page, $limit);
    sendResponse(true, 'Passport stamps retrieved successfully.', $result);
} catch (Exception $e) {
    error_log('Error retrieving passport stamps: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve passport stamps.', null, 500);
}

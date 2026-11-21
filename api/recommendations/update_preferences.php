<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/recommendation_helper.php';

// Accept both PUT and POST for broad client compatibility
if ($_SERVER['REQUEST_METHOD'] !== 'PUT' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Only PUT or POST requests are allowed.', null, 405);
}

$user = authorizeRoles(['student']);

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$categoryIds = $input['category_ids'] ?? null;

if (!is_array($categoryIds)) {
    sendResponse(false, 'A category_ids array is required.', null, 400);
}

try {
    $data = RecommendationHelper::updateStudentPreferences($pdo, (int)$user->user_id, $categoryIds);
    sendResponse(true, 'Student preferences updated successfully.', $data);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Throwable $e) {
    sendResponse(false, $e->getMessage(), null, 500);
}

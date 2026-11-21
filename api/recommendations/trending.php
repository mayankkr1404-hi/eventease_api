<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../utils/jwt.php';
require_once __DIR__ . '/../../utils/recommendation_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

// Optional student auth
$userId = null;
$headers = function_exists('getallheaders') ? getallheaders() : [];
$authHeader = $_SERVER['HTTP_AUTHORIZATION']
    ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
    ?? $headers['Authorization']
    ?? $headers['authorization']
    ?? '';

if (preg_match('/^Bearer\s+(\S+)$/i', $authHeader, $matches)) {
    $tokenUser = verifyToken($matches[1]);
    if ($tokenUser) {
        $userId = (int)$tokenUser->user_id;
    }
}

$limit = filter_var($_GET['limit'] ?? 6, FILTER_VALIDATE_INT) ?: 6;

try {
    $data = RecommendationHelper::getTrendingEvents($pdo, $userId, $limit);
    sendResponse(true, 'Trending events retrieved successfully.', $data);
} catch (Throwable $e) {
    sendResponse(false, $e->getMessage(), null, 500);
}

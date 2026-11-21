<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/achievement_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authorizeRoles(['student', 'organizer', 'admin']);

try {
    // Automatically evaluate achievements before serving
    AchievementHelper::evaluateAchievements($pdo, (int) $user->user_id);

    $achievementsData = AchievementHelper::getStudentAchievements($pdo, (int) $user->user_id);

    sendResponse(true, 'Achievements retrieved successfully.', $achievementsData);

} catch (Exception $e) {
    error_log('Error in achievements/list.php: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve achievements.', null, 500);
}

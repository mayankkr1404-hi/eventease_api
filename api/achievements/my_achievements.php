<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authorizeRoles(['student', 'organizer', 'admin']);

try {
    $stmt = $pdo->prepare(
        "SELECT a.achievement_id, a.achievement_code, a.title, a.description,
                a.icon, a.xp_reward, ua.unlocked_at, ua.xp_awarded
         FROM user_achievements ua
         JOIN achievements a ON ua.achievement_id = a.achievement_id
         WHERE ua.user_id = ?
         ORDER BY ua.unlocked_at DESC"
    );
    $stmt->execute([$user->user_id]);
    $unlocked = $stmt->fetchAll(PDO::FETCH_ASSOC);

    sendResponse(true, 'Unlocked achievements retrieved successfully.', [
        'count' => count($unlocked),
        'achievements' => $unlocked,
    ]);

} catch (Exception $e) {
    error_log('Error in my_achievements.php: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve unlocked achievements.', null, 500);
}

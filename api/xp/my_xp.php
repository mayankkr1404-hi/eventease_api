<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/xp_helper.php';
require_once __DIR__ . '/../../utils/achievement_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authorizeRoles(['student', 'organizer', 'admin']);

try {
    $totalBalance = XpHelper::getUserXpBalance($pdo, (int) $user->user_id);
    $monthlyBalance = XpHelper::getUserMonthlyXp($pdo, (int) $user->user_id);
    $allTimeRank = XpHelper::getUserRank($pdo, (int) $user->user_id, 'all_time');
    $monthlyRank = XpHelper::getUserRank($pdo, (int) $user->user_id, 'monthly');

    // Recent 5 transactions
    $recentStmt = $pdo->prepare(
        "SELECT id, activity_type, xp_amount, description, created_at
         FROM xp_transactions
         WHERE user_id = ?
         ORDER BY created_at DESC, id DESC
         LIMIT 5"
    );
    $recentStmt->execute([$user->user_id]);
    $recentTransactions = $recentStmt->fetchAll(PDO::FETCH_ASSOC);

    // Achievements summary
    $achSummary = AchievementHelper::getStudentAchievements($pdo, (int) $user->user_id);

    // Attended events count
    $attCountStmt = $pdo->prepare(
        "SELECT COUNT(DISTINCT event_id) FROM attendance WHERE user_id = ? AND attendance_status = 'present'"
    );
    $attCountStmt->execute([$user->user_id]);
    $eventsAttended = (int) $attCountStmt->fetchColumn();

    sendResponse(true, 'Student XP summary retrieved successfully.', [
        'user_id' => (int) $user->user_id,
        'name' => $user->name,
        'email' => $user->email,
        'department' => $user->department ?? null,
        'total_xp' => $totalBalance,
        'monthly_xp' => $monthlyBalance,
        'all_time_rank' => $allTimeRank,
        'monthly_rank' => $monthlyRank,
        'events_attended' => $eventsAttended,
        'achievements_unlocked' => $achSummary['unlocked_count'],
        'achievements_total' => $achSummary['total_achievements'],
        'recent_transactions' => $recentTransactions,
    ]);

} catch (Exception $e) {
    error_log('Error in my_xp.php: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve XP summary.', null, 500);
}

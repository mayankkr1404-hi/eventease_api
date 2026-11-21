<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authorizeRoles(['admin']);

try {
    // Total XP Distributed
    $totalXp = (int) $pdo->query("SELECT COALESCE(SUM(xp_amount), 0) FROM xp_transactions")->fetchColumn();

    // Total XP Distributed This Month
    $monthlyXp = (int) $pdo->query(
        "SELECT COALESCE(SUM(xp_amount), 0) FROM xp_transactions WHERE created_at >= DATE_FORMAT(NOW(), '%Y-%m-01 00:00:00')"
    )->fetchColumn();

    // Active Students Participating in Gamification (students with at least 1 XP transaction)
    $participatingStudents = (int) $pdo->query(
        "SELECT COUNT(DISTINCT user_id) FROM xp_transactions"
    )->fetchColumn();

    // Total Achievements Unlocked
    $totalAchievementsUnlocked = (int) $pdo->query("SELECT COUNT(*) FROM user_achievements")->fetchColumn();

    // Waitlist Global Metrics
    $wlStats = $pdo->query(
        "SELECT 
            COUNT(*) AS total_entries,
            SUM(CASE WHEN status = 'waiting' THEN 1 ELSE 0 END) AS waiting,
            SUM(CASE WHEN status = 'offered' AND offer_expires_at > NOW() THEN 1 ELSE 0 END) AS active_offers,
            SUM(CASE WHEN status = 'accepted' THEN 1 ELSE 0 END) AS accepted,
            SUM(CASE WHEN status = 'expired' THEN 1 ELSE 0 END) AS expired,
            SUM(CASE WHEN status = 'declined' THEN 1 ELSE 0 END) AS declined,
            SUM(CASE WHEN status = 'promoted' THEN 1 ELSE 0 END) AS promoted
         FROM waitlist"
    )->fetch(PDO::FETCH_ASSOC);

    // Top 5 Students on All-time Leaderboard
    $top5Stmt = $pdo->query(
        "SELECT u.user_id, u.name, u.department, COALESCE(SUM(xt.xp_amount), 0) AS total_xp
         FROM users u
         INNER JOIN xp_transactions xt ON u.user_id = xt.user_id
         WHERE u.role = 'student' AND u.account_status = 'active'
         GROUP BY u.user_id, u.name, u.department
         ORDER BY total_xp DESC, u.user_id ASC
         LIMIT 5"
    );
    $top5Students = $top5Stmt->fetchAll(PDO::FETCH_ASSOC);

    sendResponse(true, 'Admin gamification statistics retrieved successfully.', [
        'total_xp_distributed' => $totalXp,
        'monthly_xp_distributed' => $monthlyXp,
        'participating_students' => $participatingStudents,
        'total_achievements_unlocked' => $totalAchievementsUnlocked,
        'waitlist_overview' => [
            'total_entries' => (int) ($wlStats['total_entries'] ?? 0),
            'waiting' => (int) ($wlStats['waiting'] ?? 0),
            'active_offers' => (int) ($wlStats['active_offers'] ?? 0),
            'accepted' => (int) ($wlStats['accepted'] ?? 0),
            'expired' => (int) ($wlStats['expired'] ?? 0),
            'declined' => (int) ($wlStats['declined'] ?? 0),
            'promoted' => (int) ($wlStats['promoted'] ?? 0),
        ],
        'top_students' => $top5Students,
    ]);

} catch (Exception $e) {
    error_log('Error in gamification_stats.php: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve gamification statistics.', null, 500);
}

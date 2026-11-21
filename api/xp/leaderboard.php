<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/xp_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authorizeRoles(['student', 'organizer', 'admin']);

$period = strtolower(trim($_GET['period'] ?? 'all_time'));
if (!in_array($period, ['all_time', 'monthly'], true)) {
    $period = 'all_time';
}

$page = max(1, filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1);
$limit = min(50, max(1, filter_var($_GET['limit'] ?? 20, FILTER_VALIDATE_INT) ?: 20));
$offset = ($page - 1) * $limit;

try {
    $dateFilter = ($period === 'monthly')
        ? "AND xt.created_at >= DATE_FORMAT(NOW(), '%Y-%m-01 00:00:00') AND xt.created_at < DATE_FORMAT(DATE_ADD(NOW(), INTERVAL 1 MONTH), '%Y-%m-01 00:00:00')"
        : "";

    // Total distinct ranked students
    $countSql = "
        SELECT COUNT(DISTINCT u.user_id)
        FROM users u
        INNER JOIN xp_transactions xt ON u.user_id = xt.user_id $dateFilter
        WHERE u.role = 'student' AND u.account_status = 'active'
    ";
    $totalRanked = (int) $pdo->query($countSql)->fetchColumn();

    // Ranked list with deterministic tie-breaking
    $rankSql = "
        SELECT 
            u.user_id,
            u.name,
            u.department,
            COALESCE(SUM(xt.xp_amount), 0) AS total_xp,
            COUNT(DISTINCT a.event_id) AS events_attended,
            COUNT(DISTINCT ua.achievement_id) AS achievements_unlocked
        FROM users u
        INNER JOIN xp_transactions xt ON u.user_id = xt.user_id $dateFilter
        LEFT JOIN attendance a ON u.user_id = a.user_id AND a.attendance_status = 'present'
        LEFT JOIN user_achievements ua ON u.user_id = ua.user_id
        WHERE u.role = 'student' AND u.account_status = 'active'
        GROUP BY u.user_id, u.name, u.department
        ORDER BY total_xp DESC, events_attended DESC, achievements_unlocked DESC, u.user_id ASC
        LIMIT ? OFFSET ?
    ";

    $stmt = $pdo->prepare($rankSql);
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->bindValue(2, $offset, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $leaderboard = [];
    $rankCounter = $offset + 1;
    foreach ($rows as $r) {
        $leaderboard[] = [
            'rank' => $rankCounter++,
            'user_id' => (int) $r['user_id'],
            'name' => $r['name'],
            'department' => $r['department'],
            'total_xp' => (int) $r['total_xp'],
            'events_attended' => (int) $r['events_attended'],
            'achievements_unlocked' => (int) $r['achievements_unlocked'],
            'is_current_user' => ((int) $r['user_id'] === (int) $user->user_id),
        ];
    }

    // Current user's specific rank
    $currentUserRank = XpHelper::getUserRank($pdo, (int) $user->user_id, $period);
    $currentUserXp = ($period === 'monthly')
        ? XpHelper::getUserMonthlyXp($pdo, (int) $user->user_id)
        : XpHelper::getUserXpBalance($pdo, (int) $user->user_id);

    sendResponse(true, 'Leaderboard retrieved successfully.', [
        'period' => $period,
        'page' => $page,
        'limit' => $limit,
        'total_ranked' => $totalRanked,
        'current_user' => [
            'user_id' => (int) $user->user_id,
            'name' => $user->name,
            'rank' => $currentUserRank,
            'total_xp' => $currentUserXp,
        ],
        'leaderboard' => $leaderboard,
    ]);

} catch (Exception $e) {
    error_log('Error in leaderboard.php: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve leaderboard.', null, 500);
}

<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authorizeRoles(['student', 'organizer', 'admin']);

$page = max(1, filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1);
$limit = min(50, max(1, filter_var($_GET['limit'] ?? 20, FILTER_VALIDATE_INT) ?: 20));
$offset = ($page - 1) * $limit;

try {
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM xp_transactions WHERE user_id = ?");
    $countStmt->execute([$user->user_id]);
    $totalCount = (int) $countStmt->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT xt.id, xt.activity_type, xt.xp_amount, xt.description, xt.created_at,
                xt.event_id, e.title AS event_title
         FROM xp_transactions xt
         LEFT JOIN events e ON xt.event_id = e.event_id
         WHERE xt.user_id = ?
         ORDER BY xt.created_at DESC, xt.id DESC
         LIMIT ? OFFSET ?"
    );
    $stmt->bindValue(1, $user->user_id, PDO::PARAM_INT);
    $stmt->bindValue(2, $limit, PDO::PARAM_INT);
    $stmt->bindValue(3, $offset, PDO::PARAM_INT);
    $stmt->execute();
    $transactions = $stmt->fetchAll(PDO::FETCH_ASSOC);

    sendResponse(true, 'XP transaction history retrieved successfully.', [
        'page' => $page,
        'limit' => $limit,
        'total' => $totalCount,
        'transactions' => $transactions,
    ]);

} catch (Exception $e) {
    error_log('Error in history.php: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve XP history.', null, 500);
}

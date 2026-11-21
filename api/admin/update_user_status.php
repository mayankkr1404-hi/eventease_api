
<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Only POST requests are allowed.', null, 405);
}

$user = authorizeRoles(['admin']);

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    sendResponse(false, 'Invalid JSON request.', null, 400);
}

$targetUserId = filter_var(
    $input['user_id'] ?? null,
    FILTER_VALIDATE_INT
);

$status = strtolower(trim($input['status'] ?? ''));

if (!$targetUserId || $targetUserId < 1) {
    sendResponse(false, 'A valid user ID is required.', null, 400);
}

if (!in_array($status, ['active', 'suspended'], true)) {
    sendResponse(false, 'Status must be active or suspended.', null, 400);
}

if ((int) $targetUserId === (int) $user->user_id) {
    sendResponse(false, 'You cannot change your own account status.', null, 400);
}

try {
    $stmt = $pdo->prepare(
        "SELECT user_id, name, email, role, account_status
         FROM users
         WHERE user_id = ?"
    );

    $stmt->execute([$targetUserId]);
    $targetUser = $stmt->fetch();

    if (!$targetUser) {
        sendResponse(false, 'User not found.', null, 404);
    }

    if ($targetUser['role'] === 'admin') {
        sendResponse(false, 'Administrator accounts cannot be modified here.', null, 403);
    }

    $update = $pdo->prepare(
        "UPDATE users
         SET account_status = ?
         WHERE user_id = ?"
    );

    $update->execute([$status, $targetUserId]);

    sendResponse(
        true,
        'User account status updated successfully.',
        [
            'user_id' => (int) $targetUserId,
            'name' => $targetUser['name'],
            'account_status' => $status
        ]
    );

} catch (PDOException $e) {
    error_log('User status update error: ' . $e->getMessage());
    sendResponse(false, 'Unable to update user status.', null, 500);
}

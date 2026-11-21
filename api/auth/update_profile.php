
<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'PUT') {
    sendResponse(false, 'Only PUT requests are allowed.', null, 405);
}

$user = authenticateUser();

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    sendResponse(false, 'Invalid JSON request.', null, 400);
}

$name = trim($input['name'] ?? '');
$department = trim($input['department'] ?? '');

if ($name === '' || strlen($name) > 100) {
    sendResponse(false, 'Name is required and must not exceed 100 characters.', null, 400);
}

if (strlen($department) > 100) {
    sendResponse(false, 'Department must not exceed 100 characters.', null, 400);
}

try {
    $stmt = $pdo->prepare(
        "UPDATE users
         SET name = ?, department = ?
         WHERE user_id = ? AND account_status = 'active'"
    );

    $stmt->execute([
        $name,
        $department !== '' ? $department : null,
        $user->user_id
    ]);

    if ($stmt->rowCount() === 0) {
        $check = $pdo->prepare(
            "SELECT user_id, account_status
             FROM users
             WHERE user_id = ?"
        );
        $check->execute([$user->user_id]);
        $existing = $check->fetch();

        if (!$existing || $existing['account_status'] !== 'active') {
            sendResponse(false, 'Active user account not found.', null, 404);
        }
    }

    sendResponse(
        true,
        'Profile updated successfully.',
        [
            'name' => $name,
            'department' => $department
        ]
    );

} catch (PDOException $e) {
    error_log('Profile update error: ' . $e->getMessage());
    sendResponse(false, 'Unable to update profile.', null, 500);
}

<?php

require_once __DIR__ . '/../utils/jwt.php';
require_once __DIR__ . '/../utils/response.php';
require_once __DIR__ . '/../config/db.php';

function authenticateUser()
{
    $headers = function_exists('getallheaders') ? getallheaders() : [];

    $authHeader = $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? $headers['Authorization']
        ?? $headers['authorization']
        ?? '';

    if (!preg_match('/^Bearer\s+(\S+)$/i', $authHeader, $matches)) {
        sendResponse(false, 'Authorization token is required.', null, 401);
    }

    $token = $matches[1];
    $tokenUser = verifyToken($token);

    if ($tokenUser === null) {
        sendResponse(false, 'Invalid or expired token.', null, 401);
    }

    // Verify the account against the current database state.
    global $pdo;

    try {
        $stmt = $pdo->prepare(
            "SELECT user_id, name, email, role, department, account_status
             FROM users
             WHERE user_id = ?"
        );

        $stmt->execute([$tokenUser->user_id]);
        $user = $stmt->fetch();

        if (!$user || $user['account_status'] !== 'active') {
            sendResponse(false, 'Your account is inactive or suspended.', null, 403);
        }

        // Use the current database role, not the potentially outdated JWT role.
        return (object) $user;

    } catch (PDOException $e) {
        error_log('Authentication database error: ' . $e->getMessage());
        sendResponse(false, 'Unable to verify your account.', null, 500);
    }
}

function authorizeRoles($allowedRoles)
{
    $user = authenticateUser();

    if (!in_array($user->role, $allowedRoles, true)) {
        sendResponse(
            false,
            'You do not have permission to access this resource.',
            null,
            403
        );
    }

    return $user;
}

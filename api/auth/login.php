<?php

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../utils/jwt.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Only POST requests are allowed.', null, 405);
}

$raw = file_get_contents('php://input');
$input = json_decode($raw, true);

// If the client accidentally sends a JSON string wrapped in quotes, decode again.
if (is_string($input)) {
    $input = json_decode($input, true);
}

if (!is_array($input)) {
    sendResponse(false, 'Invalid JSON request.', null, 400);
}

$email = trim($input['email'] ?? '');
$password = $input['password'] ?? '';

if ($email === '' || $password === '') {
    sendResponse(false, 'Email and password are required.', null, 400);
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    sendResponse(false, 'Please enter a valid email address.', null, 400);
}

try {
    $stmt = $pdo->prepare(
        'SELECT user_id, name, email, password_hash, role, department, account_status
         FROM users
         WHERE email = ?'
    );

    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        sendResponse(false, 'Invalid email or password.', null, 401);
    }

    if ($user['account_status'] !== 'active') {
        sendResponse(false, 'Your account is suspended.', null, 403);
    }

    $token = generateToken($user);

    unset($user['password_hash']);
    unset($user['account_status']);

    sendResponse(
        true,
        'Login successful!',
        [
            'token' => $token,
            'user' => $user
        ]
    );

} catch (PDOException $e) {
    error_log('Login error: ' . $e->getMessage());
    sendResponse(false, 'Login failed. Please try again.', null, 500);
}

<?php
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../utils/response.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Only POST requests are allowed.', null, 405);
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    sendResponse(false, 'Invalid JSON request.', null, 400);
}

$name       = trim($input['name'] ?? '');
$email      = trim($input['email'] ?? '');
$password   = $input['password'] ?? '';
$department = trim($input['department'] ?? '');

if ($name === '' || $email === '' || $password === '' || $department === '') {
    sendResponse(false, 'All fields are required.', null, 400);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    sendResponse(false, 'Invalid email address.', null, 400);
}

// Hash password before storing
$hash = password_hash($password, PASSWORD_BCRYPT);
if ($hash === false) {
    sendResponse(false, 'Failed to hash password.', null, 500);
}

try {
    $stmt = $pdo->prepare(
        'INSERT INTO users (name, email, password_hash, role, department, account_status) VALUES (?, ?, ?, ?, ?, ?)'
    );
    // Default role is student, status active
    $stmt->execute([$name, $email, $hash, 'student', $department, 'active']);
    sendResponse(true, 'Registration successful!', null, 201);
} catch (PDOException $e) {
    if ($e->getCode() == 23000) {
        sendResponse(false, 'Email already registered.', null, 409);
    }
    error_log('Register error: ' . $e->getMessage());
    sendResponse(false, 'Registration failed.', null, 500);
}
?>
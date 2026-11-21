
<?php

require_once __DIR__ . '/../utils/jwt.php';

$testUser = [
    'user_id' => 1,
    'email' => 'test@eventease.com',
    'role' => 'student'
];

$token = generateToken($testUser);
$decoded = verifyToken($token);

if ($decoded !== null) {
    echo "JWT is working successfully!";
} else {
    echo "JWT verification failed!";
}

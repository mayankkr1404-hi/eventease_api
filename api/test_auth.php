
<?php

require_once __DIR__ . '/../utils/cors.php';
require_once __DIR__ . '/../middleware/auth.php';

$user = authenticateUser();

sendResponse(
    true,
    'Authentication successful!',
    [
        'user_id' => $user->user_id,
        'email' => $user->email,
        'role' => $user->role
    ]
);

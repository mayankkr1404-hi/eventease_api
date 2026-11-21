
<?php

require_once __DIR__ . '/../utils/cors.php';
require_once __DIR__ . '/../middleware/auth.php';

$user = authorizeRoles(['admin']);

sendResponse(
    true,
    'Administrator access granted!',
    [
        'user_id' => $user->user_id,
        'email' => $user->email,
        'role' => $user->role
    ]
);

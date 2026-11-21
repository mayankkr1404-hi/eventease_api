<?php

require_once __DIR__ . '/../utils/env_loader.php';

$jwtSecret = env('JWT_SECRET');
if (empty($jwtSecret) || strlen(trim($jwtSecret)) < 32) {
    throw new RuntimeException('JWT_SECRET environment variable is missing or too short (minimum 32 characters required).');
}

return [
    'secret' => $jwtSecret,
    'issuer' => env('JWT_ISSUER', 'http://localhost/eventease_api'),
    'expiry' => (int) env('JWT_EXPIRY', 3600)
];

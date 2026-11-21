<?php

require_once __DIR__ . '/../vendor/autoload.php';

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

$jwtConfig = require __DIR__ . '/../config/jwt.php';

function generateToken($user)
{
    global $jwtConfig;

    $issuedAt = time();

    $payload = [
        'iss' => $jwtConfig['issuer'],
        'iat' => $issuedAt,
        'exp' => $issuedAt + $jwtConfig['expiry'],
        'user_id' => $user['user_id'],
        'email' => $user['email'],
        'role' => $user['role']
    ];

    return JWT::encode($payload, $jwtConfig['secret'], 'HS256');
}

function verifyToken($token)
{
    global $jwtConfig;

    try {
        return JWT::decode(
            $token,
            new Key($jwtConfig['secret'], 'HS256')
        );
    } catch (Exception $e) {
        $prevSecret = env('JWT_SECRET_PREV');
        if (!empty($prevSecret) && strlen(trim($prevSecret)) >= 32) {
            try {
                return JWT::decode(
                    $token,
                    new Key($prevSecret, 'HS256')
                );
            } catch (Exception $prevEx) {
                return null;
            }
        }
        return null;
    }
}

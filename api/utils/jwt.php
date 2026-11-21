<?php
// Minimal JWT generator for the EventEase API (demo purposes).
// In a real app you would use a proper library (e.g., firebase/php-jwt) and sign the token.
function generateToken(array $user): string {
    $payload = [
        'user_id' => $user['user_id'] ?? null,
        'email'   => $user['email'] ?? null,
        'role'    => $user['role'] ?? null,
        'exp'     => time() + 3600, // 1‑hour expiry
    ];
    // Simple base64‑encoded JSON as a placeholder token.
    return base64_encode(json_encode($payload));
}
?>
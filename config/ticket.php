<?php

require_once __DIR__ . '/../utils/env_loader.php';

// Dedicated Secret for EventEase QR Ticket Signatures
// NEVER reuse JWT_SECRET for tickets.
$ticketSecret = env('EVENT_TICKET_SECRET');
if (empty($ticketSecret) || strlen(trim($ticketSecret)) < 32) {
    throw new RuntimeException('EVENT_TICKET_SECRET environment variable is missing or too short (minimum 32 characters required). Refusing fallback to JWT secret.');
}

return [
    'secret' => $ticketSecret,
    'manual_code_prefix' => env('TICKET_CODE_PREFIX', 'EE'),
    'scan_rate_limit_per_minute' => (int) env('TICKET_SCAN_RATE_LIMIT', 20),
];

<?php
require_once 'C:/xampp/htdocs/eventease_api/config/db.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/ticket_helper.php';

echo "=== Testing TicketHelper Direct Unit Methods ===\n";
$code = TicketHelper::generateManualCode();
echo "Generated manual code: $code\n";
assert(str_starts_with($code, 'EE-'), "Code must start with EE-");

$num = TicketHelper::generateTicketNumber();
echo "Generated ticket number: $num\n";
assert(str_starts_with($num, 'TKT-'), "Number must start with TKT-");

$token = TicketHelper::buildQrToken($num, 10, 2, 1, 'test_nonce_12345', TicketHelper::getTicketSecret());
echo "Built QR token (length " . strlen($token) . ")\n";
$decoded = TicketHelper::decodeAndVerifyQrToken($token);
assert($decoded !== null, "Token must decode and verify signature");
assert($decoded['num'] === $num, "Decoded ticket number must match");

// Test tampering
$tampered = base64_encode(str_replace('10', '99', base64_decode($token)));
$tamperedDecoded = TicketHelper::decodeAndVerifyQrToken($tampered);
assert($tamperedDecoded === null, "Tampered token must be rejected");
echo "Tamper resistance verified!\n";

echo "=== All TicketHelper Unit Tests Passed! ===\n";

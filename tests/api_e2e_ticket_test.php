<?php
// End-to-end HTTP API Verification Script for EventEase Tickets & QR Scanning
require_once 'C:/xampp/htdocs/eventease_api/config/db.php';

function apiPost($endpoint, $data = [], $token = null) {
    $ch = curl_init("http://localhost/eventease_api/" . ltrim($endpoint, '/'));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    $headers = ['Content-Type: application/json'];
    if ($token) $headers[] = 'Authorization: Bearer ' . $token;
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $code, 'body' => json_decode($res, true), 'raw' => $res];
}

function apiGet($endpoint, $token = null) {
    $ch = curl_init("http://localhost/eventease_api/" . ltrim($endpoint, '/'));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $headers = [];
    if ($token) $headers[] = 'Authorization: Bearer ' . $token;
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $code, 'body' => json_decode($res, true), 'raw' => $res];
}

echo "=== 1. Login as Student, Organizer, Admin ===\n";
$stuLogin = apiPost('api/auth/login.php', ['email' => 'student1@eventease.test', 'password' => 'EventEase@123']);
assert($stuLogin['status'] === 200, "Student login must succeed");
$stuToken = $stuLogin['body']['data']['token'];
$stuId = (int) $stuLogin['body']['data']['user']['user_id'];

$orgLogin = apiPost('api/auth/login.php', ['email' => 'student2@eventease.test', 'password' => 'Organizer@123']);
assert($orgLogin['status'] === 200, "Organizer login must succeed");
$orgToken = $orgLogin['body']['data']['token'];
$orgId = (int) $orgLogin['body']['data']['user']['user_id'];

$admLogin = apiPost('api/auth/login.php', ['email' => 'admin1@eventease.test', 'password' => 'Admin@123']);
assert($admLogin['status'] === 200, "Admin login must succeed");
$admToken = $admLogin['body']['data']['token'];

echo "=== 2. Create Active Test Event for QR Check-in ===\n";
// Create an event that starts in 10 minutes (registration deadline in 5 mins), ends in 2 hours
// Check-in opens 1 hour before start, so check-in is OPEN now!
$insEvent = $pdo->prepare(
    "INSERT INTO events (organizer_id, category_id, title, description, department, venue, start_time, end_time, registration_deadline, capacity, status)
     VALUES (?, 1, 'Phase 1 Active QR Workshop', 'Testing QR entry', 'CSE', 'Lab 4', DATE_ADD(NOW(), INTERVAL 10 MINUTE), DATE_ADD(NOW(), INTERVAL 2 HOUR), DATE_ADD(NOW(), INTERVAL 5 MINUTE), 10, 'published')"
);
$insEvent->execute([$orgId]);
$testEventId = (int) $pdo->lastInsertId();
echo "Created active test event ID: $testEventId\n";

try {
    echo "=== 3. Register Student & Issue Ticket ===\n";
    $regRes = apiPost('api/registrations/register.php', ['event_id' => $testEventId], $stuToken);
    assert($regRes['status'] === 201, "Registration must return 201");
    assert(!empty($regRes['body']['data']['ticket_number']), "Ticket number must be returned");
    assert(!empty($regRes['body']['data']['qr_token']), "QR token must be returned");
    assert(!empty($regRes['body']['data']['ticket_code']), "Manual ticket code must be returned");

    $qrToken = $regRes['body']['data']['qr_token'];
    $ticketCode = $regRes['body']['data']['ticket_code'];
    echo "Ticket generated: Number={$regRes['body']['data']['ticket_number']}, Code=$ticketCode\n";

    echo "=== 4. Fetch Ticket via my_ticket.php ===\n";
    $myTicket = apiGet("api/tickets/my_ticket.php?event_id=$testEventId", $stuToken);
    assert($myTicket['status'] === 200, "my_ticket.php must return 200");
    assert($myTicket['body']['data']['ticket_code'] === $ticketCode, "Fetched ticket code must match");
    echo "Student successfully retrieved ticket from my_ticket.php.\n";

    echo "=== 5. Organizer Validates QR Token via scan.php ===\n";
    $scanRes = apiPost('api/tickets/scan.php', [
        'event_id' => $testEventId,
        'qr_token' => $qrToken
    ], $orgToken);
    echo "Scan result status: " . $scanRes['status'] . "\n";
    print_r($scanRes['body']);
    assert($scanRes['status'] === 200, "QR scan check-in must succeed with 200");
    assert($scanRes['body']['data']['student_id'] === $stuId, "Checked in student ID must match");

    echo "=== 6. Duplicate Scan Rejection Test ===\n";
    $dupRes = apiPost('api/tickets/scan.php', [
        'event_id' => $testEventId,
        'qr_token' => $qrToken
    ], $orgToken);
    echo "Duplicate scan status: " . $dupRes['status'] . " (Expected 409)\n";
    assert($dupRes['status'] === 409, "Duplicate scan must return 409 Conflict");

    echo "=== 7. Manual Ticket Code Check Rejection (already checked in) ===\n";
    $codeRes = apiPost('api/tickets/scan.php', [
        'event_id' => $testEventId,
        'ticket_code' => $ticketCode
    ], $orgToken);
    echo "Manual code status: " . $codeRes['status'] . " (Expected 409)\n";
    assert($codeRes['status'] === 409, "Manual code scan must also identify duplicate check-in");

    echo "=== 8. Unauthorized Organizer Rejection ===\n";
    $unauthRes = apiPost('api/tickets/scan.php', [
        'event_id' => $testEventId,
        'qr_token' => $qrToken
    ], $stuToken);
    echo "Unauthorized status: " . $unauthRes['status'] . " (Expected 403)\n";
    assert($unauthRes['status'] === 403, "Student must not be allowed to scan");

    echo "=== 9. Invalid Ticket Code Rejection ===\n";
    $invRes = apiPost('api/tickets/scan.php', [
        'event_id' => $testEventId,
        'ticket_code' => 'EE-NONEXIST'
    ], $orgToken);
    echo "Invalid ticket status: " . $invRes['status'] . " (Expected 404)\n";
    assert($invRes['status'] === 404, "Nonexistent ticket code must return 404");

    echo "=== 10. Admin Override Scan Authority ===\n";
    // Admin scanning the test event
    $admScan = apiPost('api/tickets/scan.php', [
        'event_id' => $testEventId,
        'ticket_code' => $ticketCode
    ], $admToken);
    echo "Admin scan status: " . $admScan['status'] . " (Expected 409 duplicate, NOT 403 unauthorized)\n";
    assert($admScan['status'] === 409, "Admin must be authorized to scan any event");

    echo "=== 11. Test Ticket Revocation on Registration Cancellation ===\n";
    // Student cancels registration
    $cancelRes = apiPost('api/registrations/cancel_registration.php', ['event_id' => $testEventId], $stuToken);
    assert($cancelRes['status'] === 200, "Cancellation must succeed");
    echo "Registration cancelled.\n";

    // Verify ticket in DB is revoked
    $revCheck = $pdo->prepare("SELECT status, revoked_reason FROM event_tickets WHERE event_id = ? AND user_id = ? ORDER BY ticket_id DESC LIMIT 1");
    $revCheck->execute([$testEventId, $stuId]);
    $revTicket = $revCheck->fetch();
    echo "Revoked ticket status: {$revTicket['status']}, reason: {$revTicket['revoked_reason']}\n";
    assert($revTicket['status'] === 'revoked', "Ticket must be marked revoked upon cancellation");

    // Scan revoked ticket -> rejected
    $scanRevoked = apiPost('api/tickets/scan.php', [
        'event_id' => $testEventId,
        'ticket_code' => $ticketCode
    ], $orgToken);
    echo "Scan revoked status: " . $scanRevoked['status'] . " (Expected 400)\n";
    assert($scanRevoked['status'] === 400, "Scanning revoked ticket must be rejected with 400");

    echo "\n>>> ALL 11 END-TO-END TICKET SCENARIOS PASSED WITH 100% SUCCESS! <<<\n";
} finally {
    // Clean up test data safely
    $pdo->prepare("DELETE FROM ticket_scan_logs WHERE event_id = ?")->execute([$testEventId]);
    $pdo->prepare("DELETE FROM attendance WHERE event_id = ?")->execute([$testEventId]);
    $pdo->prepare("DELETE FROM event_tickets WHERE event_id = ?")->execute([$testEventId]);
    $pdo->prepare("DELETE FROM registrations WHERE event_id = ?")->execute([$testEventId]);
    $pdo->prepare("DELETE FROM events WHERE event_id = ?")->execute([$testEventId]);
    echo "Test event cleaned up safely.\n";
}

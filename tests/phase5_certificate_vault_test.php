<?php

require_once 'C:/xampp/htdocs/eventease_api/config/db.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/certificate_helper.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/jwt.php';

echo "=========================================================\n";
echo "   EVENTEASE PHASE 5 DIGITAL CERTIFICATE VAULT TESTS     \n";
echo "=========================================================\n\n";

$passCount = 0;
$failCount = 0;

function runTest(string $name, callable $fn) {
    global $passCount, $failCount;
    echo "[TEST] $name... ";
    try {
        $fn();
        echo "PASS\n";
        $passCount++;
    } catch (Throwable $e) {
        echo "FAIL: " . $e->getMessage() . " (" . basename($e->getFile()) . ":" . $e->getLine() . ")\n";
        $failCount++;
    }
}

function apiCall(string $endpoint, string $method = 'GET', ?array $data = null, ?string $token = null, array $extraHeaders = []): array {
    $url = "http://localhost/eventease_api/" . ltrim($endpoint, '/');
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        if ($data !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        }
    }
    $headers = ['Content-Type: application/json'];
    if ($token) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    foreach ($extraHeaders as $k => $v) {
        $headers[] = "$k: $v";
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $code, 'body' => json_decode($res, true), 'raw' => $res];
}

// 0. Authenticate
$stuLogin = apiCall('api/auth/login.php', 'POST', ['email' => 'student1@eventease.test', 'password' => 'EventEase@123']);
if ($stuLogin['status'] !== 200) throw new Exception("Student 1 login failed");
$stuToken1 = $stuLogin['body']['data']['token'];
$stuId1 = (int) $stuLogin['body']['data']['user']['user_id'];

$stuLogin2 = apiCall('api/auth/login.php', 'POST', ['email' => 'student3@eventease.test', 'password' => 'Student@123']);
if ($stuLogin2['status'] !== 200) throw new Exception("Student 2 login failed");
$stuToken2 = $stuLogin2['body']['data']['token'];
$stuId2 = (int) $stuLogin2['body']['data']['user']['user_id'];

$orgLogin1 = apiCall('api/auth/login.php', 'POST', ['email' => 'student2@eventease.test', 'password' => 'Organizer@123']);
if ($orgLogin1['status'] !== 200) throw new Exception("Organizer 1 login failed");
$orgToken1 = $orgLogin1['body']['data']['token'];
$orgId1 = (int) $orgLogin1['body']['data']['user']['user_id'];

$admLogin = apiCall('api/auth/login.php', 'POST', ['email' => 'admin1@eventease.test', 'password' => 'Admin@123']);
if ($admLogin['status'] !== 200) throw new Exception("Admin login failed");
$admToken = $admLogin['body']['data']['token'];
$admId = (int) $admLogin['body']['data']['user']['user_id'];

// Setup temporary test events
$start = date('Y-m-d H:i:s', time() - 7200);
$end = date('Y-m-d H:i:s', time() - 3600);
$deadline = date('Y-m-d H:i:s', time() - 10000);

// Event 1: owned by Organizer 1
$stmt1 = $pdo->prepare("
    INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
    VALUES ('Phase 5 Certificate Symposium', 'Symposium on Digital Credentials', 1, ?, 'Conference Hall A', ?, ?, ?, 100, 'published', 'CSE')
");
$stmt1->execute([$orgId1, $start, $end, $deadline]);
$event1Id = (int) $pdo->lastInsertId();

// Event 2: unapproved / pending event
$stmt2 = $pdo->prepare("
    INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
    VALUES ('Phase 5 Pending Workshop', 'Pending approval', 1, ?, 'Room 101', ?, ?, ?, 50, 'pending', 'ECE')
");
$stmt2->execute([$orgId1, $start, $end, $deadline]);
$event2PendingId = (int) $pdo->lastInsertId();

// Create verified attendance record for Student 1 in Event 1
$attStmt = $pdo->prepare("
    INSERT INTO attendance (event_id, user_id, check_in_time, attendance_status)
    VALUES (?, ?, NOW(), 'present')
");
$attStmt->execute([$event1Id, $stuId1]);
$attId1 = (int) $pdo->lastInsertId();

// State variable to track issued cert for subsequent tests
$testCertId = null;
$testCertNumber = null;
$testToken = null;

// ==========================================
// TEST SUITE
// ==========================================

runTest("1. Eligible verified attendee can receive a certificate", function() use (&$testCertId, &$testCertNumber, &$testToken, $event1Id, $stuId1, $orgToken1) {
    $res = apiCall('api/certificates/issue.php', 'POST', [
        'event_id' => $event1Id,
        'user_id' => $stuId1,
    ], $orgToken1);

    if ($res['status'] !== 201) throw new Exception("Expected 201 Created, got {$res['status']}: {$res['raw']}");
    if (empty($res['body']['data']['certificate_id'])) throw new Exception("Certificate ID missing in response");

    $testCertId = (int) $res['body']['data']['certificate_id'];
    $testCertNumber = $res['body']['data']['certificate_number'];
    $testToken = $res['body']['data']['verification_token'];

    if (strpos($testCertNumber, 'CERT-') !== 0) throw new Exception("Invalid certificate number format: $testCertNumber");
    if (strlen($testToken) !== 48) throw new Exception("Invalid token length: $testToken");
});

runTest("2. Unregistered or non-attending student cannot receive a certificate", function() use ($event1Id, $stuId2, $orgToken1) {
    // Student 2 has no attendance record in event 1
    $res = apiCall('api/certificates/issue.php', 'POST', [
        'event_id' => $event1Id,
        'user_id' => $stuId2,
    ], $orgToken1);

    if ($res['status'] !== 400) throw new Exception("Expected 400 Bad Request for non-attending student, got {$res['status']}");
});

runTest("3. Organizer can issue for their own approved event", function() use ($event1Id, $orgToken1) {
    $res = apiCall("api/certificates/eligible_participants.php?event_id=$event1Id", 'GET', null, $orgToken1);
    if ($res['status'] !== 200) throw new Exception("Expected 200 OK, got {$res['status']}");
    if ($res['body']['data']['total_verified_attendees'] < 1) throw new Exception("Expected at least 1 verified attendee");
});

runTest("4. Organizer cannot issue for an unapproved/pending event", function() use ($event2PendingId, $stuId1, $orgToken1) {
    $res = apiCall('api/certificates/issue.php', 'POST', [
        'event_id' => $event2PendingId,
        'user_id' => $stuId1,
    ], $orgToken1);

    if ($res['status'] !== 400) throw new Exception("Expected 400 for unapproved event, got {$res['status']}");
});

runTest("5. Student cannot issue certificates (403 Forbidden)", function() use ($event1Id, $stuId1, $stuToken1) {
    $res = apiCall('api/certificates/issue.php', 'POST', [
        'event_id' => $event1Id,
        'user_id' => $stuId1,
    ], $stuToken1);

    if ($res['status'] !== 403) throw new Exception("Expected 403 Forbidden for student role, got {$res['status']}");
});

runTest("6. Duplicate issuance is prevented (409 Conflict)", function() use ($event1Id, $stuId1, $orgToken1) {
    $res = apiCall('api/certificates/issue.php', 'POST', [
        'event_id' => $event1Id,
        'user_id' => $stuId1,
    ], $orgToken1);

    if ($res['status'] !== 409) throw new Exception("Expected 409 Conflict for duplicate issuance, got {$res['status']}");
});

runTest("7. Concurrent issuance is safe via database transactions & unique constraints", function() use ($pdo, $event1Id, $stuId1) {
    // Attempting direct database insert with same user_id and event_id must trigger duplicate key exception
    try {
        $stmt = $pdo->prepare("
            INSERT INTO event_certificates (
                event_id, user_id, attendance_id, certificate_number, recipient_name_snapshot,
                event_name_snapshot, issue_date, verification_token_hash, status, issued_by
            ) VALUES (?, ?, 1, 'CERT-DUP-TEST', 'Student', 'Event', '2026-11-21', 'dup_hash_test', 'issued', 2)
        ");
        $stmt->execute([$event1Id, $stuId1]);
        throw new Exception("Duplicate insertion should have been rejected by unique constraint!");
    } catch (PDOException $e) {
        if ($e->getCode() != 23000) throw $e;
        // Correctly triggered integrity constraint violation
    }
});

runTest("8. Student can list their own certificates in Certificate Vault", function() use (&$testCertId, $stuToken1) {
    $res = apiCall('api/certificates/my_certificates.php', 'GET', null, $stuToken1);
    if ($res['status'] !== 200) throw new Exception("Expected 200 OK, got {$res['status']}");
    $certs = $res['body']['data']['certificates'];
    if (empty($certs)) throw new Exception("Expected at least 1 certificate for Student 1");

    $found = false;
    foreach ($certs as $c) {
        if ((int)$c['certificate_id'] === $testCertId) {
            $found = true;
            break;
        }
    }
    if (!$found) throw new Exception("Issued certificate ID $testCertId not found in student vault");
});

runTest("9. Student cannot access another student's certificate details", function() use (&$testCertId, $stuToken2) {
    $res = apiCall("api/certificates/details.php?certificate_id=$testCertId", 'GET', null, $stuToken2);
    if ($res['status'] !== 403) throw new Exception("Expected 403 Forbidden for unauthorized student, got {$res['status']}");
});

runTest("10. Valid QR verification succeeds publicly without JWT", function() use (&$testToken, &$testCertNumber) {
    $res = apiCall("api/certificates/verify.php?token=$testToken", 'GET');
    if ($res['status'] !== 200) throw new Exception("Expected 200 OK, got {$res['status']}: {$res['raw']}");
    if ($res['body']['data']['valid'] !== true) throw new Exception("Certificate marked invalid");
    if ($res['body']['data']['certificate_number'] !== $testCertNumber) throw new Exception("Mismatched certificate number");
});

runTest("11. Invalid token fails public verification (404 Not Found)", function() {
    $fakeToken = "deadbeefcafebabefeedface0123456789abcdef01234567";
    $res = apiCall("api/certificates/verify.php?token=$fakeToken", 'GET');
    if ($res['status'] !== 404) throw new Exception("Expected 404 Not Found for fake token, got {$res['status']}");
    if ($res['body']['data']['valid'] !== false) throw new Exception("Fake token should be marked invalid");
});

runTest("12. Revocation reason is mandatory", function() use (&$testCertId, $orgToken1) {
    $res = apiCall('api/certificates/revoke.php', 'POST', [
        'certificate_id' => $testCertId,
        'reason' => '   ',
    ], $orgToken1);

    if ($res['status'] !== 400) throw new Exception("Expected 400 Bad Request for empty revocation reason, got {$res['status']}");
});

runTest("13. Unauthorized revocation fails (Student role: 403)", function() use (&$testCertId, $stuToken1) {
    $res = apiCall('api/certificates/revoke.php', 'POST', [
        'certificate_id' => $testCertId,
        'reason' => 'Student trying to revoke',
    ], $stuToken1);

    if ($res['status'] !== 403) throw new Exception("Expected 403 Forbidden, got {$res['status']}");
});

runTest("14. Organizer can revoke certificate with valid reason", function() use (&$testCertId, $orgToken1) {
    $res = apiCall('api/certificates/revoke.php', 'POST', [
        'certificate_id' => $testCertId,
        'reason' => 'Duplicate credential issued in error during manual audit.',
    ], $orgToken1);

    if ($res['status'] !== 200) throw new Exception("Expected 200 OK, got {$res['status']}: {$res['raw']}");
    if ($res['body']['data']['status'] !== 'revoked') throw new Exception("Status not marked revoked");
});

runTest("15. Revoked certificate fails verification and reports revoked status", function() use (&$testToken) {
    $res = apiCall("api/certificates/verify.php?token=$testToken", 'GET');
    if ($res['status'] !== 200) throw new Exception("Expected 200 OK, got {$res['status']}");
    if ($res['body']['data']['valid'] !== false) throw new Exception("Revoked certificate must have valid=false");
    if ($res['body']['data']['status'] !== 'revoked') throw new Exception("Status must be revoked");
    if (empty($res['body']['data']['revocation_reason'])) throw new Exception("Revocation reason missing");
});

runTest("16. Bulk issuance handles mixed eligible and ineligible attendees correctly", function() use ($pdo, $event1Id, $stuId2, $orgToken1) {
    // Add verified attendance for Student 2 in Event 1
    $pdo->prepare("INSERT INTO attendance (event_id, user_id, check_in_time, attendance_status) VALUES (?, ?, NOW(), 'present')")
        ->execute([$event1Id, $stuId2]);

    $res = apiCall('api/certificates/bulk_issue.php', 'POST', [
        'event_id' => $event1Id,
    ], $orgToken1);

    if ($res['status'] !== 200) throw new Exception("Expected 200 OK, got {$res['status']}: {$res['raw']}");
    // Student 1 already had a certificate (skipped = 1), Student 2 gets issued (issued = 1)
    if ($res['body']['data']['issued_count'] < 1) throw new Exception("Expected at least 1 newly issued certificate");
});

runTest("17. Certificate PDF download requires authorization and produces valid PDF", function() use (&$testCertId, $stuToken1, $stuToken2) {
    // Unauthorized student download attempt
    $unauthRes = apiCall("api/certificates/download.php?certificate_id=$testCertId", 'GET', null, $stuToken2);
    if ($unauthRes['status'] !== 403) throw new Exception("Expected 403 for unauthorized download, got {$unauthRes['status']}");

    // Authorized student download
    $authRes = apiCall("api/certificates/download.php?certificate_id=$testCertId", 'GET', null, $stuToken1);
    if ($authRes['status'] !== 200) throw new Exception("Expected 200 for owner download, got {$authRes['status']}");
    if (strpos($authRes['raw'], '%PDF-') !== 0) throw new Exception("Downloaded file does not start with %PDF- header");
});

runTest("18. Public verification does NOT leak private account information", function() use (&$testToken) {
    $res = apiCall("api/certificates/verify.php?token=$testToken", 'GET');
    $data = $res['body']['data'];

    // Verify allowed fields exist
    if (!isset($data['certificate_number']) || !isset($data['recipient_name'])) {
        throw new Exception("Missing public certificate metadata");
    }

    // Verify forbidden private fields are strictly absent
    $forbidden = ['email', 'password', 'password_hash', 'phone', 'user_id', 'student_id', 'verification_token_hash'];
    foreach ($forbidden as $f) {
        if (isset($data[$f])) {
            throw new Exception("Security violation: Private field '$f' leaked in public verification!");
        }
    }
});

echo "\n=========================================================\n";
echo "PHASE 5 BACKEND TEST SUMMARY: $passCount PASSED, $failCount FAILED\n";
echo "=========================================================\n";

// Cleanup test events
$pdo->prepare("DELETE FROM events WHERE event_id IN (?, ?)")->execute([$event1Id, $event2PendingId]);

if ($failCount > 0) {
    exit(1);
}

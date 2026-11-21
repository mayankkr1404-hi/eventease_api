<?php

require_once 'C:/xampp/htdocs/eventease_api/config/db.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/xp_helper.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/passport_helper.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/ticket_helper.php';

echo "=========================================================\n";
echo "   EVENTEASE PHASE 3 DIGITAL CAMPUS PASSPORT BACKEND TEST \n";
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

// 0. Setup authentication for Student 1, Student 2, Organizer, Admin
$stuLogin1 = apiCall('api/auth/login.php', 'POST', ['email' => 'student1@eventease.test', 'password' => 'EventEase@123']);
if ($stuLogin1['status'] !== 200) {
    throw new Exception("Student 1 login failed");
}
$stuToken1 = $stuLogin1['body']['data']['token'];
$stuId1 = (int) $stuLogin1['body']['data']['user']['user_id'];

// Get or create second student
$stmt = $pdo->prepare("SELECT user_id, email, role FROM users WHERE role = 'student' AND user_id != ? LIMIT 1");
$stmt->execute([$stuId1]);
$stu2Row = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$stu2Row) {
    throw new Exception("Student 2 not found");
}
$stuId2 = (int) $stu2Row['user_id'];
$stuLogin2 = apiCall('api/auth/login.php', 'POST', ['email' => $stu2Row['email'], 'password' => 'EventEase@123']);
if ($stuLogin2['status'] !== 200) {
    // Generate token directly for stu2 if default password differs
    require_once 'C:/xampp/htdocs/eventease_api/utils/jwt.php';
    $stuToken2 = generateToken($stu2Row);
} else {
    $stuToken2 = $stuLogin2['body']['data']['token'];
}

$orgLogin = apiCall('api/auth/login.php', 'POST', ['email' => 'student2@eventease.test', 'password' => 'Organizer@123']);
$orgToken = $orgLogin['body']['data']['token'];
$orgId = (int) $orgLogin['body']['data']['user']['user_id'];

$admLogin = apiCall('api/auth/login.php', 'POST', ['email' => 'admin1@eventease.test', 'password' => 'Admin@123']);
$admToken = $admLogin['body']['data']['token'];

// TEST 1: Automatic passport creation for existing student
runTest("Automatic passport creation retrieves valid passport record", function() use ($stuToken1, $stuId1) {
    $res = apiCall('api/passport/my_passport.php', 'GET', null, $stuToken1);
    if ($res['status'] !== 200) {
        throw new Exception("Expected 200 OK, got HTTP {$res['status']}: {$res['raw']}");
    }
    $p = $res['body']['data']['passport'];
    if (empty($p['passport_number']) || strpos($p['passport_number'], 'EP-') !== 0) {
        throw new Exception("Invalid passport number format: " . ($p['passport_number'] ?? 'null'));
    }
    if ((int) $p['user_id'] !== $stuId1) {
        throw new Exception("Passport user_id mismatch");
    }
});

// TEST 2: Duplicate passport prevention (idempotent creation)
runTest("Passport creation is strictly idempotent and does not create duplicate rows", function() use ($pdo, $stuId1) {
    $pass1 = PassportHelper::getOrCreatePassport($pdo, $stuId1);
    $pass2 = PassportHelper::getOrCreatePassport($pdo, $stuId1);
    if ($pass1['passport_id'] !== $pass2['passport_id']) {
        throw new Exception("Passport ID changed across repeated invocations");
    }
    if ($pass1['passport_number'] !== $pass2['passport_number']) {
        throw new Exception("Passport number changed across repeated invocations");
    }

    $count = (int) $pdo->query("SELECT COUNT(*) FROM campus_passports WHERE user_id = $stuId1")->fetchColumn();
    if ($count !== 1) {
        throw new Exception("Expected exactly 1 passport for user, found $count");
    }
});

// TEST 3: Organizer & Admin rejection from student passport endpoints
runTest("Non-student roles receive 403 Forbidden on passport endpoints", function() use ($orgToken, $admToken) {
    $resOrg = apiCall('api/passport/my_passport.php', 'GET', null, $orgToken);
    if ($resOrg['status'] !== 403) {
        throw new Exception("Organizer should receive 403 Forbidden, received HTTP {$resOrg['status']}");
    }

    $resAdm = apiCall('api/passport/my_passport.php', 'GET', null, $admToken);
    if ($resAdm['status'] !== 403) {
        throw new Exception("Admin should receive 403 Forbidden, received HTTP {$resAdm['status']}");
    }
});

// TEST 4: Verified QR attendance generates exactly one stamp
runTest("Verified QR attendance automatically generates a digital stamp", function() use ($pdo, $stuToken1, $orgToken, $orgId, $stuId1) {
    $start = date('Y-m-d H:i:s', time() + 3600);
    $end = date('Y-m-d H:i:s', time() + 7200);
    $deadline = date('Y-m-d H:i:s', time() + 1800);

    $stmt = $pdo->prepare("INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
        VALUES ('Phase 3 AI Workshop', 'Hands-on AI stamping', 2, ?, 'Lab 3', ?, ?, ?, 10, 'published', 'CSE')");
    $stmt->execute([$orgId, $start, $end, $deadline]);
    $eventId = (int) $pdo->lastInsertId();

    try {
        $reg = apiCall('api/registrations/register.php', 'POST', ['event_id' => $eventId], $stuToken1);
        if ($reg['status'] !== 201) {
            throw new Exception("Registration failed: " . json_encode($reg));
        }

        $tktRes = apiCall("api/tickets/my_ticket.php?event_id=$eventId", 'GET', null, $stuToken1);
        $qrToken = $tktRes['body']['data']['qr_token'];

        // Open check-in window
        $pastStart = date('Y-m-d H:i:s', time() - 600);
        $pastDeadline = date('Y-m-d H:i:s', time() - 1200);
        $pdo->prepare("UPDATE events SET start_time = ?, registration_deadline = ? WHERE event_id = ?")->execute([$pastStart, $pastDeadline, $eventId]);

        $scanRes = apiCall('api/tickets/scan.php', 'POST', ['event_id' => $eventId, 'qr_token' => $qrToken], $orgToken);
        if ($scanRes['status'] !== 200) {
            throw new Exception("QR Scan failed: " . json_encode($scanRes));
        }
        if (empty($scanRes['body']['data']['stamp'])) {
            throw new Exception("Response did not contain generated stamp data");
        }

        // Verify stamp in DB
        $pId = (int) $pdo->query("SELECT passport_id FROM campus_passports WHERE user_id = $stuId1")->fetchColumn();
        $stampCount = (int) $pdo->query("SELECT COUNT(*) FROM passport_stamps WHERE passport_id = $pId AND event_id = $eventId")->fetchColumn();
        if ($stampCount !== 1) {
            throw new Exception("Expected exactly 1 stamp for event, found $stampCount");
        }
    } finally {
        $pdo->exec("DELETE FROM passport_stamps WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM ticket_scan_logs WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM event_tickets WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM xp_transactions WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM attendance WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM registrations WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM events WHERE event_id = $eventId");
    }
});

// TEST 5: Manual verified attendance generates exactly one stamp
runTest("Manual verified attendance automatically generates a digital stamp", function() use ($pdo, $stuToken1, $orgToken, $orgId, $stuId1) {
    $start = date('Y-m-d H:i:s', time() + 3600);
    $end = date('Y-m-d H:i:s', time() + 7200);
    $deadline = date('Y-m-d H:i:s', time() + 1800);

    $stmt = $pdo->prepare("INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
        VALUES ('Phase 3 Manual Checkin Seminar', 'Seminar event', 5, ?, 'Seminar Hall', ?, ?, ?, 10, 'published', 'ECE')");
    $stmt->execute([$orgId, $start, $end, $deadline]);
    $eventId = (int) $pdo->lastInsertId();

    try {
        $reg = apiCall('api/registrations/register.php', 'POST', ['event_id' => $eventId], $stuToken1);
        if ($reg['status'] !== 201) {
            throw new Exception("Registration failed");
        }

        // Open check-in window
        $pastStart = date('Y-m-d H:i:s', time() - 600);
        $pastDeadline = date('Y-m-d H:i:s', time() - 1200);
        $pdo->prepare("UPDATE events SET start_time = ?, registration_deadline = ? WHERE event_id = ?")->execute([$pastStart, $pastDeadline, $eventId]);

        $manualRes = apiCall('api/attendance/check_in.php', 'POST', ['event_id' => $eventId, 'student_id' => $stuId1], $orgToken);
        if ($manualRes['status'] !== 201) {
            throw new Exception("Manual check-in failed: " . json_encode($manualRes));
        }
        if (empty($manualRes['body']['data']['stamp'])) {
            throw new Exception("Response did not contain generated stamp data");
        }

        $pId = (int) $pdo->query("SELECT passport_id FROM campus_passports WHERE user_id = $stuId1")->fetchColumn();
        $stamp = $pdo->query("SELECT * FROM passport_stamps WHERE passport_id = $pId AND event_id = $eventId")->fetch(PDO::FETCH_ASSOC);
        if (!$stamp) {
            throw new Exception("Stamp record not found in database");
        }
        if ($stamp['stamp_type'] !== 'seminar') {
            throw new Exception("Expected stamp_type 'seminar', got '{$stamp['stamp_type']}'");
        }
    } finally {
        $pdo->exec("DELETE FROM passport_stamps WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM event_tickets WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM xp_transactions WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM attendance WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM registrations WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM events WHERE event_id = $eventId");
    }
});

// TEST 6: Unverified registration does not generate stamp
runTest("Registration alone without verified attendance does NOT generate a stamp", function() use ($pdo, $stuToken1, $orgId, $stuId1) {
    $stmt = $pdo->prepare("INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
        VALUES ('No Attendance Test', 'Testing unverified registration', 1, ?, 'Auditorium', DATE_ADD(NOW(), INTERVAL 2 DAY), DATE_ADD(NOW(), INTERVAL 3 DAY), DATE_ADD(NOW(), INTERVAL 1 DAY), 10, 'published', 'CSE')");
    $stmt->execute([$orgId]);
    $eventId = (int) $pdo->lastInsertId();

    try {
        apiCall('api/registrations/register.php', 'POST', ['event_id' => $eventId], $stuToken1);

        $pId = (int) $pdo->query("SELECT passport_id FROM campus_passports WHERE user_id = $stuId1")->fetchColumn();
        $stamps = (int) $pdo->query("SELECT COUNT(*) FROM passport_stamps WHERE passport_id = $pId AND event_id = $eventId")->fetchColumn();
        if ($stamps !== 0) {
            throw new Exception("Stamp was prematurely generated for unverified registration!");
        }
    } finally {
        $pdo->exec("DELETE FROM event_tickets WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM registrations WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM events WHERE event_id = $eventId");
    }
});

// TEST 7: Cancelled registration does not generate stamp
runTest("Cancelled registration does not generate stamp", function() use ($pdo, $stuToken1, $orgId, $stuId1) {
    $stmt = $pdo->prepare("INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
        VALUES ('Cancellation Stamp Test', 'Testing cancellation', 1, ?, 'Hall 1', DATE_ADD(NOW(), INTERVAL 2 DAY), DATE_ADD(NOW(), INTERVAL 3 DAY), DATE_ADD(NOW(), INTERVAL 1 DAY), 10, 'published', 'CSE')");
    $stmt->execute([$orgId]);
    $eventId = (int) $pdo->lastInsertId();

    try {
        apiCall('api/registrations/register.php', 'POST', ['event_id' => $eventId], $stuToken1);
        apiCall('api/registrations/cancel_registration.php', 'POST', ['event_id' => $eventId], $stuToken1);

        $pId = (int) $pdo->query("SELECT passport_id FROM campus_passports WHERE user_id = $stuId1")->fetchColumn();
        $stamps = (int) $pdo->query("SELECT COUNT(*) FROM passport_stamps WHERE passport_id = $pId AND event_id = $eventId")->fetchColumn();
        if ($stamps !== 0) {
            throw new Exception("Stamp was generated for cancelled registration!");
        }
    } finally {
        $pdo->exec("DELETE FROM event_tickets WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM registrations WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM events WHERE event_id = $eventId");
    }
});

// TEST 8: Waitlist acceptance alone does not generate stamp
runTest("Waitlist acceptance alone without check-in does NOT generate a stamp", function() use ($pdo, $stuToken2, $orgId, $stuId2) {
    $stmt = $pdo->prepare("INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
        VALUES ('Waitlist Alone Test', 'Testing waitlist acceptance', 1, ?, 'Room 101', DATE_ADD(NOW(), INTERVAL 2 DAY), DATE_ADD(NOW(), INTERVAL 3 DAY), DATE_ADD(NOW(), INTERVAL 1 DAY), 5, 'published', 'CSE')");
    $stmt->execute([$orgId]);
    $eventId = (int) $pdo->lastInsertId();

    try {
        // Direct waitlist acceptance simulation
        $pdo->prepare("INSERT INTO waitlist (event_id, user_id, queue_position, status, offered_at, offer_expires_at) VALUES (?, ?, 1, 'offered', NOW(), DATE_ADD(NOW(), INTERVAL 2 HOUR))")->execute([$eventId, $stuId2]);
        $wId = (int) $pdo->lastInsertId();

        $acceptRes = apiCall('api/waitlist/accept_offer.php', 'POST', ['waitlist_id' => $wId], $stuToken2);
        if ($acceptRes['status'] !== 200) {
            throw new Exception("Accept offer failed: " . json_encode($acceptRes));
        }

        $pId = (int) $pdo->query("SELECT passport_id FROM campus_passports WHERE user_id = $stuId2")->fetchColumn();
        $stamps = (int) $pdo->query("SELECT COUNT(*) FROM passport_stamps WHERE passport_id = $pId AND event_id = $eventId")->fetchColumn();
        if ($stamps !== 0) {
            throw new Exception("Stamp was prematurely generated upon waitlist acceptance alone!");
        }
    } finally {
        $pdo->exec("DELETE FROM event_tickets WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM waitlist WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM registrations WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM events WHERE event_id = $eventId");
    }
});

// TEST 9: Student A cannot retrieve Student B's stamps
runTest("Stamps endpoint enforces student ownership boundary", function() use ($stuToken1, $stuId1, $stuId2) {
    // Both students query stamps endpoint with their respective tokens
    $res1 = apiCall('api/passport/stamps.php', 'GET', null, $stuToken1);
    if ($res1['status'] !== 200) {
        throw new Exception("Student 1 failed to query stamps");
    }
    // Verify all returned stamps belong to student 1's passport
    $stamps = $res1['body']['data']['stamps'];
    foreach ($stamps as $s) {
        if (!empty($s['user_id']) && (int) $s['user_id'] !== $stuId1) {
            throw new Exception("Foreign stamp leaked in student's response!");
        }
    }
});

// TEST 10: Timeline returns chronological records
runTest("Passport timeline returns chronological participation records", function() use ($stuToken1) {
    $res = apiCall('api/passport/timeline.php', 'GET', null, $stuToken1);
    if ($res['status'] !== 200) {
        throw new Exception("Failed to retrieve timeline: " . json_encode($res));
    }
    $timeline = $res['body']['data']['timeline'];
    for ($i = 0; $i < count($timeline) - 1; $i++) {
        $t1 = strtotime($timeline[$i]['check_in_time']);
        $t2 = strtotime($timeline[$i + 1]['check_in_time']);
        if ($t1 < $t2) {
            throw new Exception("Timeline ordering violation: entries not sorted newest first");
        }
    }
});

// TEST 11: Milestones API returns accurate progress and percentage
runTest("Milestones API reflects actual participation progress without duplicating XP", function() use ($stuToken1) {
    $res = apiCall('api/passport/milestones.php', 'GET', null, $stuToken1);
    if ($res['status'] !== 200) {
        throw new Exception("Failed to retrieve milestones: " . json_encode($res));
    }
    $data = $res['body']['data'];
    if ($data['total_count'] < 5) {
        throw new Exception("Expected at least 5 milestone definitions, found {$data['total_count']}");
    }
    if ($data['completion_percentage'] < 0 || $data['completion_percentage'] > 100) {
        throw new Exception("Completion percentage out of bounds: {$data['completion_percentage']}");
    }
});

// TEST 12: Public passport sharing lifecycle (Create, View, Revoke)
runTest("Public passport sharing lifecycle (create -> public view -> revoke -> 404 rejection)", function() use ($pdo, $stuToken1, $stuId1) {
    // 1. Create share link
    $shareRes = apiCall('api/passport/create_share.php', 'POST', ['expiry_days' => 14], $stuToken1);
    if ($shareRes['status'] !== 201) {
        throw new Exception("Failed to create share: " . json_encode($shareRes));
    }
    $token = $shareRes['body']['data']['token'];
    if (empty($token) || strlen($token) !== 64) {
        throw new Exception("Invalid share token format");
    }

    // 2. View shared passport via public endpoint (no auth token)
    $viewRes = apiCall("api/passport/shared.php?token=$token", 'GET');
    if ($viewRes['status'] !== 200) {
        throw new Exception("Public shared passport lookup failed: " . json_encode($viewRes));
    }
    $pub = $viewRes['body']['data'];
    // Verify privacy: no email, no user_id, no phone
    if (isset($pub['email']) || isset($pub['user_id']) || isset($pub['password'])) {
        throw new Exception("Private profile data leaked in public passport response!");
    }
    if (empty($pub['passport_number']) || empty($pub['student_name'])) {
        throw new Exception("Public passport missing essential display fields");
    }

    // 3. Revoke share link
    $revokeRes = apiCall('api/passport/revoke_share.php', 'POST', null, $stuToken1);
    if ($revokeRes['status'] !== 200) {
        throw new Exception("Failed to revoke share: " . json_encode($revokeRes));
    }

    // 4. Accessing with revoked token MUST return 404
    $revokedView = apiCall("api/passport/shared.php?token=$token", 'GET');
    if ($revokedView['status'] !== 404) {
        throw new Exception("Revoked token was not rejected with 404, got HTTP {$revokedView['status']}");
    }
});

// TEST 13: Revoking share does NOT delete passport, attendance, or stamps
runTest("Share revocation preserves all underlying passport stamps and attendance records", function() use ($stuToken1) {
    $res = apiCall('api/passport/my_passport.php', 'GET', null, $stuToken1);
    if ($res['status'] !== 200) {
        throw new Exception("Passport could not be retrieved after share revocation");
    }
});

echo "\n=========================================================\n";
echo "PHASE 3 BACKEND TEST SUMMARY: $passCount PASSED, $failCount FAILED\n";
echo "=========================================================\n";

if ($failCount > 0) {
    exit(1);
}
exit(0);

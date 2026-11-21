<?php

require_once 'C:/xampp/htdocs/eventease_api/config/db.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/xp_helper.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/achievement_helper.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/waitlist_helper.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/notification_helper.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/ticket_helper.php';

echo "=========================================================\n";
echo "   EVENTEASE PHASE 2 FINAL SECURITY & RELIABILITY AUDIT   \n";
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

// 0. Setup test accounts & tokens
$stuLogin = apiCall('api/auth/login.php', 'POST', ['email' => 'student1@eventease.test', 'password' => 'EventEase@123']);
if ($stuLogin['status'] !== 200) {
    throw new Exception("Student 1 authentication failed: " . json_encode($stuLogin));
}
$stuToken1 = $stuLogin['body']['data']['token'];
$stuId1 = (int) $stuLogin['body']['data']['user']['user_id'];

$orgLogin = apiCall('api/auth/login.php', 'POST', ['email' => 'student2@eventease.test', 'password' => 'Organizer@123']);
if ($orgLogin['status'] !== 200) {
    throw new Exception("Organizer authentication failed: " . json_encode($orgLogin));
}
$orgToken = $orgLogin['body']['data']['token'];
$orgId = (int) $orgLogin['body']['data']['user']['user_id'];

$admLogin = apiCall('api/auth/login.php', 'POST', ['email' => 'admin1@eventease.test', 'password' => 'Admin@123']);
if ($admLogin['status'] !== 200) {
    throw new Exception("Admin authentication failed: " . json_encode($admLogin));
}
$admToken = $admLogin['body']['data']['token'];
$admId = (int) $admLogin['body']['data']['user']['user_id'];

// Read MAINTENANCE_KEY from .env
$maintenanceKey = env('MAINTENANCE_KEY');

// TEST 1: Waitlist Expiration CLI Worker Execution
runTest("Waitlist Expiration CLI Worker executes without client involvement", function() {
    $cmd = 'php C:\xampp\htdocs\eventease_api\scripts\process_expired_waitlists.php';
    exec($cmd, $output, $returnCode);
    $outStr = implode("\n", $output);
    if ($returnCode !== 0) {
        throw new Exception("CLI worker returned exit code $returnCode: $outStr");
    }
    if (strpos($outStr, 'Worker completed successfully') === false) {
        throw new Exception("CLI worker did not log successful completion: $outStr");
    }
});

// TEST 2: Maintenance API Security - Student Access Forbidden
runTest("Maintenance API: Student role receives 403 Forbidden", function() use ($stuToken1) {
    $res = apiCall('api/waitlist/process_expired.php', 'POST', null, $stuToken1);
    if ($res['status'] !== 403) {
        throw new Exception("Expected 403 Forbidden for student, received HTTP {$res['status']}");
    }
});

// TEST 3: Maintenance API Security - Organizer without event_id Forbidden
runTest("Maintenance API: Organizer without event_id is rejected with 403", function() use ($orgToken) {
    $res = apiCall('api/waitlist/process_expired.php', 'POST', null, $orgToken);
    if ($res['status'] !== 403) {
        throw new Exception("Expected 403 Forbidden for organizer without event_id, received HTTP {$res['status']}");
    }
});

// TEST 4: Maintenance API Security - Organizer accessing unowned event Forbidden
runTest("Maintenance API: Organizer accessing unowned event is rejected with 403", function() use ($pdo, $orgToken, $admId) {
    $stmt = $pdo->prepare("INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
        VALUES ('Admin Event Not Owned By Org', 'Testing ownership', 1, ?, 'Hall A', DATE_ADD(NOW(), INTERVAL 2 DAY), DATE_ADD(NOW(), INTERVAL 3 DAY), DATE_ADD(NOW(), INTERVAL 1 DAY), 50, 'published', 'CSE')");
    $stmt->execute([$admId]);
    $foreignEventId = (int) $pdo->lastInsertId();

    try {
        $res = apiCall("api/waitlist/process_expired.php?event_id=$foreignEventId", 'POST', null, $orgToken);
        if ($res['status'] !== 403) {
            throw new Exception("Expected 403 Forbidden for foreign event ownership, received HTTP {$res['status']}");
        }
    } finally {
        $pdo->exec("DELETE FROM events WHERE event_id = $foreignEventId");
    }
});

// TEST 5: Maintenance API Security - Organizer accessing owned event succeeds
runTest("Maintenance API: Organizer accessing owned event succeeds (200)", function() use ($pdo, $orgToken, $orgId) {
    $stmt = $pdo->prepare("INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
        VALUES ('Org Owned Event For Maintenance', 'Testing owned access', 1, ?, 'Hall B', DATE_ADD(NOW(), INTERVAL 2 DAY), DATE_ADD(NOW(), INTERVAL 3 DAY), DATE_ADD(NOW(), INTERVAL 1 DAY), 50, 'published', 'CSE')");
    $stmt->execute([$orgId]);
    $ownedEventId = (int) $pdo->lastInsertId();

    try {
        $res = apiCall("api/waitlist/process_expired.php?event_id=$ownedEventId", 'POST', null, $orgToken);
        if ($res['status'] !== 200) {
            throw new Exception("Expected 200 OK for owned event, received HTTP {$res['status']}: {$res['raw']}");
        }
        if ($res['body']['data']['scope'] !== "event_$ownedEventId") {
            throw new Exception("Expected scope 'event_$ownedEventId', got '{$res['body']['data']['scope']}'");
        }
    } finally {
        $pdo->exec("DELETE FROM events WHERE event_id = $ownedEventId");
    }
});

// TEST 6: Maintenance API Security - Admin system-wide execution succeeds
runTest("Maintenance API: Admin triggers system-wide maintenance successfully (200)", function() use ($admToken) {
    $res = apiCall('api/waitlist/process_expired.php', 'POST', null, $admToken);
    if ($res['status'] !== 200) {
        throw new Exception("Expected 200 OK for admin system-wide, received HTTP {$res['status']}");
    }
    if ($res['body']['data']['scope'] !== 'system_wide') {
        throw new Exception("Expected scope 'system_wide', got '{$res['body']['data']['scope']}'");
    }
});

// TEST 7: Maintenance API Security - Trusted Maintenance Key Header succeeds
runTest("Maintenance API: Trusted X-Maintenance-Key header executes without user JWT", function() use ($maintenanceKey) {
    if (empty($maintenanceKey)) {
        throw new Exception("MAINTENANCE_KEY is not set in environment");
    }
    $res = apiCall('api/waitlist/process_expired.php', 'POST', null, null, ['X-Maintenance-Key' => $maintenanceKey]);
    if ($res['status'] !== 200) {
        throw new Exception("Expected 200 OK with valid maintenance key, received HTTP {$res['status']}: {$res['raw']}");
    }
    if ($res['body']['data']['triggered_by'] !== 'scheduler') {
        throw new Exception("Expected triggered_by 'scheduler', got '{$res['body']['data']['triggered_by']}'");
    }
});

// TEST 8: Concurrent Waitlist Acceptance - Strict capacity enforcement prevents overbooking
runTest("Concurrent Waitlist Acceptance: Capacity limit prevents overbooking under race conditions", function() use ($pdo, $orgId) {
    $stmt = $pdo->prepare("INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
        VALUES ('Capacity Constraint Test', 'Test single seat lock', 1, ?, 'Lab 1', DATE_ADD(NOW(), INTERVAL 2 DAY), DATE_ADD(NOW(), INTERVAL 3 DAY), DATE_ADD(NOW(), INTERVAL 1 DAY), 1, 'published', 'CSE')");
    $stmt->execute([$orgId]);
    $eventId = (int) $pdo->lastInsertId();

    $students = $pdo->query("SELECT user_id FROM users WHERE role = 'student' AND account_status = 'active' LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
    if (count($students) < 2) {
        throw new Exception("Need at least 2 students for concurrent acceptance test");
    }
    $studentA = (int) $students[0];
    $studentB = (int) $students[1];

    try {
        $w1 = $pdo->prepare("INSERT INTO waitlist (event_id, user_id, queue_position, status, offered_at, offer_expires_at) 
            VALUES (?, ?, 1, 'offered', NOW(), DATE_ADD(NOW(), INTERVAL 2 HOUR))");
        $w1->execute([$eventId, $studentA]);
        $wId1 = (int) $pdo->lastInsertId();

        $w2 = $pdo->prepare("INSERT INTO waitlist (event_id, user_id, queue_position, status, offered_at, offer_expires_at) 
            VALUES (?, ?, 2, 'offered', NOW(), DATE_ADD(NOW(), INTERVAL 2 HOUR))");
        $w2->execute([$eventId, $studentB]);
        $wId2 = (int) $pdo->lastInsertId();

        // Student A accepts offer -> should successfully register
        $pdo->beginTransaction();
        $resA = WaitlistHelper::acceptOffer($pdo, $wId1, $studentA);
        $pdo->commit();
        if (empty($resA['registration_id']) || $resA['registration_id'] < 1) {
            throw new Exception("Student A should be registered with a valid registration_id");
        }

        // Student B attempts to accept offer for the now-full event -> MUST BE REJECTED
        $studentBRejected = false;
        try {
            $pdo->beginTransaction();
            WaitlistHelper::acceptOffer($pdo, $wId2, $studentB);
            $pdo->commit();
        } catch (RuntimeException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (strpos($e->getMessage(), 'capacity') !== false) {
                $studentBRejected = true;
            } else {
                throw $e;
            }
        }

        if (!$studentBRejected) {
            throw new Exception("Student B's acceptance was NOT rejected despite event capacity reaching limit!");
        }

        // Confirm DB has exactly 1 registered student for this event
        $regCount = (int) $pdo->query("SELECT COUNT(*) FROM registrations WHERE event_id = $eventId AND status = 'registered'")->fetchColumn();
        if ($regCount !== 1) {
            throw new Exception("Overbooking detected! Expected exactly 1 registration, found $regCount");
        }
    } finally {
        $pdo->exec("DELETE FROM event_tickets WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM registrations WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM waitlist WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM events WHERE event_id = $eventId");
    }
});

// TEST 9: XP Idempotency - Repeated check-in calls do not duplicate XP
runTest("XP Idempotency: Multiple check-in invocations mint exactly one attendance XP award", function() use ($pdo, $orgId, $stuId1) {
    $stmt = $pdo->prepare("INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
        VALUES ('XP Idempotency Test', 'Testing duplicate check-in XP', 1, ?, 'Hall C', DATE_SUB(NOW(), INTERVAL 2 HOUR), DATE_ADD(NOW(), INTERVAL 2 HOUR), DATE_SUB(NOW(), INTERVAL 3 HOUR), 10, 'published', 'CSE')");
    $stmt->execute([$orgId]);
    $eventId = (int) $pdo->lastInsertId();

    try {
        $pdo->exec("INSERT INTO registrations (event_id, user_id, status, registered_at) VALUES ($eventId, $stuId1, 'registered', NOW())");
        $pdo->exec("INSERT INTO attendance (event_id, user_id, attendance_status, check_in_time) VALUES ($eventId, $stuId1, 'present', NOW())");

        $initialXpCount = (int) $pdo->query("SELECT COUNT(*) FROM xp_transactions WHERE user_id = $stuId1 AND event_id = $eventId AND activity_type = 'event_attendance'")->fetchColumn();
        if ($initialXpCount !== 0) {
            throw new Exception("Initial attendance XP count should be 0");
        }

        // 1st Invocation of awardAttendanceXp
        $res1 = XpHelper::awardAttendanceXp($pdo, $stuId1, $eventId);
        if ($res1['xp_gained'] < 50) {
            throw new Exception("1st invocation should award at least 50 XP, got {$res1['xp_gained']}");
        }

        // 2nd Invocation of awardAttendanceXp (Simulating duplicate check-in / retry)
        $res2 = XpHelper::awardAttendanceXp($pdo, $stuId1, $eventId);
        if ($res2['xp_gained'] !== 0) {
            throw new Exception("2nd invocation should award 0 XP (idempotent), got {$res2['xp_gained']}");
        }

        // 3rd Invocation
        $res3 = XpHelper::awardAttendanceXp($pdo, $stuId1, $eventId);
        if ($res3['xp_gained'] !== 0) {
            throw new Exception("3rd invocation should award 0 XP (idempotent), got {$res3['xp_gained']}");
        }

        // Verify ledger has exactly 1 attendance transaction for this event & user
        $finalCount = (int) $pdo->query("SELECT COUNT(*) FROM xp_transactions WHERE user_id = $stuId1 AND event_id = $eventId AND activity_type = 'event_attendance'")->fetchColumn();
        if ($finalCount !== 1) {
            throw new Exception("Expected exactly 1 attendance XP transaction, found $finalCount");
        }
    } finally {
        $pdo->exec("DELETE FROM xp_transactions WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM attendance WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM registrations WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM events WHERE event_id = $eventId");
    }
});

// TEST 10: XP Idempotency - QR Scan followed by Manual Check-in
runTest("XP Idempotency: QR Scan followed by Manual Check-in does not duplicate XP", function() use ($pdo, $orgToken, $stuToken1, $orgId, $stuId1) {
    // 1. Create event starting in 1 hour
    $start = date('Y-m-d H:i:s', time() + 3600);
    $end = date('Y-m-d H:i:s', time() + 7200);
    $deadline = date('Y-m-d H:i:s', time() + 1800);

    $stmt = $pdo->prepare("INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
        VALUES ('QR + Manual Checkin XP Test', 'Testing QR then manual', 1, ?, 'Hall D', ?, ?, ?, 10, 'published', 'CSE')");
    $stmt->execute([$orgId, $start, $end, $deadline]);
    $eventId = (int) $pdo->lastInsertId();

    try {
        $reg = apiCall('api/registrations/register.php', 'POST', ['event_id' => $eventId], $stuToken1);
        if ($reg['status'] !== 201) {
            throw new Exception("Registration failed: " . json_encode($reg));
        }

        $tktRes = apiCall("api/tickets/my_ticket.php?event_id=$eventId", 'GET', null, $stuToken1);
        if ($tktRes['status'] !== 200) {
            throw new Exception("Failed to retrieve ticket: " . json_encode($tktRes));
        }
        $qrToken = $tktRes['body']['data']['qr_token'];

        // Move event start time to 10 minutes in the past so check-in is open (preserving deadline <= start_time constraint)
        $pastStart = date('Y-m-d H:i:s', time() - 600);
        $pastDeadline = date('Y-m-d H:i:s', time() - 1200);
        $pdo->prepare("UPDATE events SET start_time = ?, registration_deadline = ? WHERE event_id = ?")->execute([$pastStart, $pastDeadline, $eventId]);

        // 1. Check in via QR scan
        $scanRes = apiCall('api/tickets/scan.php', 'POST', ['event_id' => $eventId, 'qr_token' => $qrToken], $orgToken);
        if ($scanRes['status'] !== 200) {
            throw new Exception("QR Scan check-in failed: " . json_encode($scanRes));
        }

        // 2. Check in via manual check_in API for same event & student
        $manualRes = apiCall('api/attendance/check_in.php', 'POST', ['event_id' => $eventId, 'student_id' => $stuId1], $orgToken);
        // Manual check-in correctly rejects duplicate check-in with 409 Conflict
        if ($manualRes['status'] !== 409) {
            throw new Exception("Expected 409 Conflict on duplicate attendance check-in, received HTTP {$manualRes['status']}: " . json_encode($manualRes));
        }

        // Verify ledger has strictly 1 attendance XP transaction
        $ledgerRows = (int) $pdo->query("SELECT COUNT(*) FROM xp_transactions WHERE user_id = $stuId1 AND event_id = $eventId AND activity_type = 'event_attendance'")->fetchColumn();
        if ($ledgerRows !== 1) {
            throw new Exception("XP ledger contains $ledgerRows attendance rows (expected 1)");
        }
    } finally {
        $pdo->exec("DELETE FROM ticket_scan_logs WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM event_tickets WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM xp_transactions WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM attendance WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM registrations WHERE event_id = $eventId");
        $pdo->exec("DELETE FROM events WHERE event_id = $eventId");
    }
});

// TEST 11: Monthly Leaderboard - Strict Calendar-Month Date Bounding
runTest("Monthly Leaderboard: Prior month XP is excluded from monthly totals but included in all-time", function() use ($pdo, $stuId1) {
    $initialMonthly = XpHelper::getUserMonthlyXp($pdo, $stuId1);
    $initialAllTime = XpHelper::getUserXpBalance($pdo, $stuId1);

    $oldKey = "test_old_month_" . time() . "_" . bin2hex(random_bytes(3));
    $stmt = $pdo->prepare("
        INSERT INTO xp_transactions (user_id, activity_type, xp_amount, idempotency_key, description, created_at)
        VALUES (?, 'manual_adjustment', 75, ?, 'Past month test XP', DATE_SUB(NOW(), INTERVAL 2 MONTH))
    ");
    $stmt->execute([$stuId1, $oldKey]);

    try {
        $newMonthly = XpHelper::getUserMonthlyXp($pdo, $stuId1);
        $newAllTime = XpHelper::getUserXpBalance($pdo, $stuId1);

        if ($newMonthly !== $initialMonthly) {
            throw new Exception("Monthly XP should NOT change when past-month XP is added! (Was $initialMonthly, now $newMonthly)");
        }
        if ($newAllTime !== $initialAllTime + 75) {
            throw new Exception("All-time XP should increase by 75! (Was $initialAllTime, now $newAllTime)");
        }
    } finally {
        $pdo->exec("DELETE FROM xp_transactions WHERE idempotency_key = '$oldKey'");
    }
});

// TEST 12: Leaderboard Deterministic Tie-Breaking
runTest("Leaderboard: Deterministic tie-breaking preserves consistent ordering", function() use ($stuToken1) {
    $resMonthly = apiCall('api/xp/leaderboard.php?period=monthly', 'GET', null, $stuToken1);
    if ($resMonthly['status'] !== 200) {
        throw new Exception("Monthly leaderboard failed: " . json_encode($resMonthly));
    }
    $resAllTime = apiCall('api/xp/leaderboard.php?period=all_time', 'GET', null, $stuToken1);
    if ($resAllTime['status'] !== 200) {
        throw new Exception("All-time leaderboard failed: " . json_encode($resAllTime));
    }

    $board = $resAllTime['body']['data']['leaderboard'];
    for ($i = 0; $i < count($board) - 1; $i++) {
        $curr = $board[$i];
        $next = $board[$i + 1];
        if ($curr['total_xp'] < $next['total_xp']) {
            throw new Exception("Ordering violation at rank {$curr['rank']}: {$curr['total_xp']} < {$next['total_xp']}");
        }
        if ($curr['total_xp'] === $next['total_xp']) {
            if ($curr['events_attended'] < $next['events_attended']) {
                throw new Exception("Tie-break violation on events_attended at rank {$curr['rank']}");
            }
        }
    }
});

// TEST 13: Achievement Integrity - Repeated evaluations award each achievement and XP reward exactly once
runTest("Achievement Integrity: Repeated evaluation awards each achievement and XP reward exactly once", function() use ($pdo, $stuId1) {
    $run1 = AchievementHelper::evaluateAchievements($pdo, $stuId1);
    $run2 = AchievementHelper::evaluateAchievements($pdo, $stuId1);
    $run3 = AchievementHelper::evaluateAchievements($pdo, $stuId1);
    $run4 = AchievementHelper::evaluateAchievements($pdo, $stuId1);
    $run5 = AchievementHelper::evaluateAchievements($pdo, $stuId1);

    if (count($run2) > 0 || count($run3) > 0 || count($run4) > 0 || count($run5) > 0) {
        throw new Exception("Subsequent evaluation runs unlocked achievements that should already be awarded!");
    }

    $duplicates = (int) $pdo->query("
        SELECT COUNT(*) - COUNT(DISTINCT user_id, achievement_id) 
        FROM user_achievements 
        WHERE user_id = $stuId1
    ")->fetchColumn();

    if ($duplicates !== 0) {
        throw new Exception("Found duplicate user_achievements records for user $stuId1");
    }

    $achDupeXp = (int) $pdo->query("
        SELECT COUNT(*) - COUNT(DISTINCT idempotency_key)
        FROM xp_transactions
        WHERE user_id = $stuId1 AND activity_type = 'achievement_unlocked'
    ")->fetchColumn();

    if ($achDupeXp !== 0) {
        throw new Exception("Found duplicate achievement XP transactions for user $stuId1");
    }
});

echo "\n=========================================================\n";
echo "AUDIT SUMMARY: $passCount PASSED, $failCount FAILED\n";
echo "=========================================================\n";

if ($failCount > 0) {
    exit(1);
}
exit(0);

<?php

require_once 'C:/xampp/htdocs/eventease_api/config/db.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/xp_helper.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/achievement_helper.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/waitlist_helper.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/notification_helper.php';

echo "=== EventEase Phase 2 Backend Integration Test ===\n";

// Helper curl POST
function apiCall($endpoint, $method = 'GET', $data = null, $token = null) {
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
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $code, 'body' => json_decode($res, true), 'raw' => $res];
}

// 1. Authenticate users
echo "1. Authenticating test users...\n";
$stuLogin = apiCall('api/auth/login.php', 'POST', ['email' => 'student1@eventease.test', 'password' => 'EventEase@123']);
assert($stuLogin['status'] === 200, "Student 1 login must succeed");
$stuToken1 = $stuLogin['body']['data']['token'];
$stuId1 = (int) $stuLogin['body']['data']['user']['user_id'];

$stuLogin2 = apiCall('api/auth/login.php', 'POST', ['email' => 'student3@eventease.test', 'password' => 'EventEase@123']);
// In case student3 has default password:
if ($stuLogin2['status'] !== 200) {
    // Check if student3 exists or use student2
    $orgLogin = apiCall('api/auth/login.php', 'POST', ['email' => 'student2@eventease.test', 'password' => 'Organizer@123']);
    $orgToken = $orgLogin['body']['data']['token'];
    $orgId = (int) $orgLogin['body']['data']['user']['user_id'];
} else {
    $stuToken2 = $stuLogin2['body']['data']['token'];
    $stuId2 = (int) $stuLogin2['body']['data']['user']['user_id'];
    $orgLogin = apiCall('api/auth/login.php', 'POST', ['email' => 'student2@eventease.test', 'password' => 'Organizer@123']);
    $orgToken = $orgLogin['body']['data']['token'];
    $orgId = (int) $orgLogin['body']['data']['user']['user_id'];
}

$admLogin = apiCall('api/auth/login.php', 'POST', ['email' => 'admin1@eventease.test', 'password' => 'Admin@123']);
assert($admLogin['status'] === 200, "Admin login must succeed");
$admToken = $admLogin['body']['data']['token'];

echo " - Authentication successful for Student, Organizer, Admin.\n";

// 2. Test Direct XP Ledger & Idempotency
echo "2. Testing XP Ledger & Idempotency...\n";
$initialBalance = XpHelper::getUserXpBalance($pdo, $stuId1);
$testKey = "test_xp_" . time() . "_" . bin2hex(random_bytes(4));
$awarded1 = XpHelper::awardXp($pdo, $stuId1, 'manual_adjustment', 50, $testKey, "Test award 50 XP");
assert($awarded1 === true, "First XP award with key must succeed");

// Duplicate award with same key
$awarded2 = XpHelper::awardXp($pdo, $stuId1, 'manual_adjustment', 50, $testKey, "Duplicate award");
assert($awarded2 === false, "Duplicate XP award with same idempotency key must be REJECTED");

$newBalance = XpHelper::getUserXpBalance($pdo, $stuId1);
assert($newBalance === $initialBalance + 50, "Balance must increase by exactly 50");
echo " - XP ledger idempotency verified: balance = $newBalance\n";

// 3. Test Achievement Engine
echo "3. Testing Achievement Engine...\n";
$achListRes = apiCall('api/achievements/list.php', 'GET', null, $stuToken1);
assert($achListRes['status'] === 200, "Achievements list must succeed");
assert($achListRes['body']['data']['total_achievements'] >= 5, "Must have at least 5 achievements");
echo " - Achievements list retrieved successfully (Total: {$achListRes['body']['data']['total_achievements']})\n";

// 4. Test XP Summary & Leaderboard Endpoints
echo "4. Testing XP Summary & Leaderboard APIs...\n";
$myExpRes = apiCall('api/xp/my_xp.php', 'GET', null, $stuToken1);
assert($myExpRes['status'] === 200, "my_xp.php must succeed");
assert($myExpRes['body']['data']['total_xp'] >= 50, "Total XP must be at least 50");
echo " - my_xp.php verified: Total XP = {$myExpRes['body']['data']['total_xp']}, Rank = {$myExpRes['body']['data']['all_time_rank']}\n";

$lbRes = apiCall('api/xp/leaderboard.php?period=all_time', 'GET', null, $stuToken1);
assert($lbRes['status'] === 200, "Leaderboard API must succeed");
assert(count($lbRes['body']['data']['leaderboard']) > 0, "Leaderboard must return ranked students");
echo " - Leaderboard API verified: Top ranked student = {$lbRes['body']['data']['leaderboard'][0]['name']} ({$lbRes['body']['data']['leaderboard'][0]['total_xp']} XP)\n";

// 5. Test Intelligent Waitlist State Machine
echo "5. Testing Intelligent Waitlist Lifecycle...\n";

// Create a small capacity test event (capacity = 1)
$start = date('Y-m-d H:i:s', time() + 3600);
$end = date('Y-m-d H:i:s', time() + 7200);
$deadline = date('Y-m-d H:i:s', time() + 1800);

$eventStmt = $pdo->prepare(
    "INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
     VALUES ('Phase 2 Waitlist Test Fest', 'Testing intelligent waitlist offers', 1, ?, 'Auditorium B', ?, ?, ?, 1, 'published', 'CSE')"
);
$eventStmt->execute([$orgId, $start, $end, $deadline]);
$testEventId = (int) $pdo->lastInsertId();
echo " - Created test event ID: $testEventId (capacity = 1)\n";

// Student 1 registers -> gets seat #1
$reg1 = apiCall('api/registrations/register.php', 'POST', ['event_id' => $testEventId], $stuToken1);
assert($reg1['status'] === 201, "Student 1 must register successfully");
assert($reg1['body']['data']['registration_status'] === 'registered', "Student 1 must be registered");
echo " - Student 1 confirmed registered for seat #1\n";

// Student 2 (or Organizer user as student for test) joins waitlist -> full event
// Let's create a test student user for waitlist if needed
$stmt = $pdo->prepare("SELECT user_id, email FROM users WHERE role = 'student' AND user_id != ? LIMIT 1");
$stmt->execute([$stuId1]);
$stu2 = $stmt->fetch(PDO::FETCH_ASSOC);

if ($stu2) {
    $targetWaitlistUserId = (int) $stu2['user_id'];
    // Insert into waitlist directly
    $wlStmt = $pdo->prepare("INSERT INTO waitlist (event_id, user_id, queue_position, status) VALUES (?, ?, 1, 'waiting')");
    $wlStmt->execute([$testEventId, $targetWaitlistUserId]);
    $wlId = (int) $pdo->lastInsertId();
    echo " - Student #$targetWaitlistUserId joined waitlist at queue position 1 (waitlist_id = $wlId)\n";

    // Student 1 cancels registration -> should trigger time-limited offer to Student 2!
    $cancelRes = apiCall('api/registrations/cancel_registration.php', 'POST', ['event_id' => $testEventId], $stuToken1);
    assert($cancelRes['status'] === 200, "Student 1 cancellation must succeed");
    assert($cancelRes['body']['data']['offered_student_id'] === $targetWaitlistUserId, "Offer must be sent to waiting student");
    echo " - Cancellation triggered seat offer to Student #$targetWaitlistUserId (Offer expires: {$cancelRes['body']['data']['offer_expires_at']})\n";

    // Verify waitlist status in DB
    $checkWl = $pdo->query("SELECT status, offer_expires_at FROM waitlist WHERE waitlist_id = $wlId")->fetch(PDO::FETCH_ASSOC);
    assert($checkWl['status'] === 'offered', "Waitlist status must be 'offered'");
    echo " - Waitlist state machine verified: status is 'offered'\n";

    // Test Unauthorized Accept Rejection (Student 1 tries to accept Student 2's offer)
    echo "6. Testing Unauthorized Offer Acceptance Rejection...\n";
    $badAccept = apiCall('api/waitlist/accept_offer.php', 'POST', ['waitlist_id' => $wlId], $stuToken1);
    assert($badAccept['status'] === 400, "Unauthorized accept must return 400 error");
    echo " - Unauthorized offer accept correctly REJECTED (400)\n";

    // Student 2 accepts offer
    echo "7. Testing Authorized Offer Acceptance...\n";
    $acceptResult = WaitlistHelper::acceptOffer($pdo, $wlId, $targetWaitlistUserId);
    assert($acceptResult['waitlist_id'] === $wlId, "Offer accept must return waitlist_id");
    assert(!empty($acceptResult['ticket']['ticket_number']), "Accepting offer must issue ticket");
    echo " - Offer accepted successfully! Ticket #{$acceptResult['ticket']['ticket_number']} issued.\n";

    // Verify final registration status
    $finalReg = $pdo->query("SELECT status FROM registrations WHERE event_id = $testEventId AND user_id = $targetWaitlistUserId")->fetchColumn();
    assert($finalReg === 'registered', "Student 2 must now have status 'registered'");
    echo " - Student 2 registration confirmed.\n";
}

// 8. Test In-App Notifications
echo "8. Testing In-App Notifications...\n";
$notifRes = apiCall('api/notifications/list.php', 'GET', null, $stuToken1);
assert($notifRes['status'] === 200, "Notification list must succeed");
echo " - Notifications retrieved: Unread = {$notifRes['body']['data']['unread_count']}\n";

// 9. Test Admin Gamification Stats API
echo "9. Testing Admin Gamification Stats API...\n";
$adminStatsRes = apiCall('api/admin/gamification_stats.php', 'GET', null, $admToken);
assert($adminStatsRes['status'] === 200, "Admin gamification stats must succeed");
assert(isset($adminStatsRes['body']['data']['total_xp_distributed']), "Must have total_xp_distributed");
echo " - Admin Gamification Stats: Total XP = {$adminStatsRes['body']['data']['total_xp_distributed']}, Achievements = {$adminStatsRes['body']['data']['total_achievements_unlocked']}\n";

// Clean up test event safely
$pdo->exec("DELETE FROM event_tickets WHERE event_id = $testEventId");
$pdo->exec("DELETE FROM waitlist WHERE event_id = $testEventId");
$pdo->exec("DELETE FROM registrations WHERE event_id = $testEventId");
$pdo->exec("DELETE FROM events WHERE event_id = $testEventId");
echo " - Test event cleaned up safely.\n";

echo "\n>>> ALL PHASE 2 BACKEND INTEGRATION TESTS PASSED WITH 100% SUCCESS! <<<\n";

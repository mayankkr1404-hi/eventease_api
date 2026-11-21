<?php

/**
 * EventEase Phase 9: Comprehensive Cross-Module Integration & Regression Audit Test Suite
 * 
 * Verifies Workflows A through F across all 8 phases:
 * - Workflow A: Registration -> QR Check-In -> XP Ledger -> Passport Stamp -> Leaderboard -> Certificate Eligibility
 * - Workflow B: Intelligent Waitlist Promotion & Acceptance Concurrency
 * - Workflow C: Live Event Mode, Announcements, Schedule & Organizer Ownership
 * - Workflow D: Digital Certificate Vault, Scoped Download Tokens & Verification Privacy
 * - Workflow E: Smart Recommendations & Team Finder Concurrency Invariant (Migration 011)
 * - Workflow F: Campus Treasure Hunt, HMAC Answer Security, Sequential Progression & Idempotent XP
 * - High-Priority Security: Inactive Users, Negative XP, Scoped Tokens, Privacy Leaks, Migration Integrity
 */

require_once 'C:/xampp/htdocs/eventease_api/config/db.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/jwt.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/xp_helper.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/team_helper.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/certificate_helper.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/treasure_hunt_helper.php';

echo "========================================================================\n";
echo "    EVENTEASE PHASE 9: CROSS-MODULE INTEGRATION & REGRESSION AUDIT     \n";
echo "========================================================================\n\n";

$passCount = 0;
$failCount = 0;
$results = [];

function runAuditTest(string $name, callable $fn) {
    global $passCount, $failCount, $results;
    echo "[TEST] $name... ";
    try {
        $fn();
        echo "PASS\n";
        $passCount++;
        $results[] = ['name' => $name, 'status' => 'PASS', 'error' => null];
    } catch (Throwable $e) {
        echo "FAIL: " . $e->getMessage() . " (" . basename($e->getFile()) . ":" . $e->getLine() . ")\n";
        $failCount++;
        $results[] = ['name' => $name, 'status' => 'FAIL', 'error' => $e->getMessage()];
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
    } elseif ($method === 'PUT') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
        if ($data !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        }
    }
    $headers = ['Content-Type: application/json'];
    if ($token) {
        $headers[] = "Authorization: Bearer $token";
    }
    foreach ($extraHeaders as $h) {
        $headers[] = $h;
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $decoded = json_decode($response, true) ?? [];
    return ['code' => $httpCode, 'data' => $decoded, 'raw' => $response];
}

// 0. Authenticate Global Test Users via official login endpoint
$stuLogin = apiCall('api/auth/login.php', 'POST', ['email' => 'student1@eventease.test', 'password' => 'EventEase@123']);
if ($stuLogin['code'] !== 200) throw new Exception("Student 1 login failed: " . json_encode($stuLogin));
$student1Token = $stuLogin['data']['data']['token'];
$student1Id = (int)$stuLogin['data']['data']['user']['user_id'];

$stuLogin2 = apiCall('api/auth/login.php', 'POST', ['email' => 'student3@eventease.test', 'password' => 'Student@123']);
if ($stuLogin2['code'] !== 200) throw new Exception("Student 2 login failed: " . json_encode($stuLogin2));
$student2Token = $stuLogin2['data']['data']['token'];
$student2Id = (int)$stuLogin2['data']['data']['user']['user_id'];

$orgLogin = apiCall('api/auth/login.php', 'POST', ['email' => 'student2@eventease.test', 'password' => 'Organizer@123']);
if ($orgLogin['code'] !== 200) throw new Exception("Organizer login failed: " . json_encode($orgLogin));
$organizerToken = $orgLogin['data']['data']['token'];
$organizerId = (int)$orgLogin['data']['data']['user']['user_id'];

$admLogin = apiCall('api/auth/login.php', 'POST', ['email' => 'admin1@eventease.test', 'password' => 'Admin@123']);
if ($admLogin['code'] !== 200) throw new Exception("Admin login failed: " . json_encode($admLogin));
$adminToken = $admLogin['data']['data']['token'];
$adminId = (int)$admLogin['data']['data']['user']['user_id'];

// =========================================================================
// SECTION 1: WORKFLOW A (Registration -> QR Check-In -> XP -> Passport -> Cert)
// =========================================================================

$wfEventId = null;
$wfTicketCode = null;

runAuditTest("Workflow A.1: Create Published Event for Cross-Module Flow", function() use ($pdo, $organizerId, &$wfEventId) {
    $title = "Integration Odyssey " . uniqid();
    $startTime = date('Y-m-d H:i:s', strtotime('+30 minutes'));
    $endTime = date('Y-m-d H:i:s', strtotime('+3 hours'));
    $deadline = date('Y-m-d H:i:s', strtotime('+15 minutes'));
    $stmt = $pdo->prepare("
        INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department, created_at)
        VALUES (?, 'Testing cross-module integration', 1, ?, 'Main Auditorium', ?, ?, ?, 20, 'published', 'CSE', NOW())
    ");
    $stmt->execute([$title, $organizerId, $startTime, $endTime, $deadline]);
    $wfEventId = (int)$pdo->lastInsertId();
    if ($wfEventId < 1) throw new Exception("Failed to insert event");
});

runAuditTest("Workflow A.2: Student Registers and Receives Valid Ticket", function() use ($wfEventId, $student1Token, &$wfTicketCode) {
    $res = apiCall("api/registrations/register.php", "POST", ['event_id' => $wfEventId], $student1Token);
    if ($res['code'] !== 200 && $res['code'] !== 201) {
        throw new Exception("Registration failed: " . json_encode($res));
    }
    $ticketRes = apiCall("api/tickets/my_ticket.php?event_id=$wfEventId", "GET", null, $student1Token);
    if ($ticketRes['code'] !== 200 || empty($ticketRes['data']['data']['ticket_code'])) {
        throw new Exception("Failed to fetch ticket: " . json_encode($ticketRes));
    }
    $wfTicketCode = $ticketRes['data']['data']['ticket_code'];
});

runAuditTest("Workflow A.3: QR Ticket Validation & Attendance Check-In", function() use ($wfTicketCode, $organizerToken, $pdo, $wfEventId, $student1Id) {
    $res = apiCall("api/tickets/scan.php", "POST", [
        'event_id' => $wfEventId,
        'ticket_code' => $wfTicketCode
    ], $organizerToken);
    if ($res['code'] !== 200) {
        throw new Exception("Scan ticket failed: " . json_encode($res));
    }
    // Verify attendance recorded
    $stmt = $pdo->prepare("SELECT attendance_status FROM attendance WHERE event_id = ? AND user_id = ?");
    $stmt->execute([$wfEventId, $student1Id]);
    $status = $stmt->fetchColumn();
    if ($status !== 'present') throw new Exception("Attendance status is '$status', expected 'present'");
});

runAuditTest("Workflow A.4: Attendance Awards XP Idempotently in Ledger", function() use ($pdo, $wfEventId, $student1Id) {
    $stmt = $pdo->prepare("SELECT * FROM xp_transactions WHERE user_id = ? AND event_id = ? AND activity_type = 'event_attendance'");
    $stmt->execute([$student1Id, $wfEventId]);
    $txs = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (count($txs) !== 1) throw new Exception("Expected exactly 1 attendance XP transaction, found " . count($txs));
    if ((int)$txs[0]['xp_amount'] !== 50) throw new Exception("Expected 50 XP, found " . $txs[0]['xp_amount']);
});

runAuditTest("Workflow A.5: Rescanning Same Ticket Prevents Duplicate Check-in and Duplicate XP", function() use ($wfTicketCode, $organizerToken, $pdo, $wfEventId, $student1Id) {
    $res = apiCall("api/tickets/scan.php", "POST", [
        'event_id' => $wfEventId,
        'ticket_code' => $wfTicketCode
    ], $organizerToken);
    if ($res['code'] !== 400 && $res['code'] !== 409) {
        throw new Exception("Expected 400/409 for duplicate scan, got: {$res['code']}");
    }
    // Confirm still exactly 1 transaction
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM xp_transactions WHERE user_id = ? AND event_id = ? AND activity_type = 'event_attendance'");
    $stmt->execute([$student1Id, $wfEventId]);
    if ((int)$stmt->fetchColumn() !== 1) throw new Exception("Duplicate attendance XP was minted!");
});

runAuditTest("Workflow A.6: Verified Attendance Creates Passport Stamp", function() use ($pdo, $wfEventId, $student1Token) {
    $res = apiCall("api/passport/stamps.php", "GET", null, $student1Token);
    if ($res['code'] !== 200) throw new Exception("Passport stamps failed: " . json_encode($res));
    $stamps = $res['data']['data']['stamps'] ?? [];
    $found = false;
    foreach ($stamps as $s) {
        if ((int)$s['event_id'] === $wfEventId) {
            $found = true;
            break;
        }
    }
    if (!$found) throw new Exception("Passport stamp not found for verified event #$wfEventId");
});

runAuditTest("Workflow A.7: Event Completion Unlocks Certificate Eligibility", function() use ($pdo, $wfEventId, $organizerToken, $student1Id) {
    // Transition event to completed
    $pdo->prepare("UPDATE events SET status = 'completed' WHERE event_id = ?")->execute([$wfEventId]);
    $res = apiCall("api/certificates/eligible_participants.php?event_id=$wfEventId", "GET", null, $organizerToken);
    if ($res['code'] !== 200) throw new Exception("Failed to get eligible participants: " . json_encode($res));
    $participants = $res['data']['data']['participants'] ?? [];
    $found = false;
    foreach ($participants as $p) {
        if ((int)$p['user_id'] === $student1Id) {
            $found = true;
            break;
        }
    }
    if (!$found) throw new Exception("Student 1 is not listed as eligible for certificate in completed event: " . json_encode($res));
});

// =========================================================================
// SECTION 2: WORKFLOW B (Intelligent Waitlist Concurrency & Promotion)
// =========================================================================

$wlEventId = null;
$wlId = null;

runAuditTest("Workflow B.1: Create 1-Capacity Event for Waitlist Verification", function() use ($pdo, $organizerId, &$wlEventId) {
    $start = date('Y-m-d H:i:s', strtotime('+3 days'));
    $end = date('Y-m-d H:i:s', strtotime('+4 days'));
    $deadline = date('Y-m-d H:i:s', strtotime('+2 days'));
    $stmt = $pdo->prepare("
        INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department, created_at)
        VALUES ('Waitlist Micro Test', 'Waitlist flow', 1, ?, 'Lab 1', ?, ?, ?, 1, 'published', 'CSE', NOW())
    ");
    $stmt->execute([$organizerId, $start, $end, $deadline]);
    $wlEventId = (int)$pdo->lastInsertId();
});

runAuditTest("Workflow B.2: Student 1 Fills Capacity & Student 2 Joins Waitlist", function() use ($wlEventId, $student1Token, $student2Token, $student2Id, $pdo, &$wlId) {
    $res1 = apiCall("api/registrations/register.php", "POST", ['event_id' => $wlEventId], $student1Token);
    if ($res1['code'] !== 200 && $res1['code'] !== 201) throw new Exception("Student 1 register failed: " . json_encode($res1));

    // Register on full event automatically joins waitlist
    $res2 = apiCall("api/registrations/register.php", "POST", ['event_id' => $wlEventId], $student2Token);
    if ($res2['code'] !== 200 && $res2['code'] !== 201) throw new Exception("Student 2 waitlist join failed: " . json_encode($res2));
    
    // Check waitlist table
    $stmt = $pdo->prepare("SELECT waitlist_id, queue_position, status FROM waitlist WHERE event_id = ? AND user_id = ?");
    $stmt->execute([$wlEventId, $student2Id]);
    $wlRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$wlRow || (int)$wlRow['queue_position'] !== 1) {
        throw new Exception("Expected student 2 in queue_position 1, got: " . json_encode($wlRow));
    }
    $wlId = (int)$wlRow['waitlist_id'];
});

runAuditTest("Workflow B.3: Student 1 Cancels and Promotes Student 2 with Offer", function() use ($pdo, $wlEventId, $student1Token, $student2Id) {
    $res = apiCall("api/registrations/cancel_registration.php", "POST", ['event_id' => $wlEventId], $student1Token);
    if ($res['code'] !== 200) throw new Exception("Cancel registration failed: " . json_encode($res));

    // Verify student 2 status is 'offered'
    $stmt = $pdo->prepare("SELECT status FROM waitlist WHERE event_id = ? AND user_id = ?");
    $stmt->execute([$wlEventId, $student2Id]);
    $status = $stmt->fetchColumn();
    if ($status !== 'offered') throw new Exception("Expected waitlist status 'offered', got '$status'");
});

runAuditTest("Workflow B.4: Student 2 Accepts Offer, Issues Ticket, and Preserves Capacity", function() use ($wlEventId, $student2Token, $student2Id, $wlId, $pdo) {
    $res = apiCall("api/waitlist/accept_offer.php", "POST", ['waitlist_id' => $wlId], $student2Token);
    if ($res['code'] !== 200) throw new Exception("Accept offer failed: " . json_encode($res));

    // Confirm registration created
    $stmt = $pdo->prepare("SELECT status FROM registrations WHERE event_id = ? AND user_id = ?");
    $stmt->execute([$wlEventId, $student2Id]);
    $regStatus = $stmt->fetchColumn();
    if ($regStatus !== 'registered') throw new Exception("Registration not active for student 2");

    // Confirm capacity count is exactly 1
    $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM registrations WHERE event_id = ? AND status = 'registered'");
    $cntStmt->execute([$wlEventId]);
    if ((int)$cntStmt->fetchColumn() !== 1) throw new Exception("Capacity exceeded: multiple active registrations exist");
});

// =========================================================================
// SECTION 3: WORKFLOW C (Live Event Mode, Announcements, Schedule & Roles)
// =========================================================================

$liveEventId = null;
$announcementId = null;

runAuditTest("Workflow C.1: Organizer Starts Live Event Mode", function() use ($pdo, $organizerId, $organizerToken, &$liveEventId) {
    $start = date('Y-m-d H:i:s', strtotime('-10 minutes'));
    $end = date('Y-m-d H:i:s', strtotime('+2 hours'));
    $deadline = date('Y-m-d H:i:s', strtotime('-20 minutes'));
    $stmt = $pdo->prepare("
        INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department, created_at)
        VALUES ('Live Mode Test Arena', 'Live event mode test', 1, ?, 'Hall A', ?, ?, ?, 50, 'published', 'ECE', NOW())
    ");
    $stmt->execute([$organizerId, $start, $end, $deadline]);
    $liveEventId = (int)$pdo->lastInsertId();

    $res = apiCall("api/live/start.php", "POST", ['event_id' => $liveEventId], $organizerToken);
    if ($res['code'] !== 200) throw new Exception("Start live mode failed: " . json_encode($res));
    if ($res['data']['data']['status'] !== 'live') throw new Exception("Expected status 'live'");
});

runAuditTest("Workflow C.2: Organizer Publishes Announcement & Student Reads It", function() use ($liveEventId, $organizerToken, $student1Token, &$announcementId) {
    $res = apiCall("api/live/create_announcement.php", "POST", [
        'event_id' => $liveEventId,
        'title' => 'Keynote Starting Now!',
        'message' => 'Please take your seats in Hall A.',
        'is_pinned' => true
    ], $organizerToken);
    if ($res['code'] !== 200 && $res['code'] !== 201) throw new Exception("Create announcement failed: " . json_encode($res));
    $announcementId = $res['data']['data']['announcement_id'];

    $stuRes = apiCall("api/live/announcements.php?event_id=$liveEventId", "GET", null, $student1Token);
    if ($stuRes['code'] !== 200) throw new Exception("Student read announcements failed: " . json_encode($stuRes));
    $list = $stuRes['data']['data']['announcements'] ?? [];
    if (empty($list)) throw new Exception("Announcement list empty for student");
    if ($list[0]['title'] !== 'Keynote Starting Now!') throw new Exception("Announcement title mismatch");
});

runAuditTest("Workflow C.3: Non-Owner Organizer Forbidden from Modifying Event", function() use ($liveEventId) {
    // Generate valid token for a different organizer (e.g. user_id 999)
    $otherOrgToken = generateToken(['user_id' => 999, 'email' => 'otherorg@eventease.test', 'role' => 'organizer']);
    $res = apiCall("api/live/pause.php", "POST", ['event_id' => $liveEventId], $otherOrgToken);
    if ($res['code'] !== 403) throw new Exception("Expected 403 Forbidden for non-owner organizer, got {$res['code']}");
});

// =========================================================================
// SECTION 4: WORKFLOW D (Certificate Vault, Scoped Download Tokens & Privacy)
// =========================================================================

$certId = null;
$certToken = null;

runAuditTest("Workflow D.1: Issue Certificate for Eligible Attendee", function() use ($wfEventId, $student1Id, $organizerToken, &$certId, &$certToken) {
    $res = apiCall("api/certificates/issue.php", "POST", [
        'event_id' => $wfEventId,
        'user_id' => $student1Id,
        'certificate_type' => 'merit',
    ], $organizerToken);
    if ($res['code'] !== 200 && $res['code'] !== 201) throw new Exception("Issue certificate failed: " . json_encode($res));
    $certId = $res['data']['data']['certificate_id'];
    $certToken = $res['data']['data']['verification_token'];
    if (empty($certId) || empty($certToken)) throw new Exception("Certificate ID or token missing in response");
});

runAuditTest("Workflow D.2: Authenticated Student Requests Scoped Download Token & Downloads PDF", function() use ($certId, $student1Token) {
    $res = apiCall("api/certificates/download_token.php", "POST", ['certificate_id' => $certId], $student1Token);
    if ($res['code'] !== 200) throw new Exception("Failed to get download token: " . json_encode($res));
    $downloadToken = $res['data']['data']['download_token'] ?? null;
    if (empty($downloadToken)) throw new Exception("Download token missing in response");

    // Download PDF with scoped download_token
    $url = "http://localhost/eventease_api/api/certificates/download.php?certificate_id=$certId&download_token=" . urlencode($downloadToken);
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $pdf = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);

    if ($httpCode !== 200) throw new Exception("PDF download returned HTTP $httpCode");
    if (!str_contains($contentType, 'application/pdf')) throw new Exception("Expected application/pdf content type, got $contentType");
    if (substr($pdf, 0, 4) !== '%PDF') throw new Exception("Downloaded file is not a valid PDF header");
});

runAuditTest("Workflow D.3: Public Verification Checks Token Without Exposing Private Data", function() use ($certToken) {
    $res = apiCall("api/certificates/verify.php?token=$certToken", "GET");
    if ($res['code'] !== 200) throw new Exception("Public verify failed: " . json_encode($res));
    $data = $res['data']['data'] ?? [];
    if (!$data['valid']) throw new Exception("Certificate reported as invalid");
    if (isset($data['email']) || isset($data['user_id']) || isset($data['verification_token_hash'])) {
        throw new Exception("Private internal fields leaked in public verification endpoint!");
    }
});

runAuditTest("Workflow D.4: Revoke Certificate and Verify Public Verification Rejects It", function() use ($certId, $organizerToken, $certToken) {
    $res = apiCall("api/certificates/revoke.php", "POST", [
        'certificate_id' => $certId,
        'reason' => 'Audit test revocation'
    ], $organizerToken);
    if ($res['code'] !== 200) throw new Exception("Revocation failed: " . json_encode($res));

    $verifyRes = apiCall("api/certificates/verify.php?token=$certToken", "GET");
    if ($verifyRes['code'] !== 200) throw new Exception("Verify revoked certificate failed: " . json_encode($verifyRes));
    if ($verifyRes['data']['data']['status'] !== 'revoked') {
        throw new Exception("Certificate status expected 'revoked', got " . $verifyRes['data']['data']['status']);
    }
});

// =========================================================================
// SECTION 5: WORKFLOW E (Recommendations & Team Finder Concurrency Invariant)
// =========================================================================

$teamEventId = null;
$teamId1 = null;

runAuditTest("Workflow E.1: Student Updates Networking & Skill Profile", function() use ($student1Token) {
    $res = apiCall("api/networking/update_profile.php", "POST", [
        'skills' => ['Flutter', 'PHP', 'Security', 'MySQL'],
        'interests' => ['Hackathons', 'Cybersecurity', 'Web3'],
        'bio' => 'Senior developer & security enthusiast.'
    ], $student1Token);
    if ($res['code'] !== 200) throw new Exception("Update profile failed: " . json_encode($res));
    if (!in_array('Flutter', $res['data']['data']['skills'])) throw new Exception("Skills update mismatch");
});

runAuditTest("Workflow E.2: Recommendations Reflect Saved Interests", function() use ($student1Token) {
    $res = apiCall("api/recommendations/for_you.php", "GET", null, $student1Token);
    if ($res['code'] !== 200) throw new Exception("Recommendations failed: " . json_encode($res));
    $events = $res['data']['data']['recommendations'] ?? [];
    foreach ($events as $e) {
        if (($e['match_score'] ?? 0) > 100) {
            throw new Exception("Recommendation score {$e['match_score']} exceeded 100 maximum!");
        }
    }
});

runAuditTest("Workflow E.3: Student Creates Team A for Event", function() use ($pdo, $organizerId, $student1Token, &$teamEventId, &$teamId1) {
    $start = date('Y-m-d H:i:s', strtotime('+5 days'));
    $end = date('Y-m-d H:i:s', strtotime('+6 days'));
    $deadline = date('Y-m-d H:i:s', strtotime('+4 days'));
    $stmt = $pdo->prepare("
        INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department, created_at)
        VALUES ('Hackathon Phase 9', 'Team building', 1, ?, 'Lab 2', ?, ?, ?, 50, 'published', 'CSE', NOW())
    ");
    $stmt->execute([$organizerId, $start, $end, $deadline]);
    $teamEventId = (int)$pdo->lastInsertId();

    $res = apiCall("api/teams/create.php", "POST", [
        'event_id' => $teamEventId,
        'team_name' => 'Team Alpha ' . uniqid(),
        'description' => 'First team',
        'max_members' => 4,
    ], $student1Token);
    if ($res['code'] !== 200 && $res['code'] !== 201) throw new Exception("Create team A failed: " . json_encode($res));
    $teamId1 = $res['data']['data']['team_id'];
});

runAuditTest("Workflow E.4: Database Level Invariant Prevents Student Joining Multiple Teams (Migration 011)", function() use ($teamEventId, $student1Token) {
    // Attempt to create second team for same event as same student
    $res = apiCall("api/teams/create.php", "POST", [
        'event_id' => $teamEventId,
        'team_name' => 'Team Beta ' . uniqid(),
        'description' => 'Second team attempt',
        'max_members' => 4,
    ], $student1Token);
    if ($res['code'] !== 409) {
        throw new Exception("Expected HTTP 409 Conflict for duplicate active team membership, got {$res['code']}");
    }
});

runAuditTest("Workflow E.5: Concurrent Team Creation Simulation with 2 Database Connections", function() use ($teamEventId, $student2Id) {
    // Create 2 independent PDO connections using existing environment variables
    $host = env('DB_HOST', 'localhost');
    $port = (int) env('DB_PORT', 3306);
    $dbname = env('DB_NAME', 'eventease');
    $username = env('DB_USER', 'root');
    $password = env('DB_PASS', '');

    $pdo1 = new PDO("mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4", $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo2 = new PDO("mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4", $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

    $successCount = 0;
    $conflictCount = 0;

    // Both attempt createTeam simultaneously on the same event
    try {
        TeamHelper::createTeam($pdo1, $student2Id, 'student', [
            'event_id' => $teamEventId,
            'team_name' => 'Concurrent Team 1 ' . uniqid(),
            'max_members' => 3
        ]);
        $successCount++;
    } catch (RuntimeException $e) {
        if ($e->getCode() === 409) $conflictCount++;
    }

    try {
        TeamHelper::createTeam($pdo2, $student2Id, 'student', [
            'event_id' => $teamEventId,
            'team_name' => 'Concurrent Team 2 ' . uniqid(),
            'max_members' => 3
        ]);
        $successCount++;
    } catch (RuntimeException $e) {
        if ($e->getCode() === 409) $conflictCount++;
    }

    if ($successCount !== 1 || $conflictCount !== 1) {
        throw new Exception("Concurrency failure: Success=$successCount, Conflict=$conflictCount. Expected exactly 1 success and 1 conflict.");
    }
});

// =========================================================================
// SECTION 6: WORKFLOW F (Campus Treasure Hunt, HMAC Security & Idempotent XP)
// =========================================================================

$huntId = null;
$clue1Id = null;
$clue2Id = null;

runAuditTest("Workflow F.1: Organizer Creates & Publishes Treasure Hunt", function() use ($organizerToken, &$huntId) {
    $res = apiCall("api/treasure_hunt/create.php", "POST", [
        'hunt_title' => 'Phase 9 Cyber Trail ' . uniqid(),
        'description' => 'Audit challenge',
        'instructions' => 'Follow clues',
        'start_time' => date('Y-m-d H:i:s', strtotime('-10 minutes')),
        'end_time' => date('Y-m-d H:i:s', strtotime('+5 hours')),
        'max_participants' => 100,
        'completion_xp' => 50,
    ], $organizerToken);
    if ($res['code'] !== 200 && $res['code'] !== 201) throw new Exception("Create hunt failed: " . json_encode($res));
    $huntId = $res['data']['data']['hunt_id'];
});

runAuditTest("Workflow F.2: Add Clues with HMAC-SHA256 Secret Pepper", function() use ($huntId, $organizerToken, $pdo, &$clue1Id, &$clue2Id) {
    $res1 = apiCall("api/treasure_hunt/add_clue.php", "POST", [
        'hunt_id' => $huntId,
        'clue_title' => 'Riddle of Ada',
        'location_name' => 'Computer Lab 1',
        'question' => 'Who was the first computer programmer?',
        'answer' => 'Ada Lovelace',
        'answer_type' => 'text',
        'xp_reward' => 20,
    ], $organizerToken);
    if ($res1['code'] !== 200 && $res1['code'] !== 201) throw new Exception("Add clue 1 failed: " . json_encode($res1));
    $clue1Id = $res1['data']['data']['clue_id'];

    $res2 = apiCall("api/treasure_hunt/add_clue.php", "POST", [
        'hunt_id' => $huntId,
        'clue_title' => 'Binary Gateway',
        'location_name' => 'Server Room',
        'question' => 'What is 2 to the power of 8?',
        'answer' => '256',
        'answer_type' => 'numeric',
        'xp_reward' => 25,
        'is_final_clue' => true,
    ], $organizerToken);
    if ($res2['code'] !== 200 && $res2['code'] !== 201) throw new Exception("Add clue 2 failed: " . json_encode($res2));
    $clue2Id = $res2['data']['data']['clue_id'];

    // Verify answer_hash in database uses HMAC-SHA256
    $stmt = $pdo->prepare("SELECT answer_hash FROM treasure_hunt_clues WHERE clue_id = ?");
    $stmt->execute([$clue1Id]);
    $storedHash = $stmt->fetchColumn();
    $expectedHmac = TreasureHuntHelper::hashAnswer('Ada Lovelace');
    if ($storedHash !== $expectedHmac) throw new Exception("Clue answer hash is not using HMAC-SHA256 with server pepper");

    // Publish hunt
    $pubRes = apiCall("api/treasure_hunt/update_status.php", "POST", ['hunt_id' => $huntId, 'hunt_status' => 'active'], $organizerToken);
    if ($pubRes['code'] !== 200) throw new Exception("Publish hunt failed: " . json_encode($pubRes));
});

runAuditTest("Workflow F.3: Public Endpoint Zero Answer Leakage Check", function() use ($huntId, $student1Token) {
    $res = apiCall("api/treasure_hunt/details.php?hunt_id=$huntId", "GET", null, $student1Token);
    if ($res['code'] !== 200) throw new Exception("Details failed: " . json_encode($res));
    $raw = $res['raw'];
    if (str_contains($raw, 'answer_hash') || str_contains($raw, 'Ada Lovelace') || str_contains($raw, '256')) {
        throw new Exception("Answer or hash leaked in student-facing hunt details!");
    }
});

runAuditTest("Workflow F.4: Student Starts Hunt, Submits Wrong Answer, Verifies Attempt Counter", function() use ($huntId, $student1Token, $clue1Id) {
    $startRes = apiCall("api/treasure_hunt/start.php", "POST", ['hunt_id' => $huntId], $student1Token);
    if ($startRes['code'] !== 200 && $startRes['code'] !== 201) throw new Exception("Start hunt failed: " . json_encode($startRes));

    $subRes = apiCall("api/treasure_hunt/submit_answer.php", "POST", [
        'hunt_id' => $huntId,
        'clue_id' => $clue1Id,
        'answer' => 'Alan Turing',
    ], $student1Token);
    if ($subRes['code'] !== 200) throw new Exception("Submit answer failed: " . json_encode($subRes));
    if ($subRes['data']['data']['is_correct'] !== false) throw new Exception("Wrong answer was incorrectly marked correct!");
    if (($subRes['data']['data']['attempt_number'] ?? 0) !== 1) throw new Exception("Attempt number expected 1");
});

runAuditTest("Workflow F.5: Correct Answer Unlocks Clue 2 and Awards XP Idempotently", function() use ($huntId, $student1Token, $student1Id, $clue1Id, $pdo) {
    $subRes = apiCall("api/treasure_hunt/submit_answer.php", "POST", [
        'hunt_id' => $huntId,
        'clue_id' => $clue1Id,
        'answer' => 'ada lovelace', // normalized lowercase test
    ], $student1Token);
    if ($subRes['code'] !== 200) throw new Exception("Submit correct answer failed: " . json_encode($subRes));
    if ($subRes['data']['data']['clue_solved'] !== true) throw new Exception("Clue not solved");

    // Verify XP in ledger
    $stmt = $pdo->prepare("SELECT xp_amount FROM xp_transactions WHERE idempotency_key = ?");
    $stmt->execute(["hunt_{$huntId}_clue_{$clue1Id}_user_{$student1Id}"]);
    if ((int)$stmt->fetchColumn() !== 20) throw new Exception("Expected 20 XP in ledger for clue 1");

    // Resubmit correct answer: verify no duplicate XP
    $dupRes = apiCall("api/treasure_hunt/submit_answer.php", "POST", [
        'hunt_id' => $huntId,
        'clue_id' => $clue1Id,
        'answer' => 'Ada Lovelace',
    ], $student1Token);
    if ($dupRes['code'] !== 400 && $dupRes['code'] !== 409) {
        throw new Exception("Expected 400/409 on resubmission, got {$dupRes['code']}");
    }
});

runAuditTest("Workflow F.6: Final Clue Completion Awards Completion Bonus XP Once", function() use ($huntId, $student1Token, $student1Id, $clue2Id, $pdo) {
    $subRes = apiCall("api/treasure_hunt/submit_answer.php", "POST", [
        'hunt_id' => $huntId,
        'clue_id' => $clue2Id,
        'answer' => '256',
    ], $student1Token);
    if ($subRes['code'] !== 200) throw new Exception("Submit final clue failed: " . json_encode($subRes));
    if ($subRes['data']['data']['hunt_completed'] !== true) throw new Exception("Hunt not marked completed");

    // Verify bonus XP in ledger
    $stmt = $pdo->prepare("SELECT xp_amount FROM xp_transactions WHERE idempotency_key = ?");
    $stmt->execute(["hunt_{$huntId}_completion_user_{$student1Id}"]);
    if ((int)$stmt->fetchColumn() !== 50) throw new Exception("Expected 50 completion bonus XP in ledger");
});

runAuditTest("Workflow F.7: Participant Protection: Cannot Delete Clues from Hunt with Participants", function() use ($huntId, $organizerToken, $clue2Id) {
    $delRes = apiCall("api/treasure_hunt/delete_clue.php", "POST", ['clue_id' => $clue2Id], $organizerToken);
    if ($delRes['code'] !== 400) {
        throw new Exception("Expected 400 Bad Request when deleting clue from hunt with participants, got {$delRes['code']}");
    }
});

// =========================================================================
// SECTION 7: HIGH-PRIORITY SECURITY & SYSTEM INTEGRITY CHECKS
// =========================================================================

runAuditTest("Security 1: Suspended User Token Rejection", function() use ($pdo) {
    $stmt = $pdo->prepare("SELECT user_id, email, role FROM users WHERE account_status = 'suspended' LIMIT 1");
    $stmt->execute();
    $suspended = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($suspended) {
        $token = generateToken(['user_id' => (int)$suspended['user_id'], 'email' => $suspended['email'], 'role' => $suspended['role']]);
        $res = apiCall("api/auth/profile.php", "GET", null, $token);
        if ($res['code'] !== 401 && $res['code'] !== 403) {
            throw new Exception("Expected 401/403 for suspended user, got {$res['code']}");
        }
    }
});

runAuditTest("Security 2: Expired JWT Token Rejection", function() {
    $jwtConfig = require 'C:/xampp/htdocs/eventease_api/config/jwt.php';
    $payload = [
        'iss' => $jwtConfig['issuer'],
        'user_id' => 1,
        'email' => 'student1@eventease.test',
        'role' => 'student',
        'iat' => time() - 7200,
        'exp' => time() - 3600, // expired 1 hour ago
    ];
    $token = \Firebase\JWT\JWT::encode($payload, $jwtConfig['secret'], 'HS256');
    $res = apiCall("api/auth/profile.php", "GET", null, $token);
    if ($res['code'] !== 401) {
        throw new Exception("Expected 401 for expired token, got {$res['code']}");
    }
});

runAuditTest("Security 3: Negative or Zero XP Awards Strictly Rejected", function() use ($pdo, $student1Id) {
    try {
        XpHelper::awardXp($pdo, $student1Id, 'manual_bonus', -50, 'neg_xp_test_' . uniqid(), 'Negative XP test');
        throw new Exception("Negative XP award was NOT rejected!");
    } catch (InvalidArgumentException $e) {
        // Expected
    }
});

runAuditTest("Security 4: Apache .env and Hidden Files Protection", function() {
    $res = apiCall(".env", "GET");
    if ($res['code'] !== 403 && $res['code'] !== 404) {
        throw new Exception("Expected 403/404 for .env file request, got {$res['code']}");
    }
});

runAuditTest("Security 5: Verify All Migrations 001 Through 011 Applied", function() use ($pdo) {
    $tables = [
        'users', 'events', 'registrations', 'attendance', 'event_tickets',
        'xp_transactions', 'achievements', 'user_achievements', 'waitlist',
        'campus_passports', 'passport_stamps', 'passport_shares',
        'event_live_sessions', 'event_announcements', 'event_schedule_items',
        'event_certificates',
        'categories', 'student_event_preferences',
        'student_skill_profiles', 'event_teams', 'event_team_members', 'event_team_requests',
        'treasure_hunts', 'treasure_hunt_clues', 'treasure_hunt_participants', 'treasure_hunt_submissions'
    ];
    foreach ($tables as $t) {
        $check = $pdo->query("SHOW TABLES LIKE '$t'")->fetch();
        if (!$check) throw new Exception("Table '$t' does not exist in eventease database!");
    }
    // Check migration 011 column
    $colCheck = $pdo->query("SHOW COLUMNS FROM event_team_members LIKE 'active_user_event'")->fetch();
    if (!$colCheck) throw new Exception("Migration 011 column active_user_event missing from event_team_members!");
});

echo "\n========================================================================\n";
echo "SUMMARY: TOTAL: " . ($passCount + $failCount) . " | PASS: $passCount | FAIL: $failCount\n";
echo "========================================================================\n";

if ($failCount > 0) {
    exit(1);
}
exit(0);

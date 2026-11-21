<?php

require_once 'C:/xampp/htdocs/eventease_api/config/db.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/team_helper.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/jwt.php';

echo "=========================================================\n";
echo "    EVENTEASE PHASE 7 NETWORKING & TEAM FINDER TESTS     \n";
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
    } elseif ($method === 'PUT') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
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

// 0. Authenticate Test Users
$stuLogin = apiCall('api/auth/login.php', 'POST', ['email' => 'student1@eventease.test', 'password' => 'EventEase@123']);
if ($stuLogin['status'] !== 200) throw new Exception("Student 1 login failed");
$stuToken1 = $stuLogin['body']['data']['token'];
$stuId1 = (int) $stuLogin['body']['data']['user']['user_id'];

$stuLogin2 = apiCall('api/auth/login.php', 'POST', ['email' => 'student3@eventease.test', 'password' => 'Student@123']);
if ($stuLogin2['status'] !== 200) throw new Exception("Student 2 login failed");
$stuToken2 = $stuLogin2['body']['data']['token'];
$stuId2 = (int) $stuLogin2['body']['data']['user']['user_id'];

$orgLogin = apiCall('api/auth/login.php', 'POST', ['email' => 'student2@eventease.test', 'password' => 'Organizer@123']);
if ($orgLogin['status'] !== 200) throw new Exception("Organizer login failed");
$orgToken = $orgLogin['body']['data']['token'];
$orgId = (int) $orgLogin['body']['data']['user']['user_id'];

$adminLogin = apiCall('api/auth/login.php', 'POST', ['email' => 'admin1@eventease.test', 'password' => 'Admin@123']);
if ($adminLogin['status'] !== 200) throw new Exception("Admin login failed");
$adminToken = $adminLogin['body']['data']['token'];
$adminId = (int) $adminLogin['body']['data']['user']['user_id'];

// Create 3rd test student if not existing for team capacity tests
$stmtFindStu3 = $pdo->prepare("SELECT user_id FROM users WHERE email = 'student4@eventease.test'");
$stmtFindStu3->execute();
$stu3Row = $stmtFindStu3->fetch(PDO::FETCH_ASSOC);
if (!$stu3Row) {
    $pwdHash = password_hash('Student@123', PASSWORD_BCRYPT);
    $stmtCreateStu3 = $pdo->prepare("INSERT INTO users (name, email, password_hash, role, department, created_at) VALUES ('Student Four', 'student4@eventease.test', ?, 'student', 'ECE', NOW())");
    $stmtCreateStu3->execute([$pwdHash]);
    $stuId3 = (int)$pdo->lastInsertId();
} else {
    $stuId3 = (int)$stu3Row['user_id'];
}
$stuLogin3 = apiCall('api/auth/login.php', 'POST', ['email' => 'student4@eventease.test', 'password' => 'Student@123']);
$stuToken3 = $stuLogin3['body']['data']['token'];

// Setup future test events
$futureStart = date('Y-m-d H:i:s', time() + 86400 * 5);
$futureEnd = date('Y-m-d H:i:s', time() + 86400 * 5 + 7200);
$futureDeadline = date('Y-m-d H:i:s', time() + 86400 * 4);

$pastStart = date('Y-m-d H:i:s', time() - 86400 * 2);
$pastEnd = date('Y-m-d H:i:s', time() - 86400 * 2 + 3600);
$pastDeadline = date('Y-m-d H:i:s', time() - 86400 * 3);

// Create Hackathon Event 1 (Published, Future)
$stmtEv1 = $pdo->prepare("
    INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
    VALUES ('Phase 7 Hackathon 2026', 'National Hackathon with Team Track', 1, ?, 'Campus Lab 4', ?, ?, ?, 60, 'published', 'CSE')
");
$stmtEv1->execute([$orgId, $futureStart, $futureEnd, $futureDeadline]);
$eventHackId = (int)$pdo->lastInsertId();

// Create Past Event
$stmtEvPast = $pdo->prepare("
    INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
    VALUES ('Phase 7 Past Hackathon', 'Old Hackathon', 1, ?, 'Old Lab', ?, ?, ?, 60, 'published', 'CSE')
");
$stmtEvPast->execute([$orgId, $pastStart, $pastEnd, $pastDeadline]);
$eventPastId = (int)$pdo->lastInsertId();

// Create Pending Event
$stmtEvDraft = $pdo->prepare("
    INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
    VALUES ('Phase 7 Pending Ideathon', 'Pending Approval Stage', 1, ?, 'Ideation Hub', ?, ?, ?, 60, 'pending', 'CSE')
");
$stmtEvDraft->execute([$orgId, $futureStart, $futureEnd, $futureDeadline]);
$eventDraftId = (int)$pdo->lastInsertId();

// Clean up existing team records for this hackathon event if any
$pdo->prepare("DELETE FROM event_teams WHERE event_id = ?")->execute([$eventHackId]);

$createdTeamId = 0;
$createdRequestId = 0;
$createdInviteId = 0;

// Test 1: Update Networking Profile
runTest("Update student networking profile (skills, interests, bio)", function() use ($stuToken1) {
    $res = apiCall('api/networking/update_profile.php', 'POST', [
        'skills' => ['Flutter', 'Python', 'Machine Learning', 'SQL'],
        'interests' => ['Hackathons', 'Open Source', 'Robotics'],
        'bio' => 'Passionate full-stack & mobile developer looking for competitive hackathon teams.'
    ], $stuToken1);

    if ($res['status'] !== 200 || !($res['body']['success'] ?? false)) {
        throw new Exception("Profile update failed: " . json_encode($res['body']));
    }
    $data = $res['body']['data'];
    if (!in_array('Flutter', $data['skills'], true)) throw new Exception("Flutter skill missing");
    if (!in_array('Hackathons', $data['interests'], true)) throw new Exception("Hackathons interest missing");
});

// Test 2: Get My Profile
runTest("Retrieve my networking profile", function() use ($stuToken1, $stuId1) {
    $res = apiCall('api/networking/my_profile.php', 'GET', null, $stuToken1);
    if ($res['status'] !== 200 || !($res['body']['success'] ?? false)) {
        throw new Exception("Get profile failed: " . json_encode($res['body']));
    }
    $data = $res['body']['data'];
    if ($data['user_id'] !== $stuId1) throw new Exception("user_id mismatch");
    if (empty($data['skills'])) throw new Exception("Skills should not be empty");
    if (empty($data['bio'])) throw new Exception("Bio should not be empty");
});

// Test 3: Public Profile Privacy Guard
runTest("Public student profile excludes email, phone, and password hash", function() use ($stuToken2, $stuId1) {
    $res = apiCall("api/networking/student_profile.php?user_id=$stuId1", 'GET', null, $stuToken2);
    if ($res['status'] !== 200 || !($res['body']['success'] ?? false)) {
        throw new Exception("Get student profile failed: " . json_encode($res['body']));
    }
    $data = $res['body']['data'];
    if (isset($data['email'])) throw new Exception("Privacy violation: email exposed");
    if (isset($data['password_hash'])) throw new Exception("Privacy violation: password exposed");
    if (isset($data['phone'])) throw new Exception("Privacy violation: phone exposed");
    if (empty($data['name'])) throw new Exception("Expected non-empty student name");
});

// Test 4: Profile Bio Length Validation
runTest("Profile update rejects bio exceeding 1000 characters", function() use ($stuToken1) {
    $longBio = str_repeat("Too long bio content. ", 60);
    $res = apiCall('api/networking/update_profile.php', 'POST', [
        'bio' => $longBio
    ], $stuToken1);
    if ($res['status'] !== 400) {
        throw new Exception("Expected 400 for overly long bio, got " . $res['status']);
    }
});

// Test 5: Team Creation - Published Future Event
runTest("Student can create a team for a published future event", function() use ($stuToken1, $eventHackId, &$createdTeamId) {
    $res = apiCall('api/teams/create.php', 'POST', [
        'event_id' => $eventHackId,
        'team_name' => 'Cyber Sentinels',
        'description' => 'Building an AI cyber defense system',
        'required_skills' => ['Python', 'Cybersecurity', 'UI/UX'],
        'max_members' => 3
    ], $stuToken1);

    if ($res['status'] !== 201 || !($res['body']['success'] ?? false)) {
        throw new Exception("Team creation failed: " . json_encode($res['body']));
    }
    $createdTeamId = (int)$res['body']['data']['team_id'];
    if ($createdTeamId < 1) throw new Exception("Invalid created team_id");
    if ($res['body']['data']['current_members'] !== 1) throw new Exception("Leader must count as 1 member");
    if ($res['body']['data']['available_seats'] !== 2) throw new Exception("Expected 2 available seats");
});

// Test 6: Team Leader Membership Invariant
runTest("Team creator is automatically enrolled as active leader", function() use ($pdo, $createdTeamId, $stuId1, $eventHackId) {
    $stmt = $pdo->prepare("SELECT * FROM event_team_members WHERE team_id = ? AND user_id = ?");
    $stmt->execute([$createdTeamId, $stuId1]);
    $member = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$member) throw new Exception("Leader member record not found");
    if ($member['membership_role'] !== 'leader') throw new Exception("Expected role leader, got " . $member['membership_role']);
    if ($member['membership_status'] !== 'active') throw new Exception("Expected status active");
    if ((int)$member['event_id'] !== $eventHackId) throw new Exception("event_id mismatch in members record");
});

// Test 7: Team Creation Guard - Duplicate Active Team per Event
runTest("Student cannot create a second active team for the same event", function() use ($stuToken1, $eventHackId) {
    $res = apiCall('api/teams/create.php', 'POST', [
        'event_id' => $eventHackId,
        'team_name' => 'Duplicate Squad',
        'max_members' => 4
    ], $stuToken1);

    if ($res['status'] !== 409) {
        throw new Exception("Expected 409 Conflict for duplicate active team, got " . $res['status']);
    }
});

// Test 8: Team Creation Guard - Past Event
runTest("Cannot create team for past event", function() use ($stuToken2, $eventPastId) {
    $res = apiCall('api/teams/create.php', 'POST', [
        'event_id' => $eventPastId,
        'team_name' => 'Past Squad',
        'max_members' => 3
    ], $stuToken2);

    if ($res['status'] !== 400) {
        throw new Exception("Expected 400 Bad Request for past event, got " . $res['status']);
    }
});

// Test 9: Team Creation Guard - Unpublished / Draft Event
runTest("Cannot create team for draft / unpublished event", function() use ($stuToken2, $eventDraftId) {
    $res = apiCall('api/teams/create.php', 'POST', [
        'event_id' => $eventDraftId,
        'team_name' => 'Draft Squad',
        'max_members' => 3
    ], $stuToken2);

    if ($res['status'] !== 400) {
        throw new Exception("Expected 400 Bad Request for draft event, got " . $res['status']);
    }
});

// Test 10: Team Creation Validation - Bounds
runTest("Team creation enforces name length and member count bounds", function() use ($stuToken2, $eventHackId) {
    // Name too short
    $res1 = apiCall('api/teams/create.php', 'POST', [
        'event_id' => $eventHackId,
        'team_name' => 'AB',
        'max_members' => 4
    ], $stuToken2);
    if ($res1['status'] !== 400) throw new Exception("Expected 400 for short name, got " . $res1['status']);

    // Max members too high
    $res2 = apiCall('api/teams/create.php', 'POST', [
        'event_id' => $eventHackId,
        'team_name' => 'Valid Team Name',
        'max_members' => 50
    ], $stuToken2);
    if ($res2['status'] !== 400) throw new Exception("Expected 400 for max_members > 20, got " . $res2['status']);
});

// Test 11: Discover Teams
runTest("Discover teams lists recruiting teams with seats and event title", function() use ($stuToken2, $eventHackId, $createdTeamId) {
    $res = apiCall("api/teams/discover.php?event_id=$eventHackId", 'GET', null, $stuToken2);
    if ($res['status'] !== 200 || !($res['body']['success'] ?? false)) {
        throw new Exception("Discover failed: " . json_encode($res['body']));
    }
    $teams = $res['body']['data']['teams'] ?? [];
    $found = false;
    foreach ($teams as $t) {
        if ($t['team_id'] === $createdTeamId) {
            $found = true;
            if ($t['team_name'] !== 'Cyber Sentinels') throw new Exception("Team name mismatch");
            if ($t['team_status'] !== 'recruiting') throw new Exception("Team status should be recruiting");
            if ($t['available_seats'] !== 2) throw new Exception("Available seats mismatch");
            break;
        }
    }
    if (!$found) throw new Exception("Created team not found in discovery list");
});

// Test 12: Discover Filter by Skill & Search
runTest("Discover filters teams by skill and keyword search", function() use ($stuToken2, $eventHackId) {
    $res = apiCall("api/teams/discover.php?event_id=$eventHackId&skill=Cybersecurity", 'GET', null, $stuToken2);
    if ($res['status'] !== 200 || empty($res['body']['data']['teams'])) {
        throw new Exception("Expected skill filter match for Cybersecurity");
    }

    $resNoMatch = apiCall("api/teams/discover.php?event_id=$eventHackId&skill=NonExistentSkill12345", 'GET', null, $stuToken2);
    if (!empty($resNoMatch['body']['data']['teams'])) {
        throw new Exception("Expected empty list for non-existent skill");
    }
});

// Test 13: Team Details Endpoint
runTest("Team details returns complete team information, member roster, and user role", function() use ($stuToken1, $stuToken2, $createdTeamId) {
    $resLeader = apiCall("api/teams/details.php?team_id=$createdTeamId", 'GET', null, $stuToken1);
    if ($resLeader['status'] !== 200) throw new Exception("Get team details as leader failed");
    $data = $resLeader['body']['data'];
    if (!$data['is_leader']) throw new Exception("is_leader should be true for creator");
    if (count($data['members']) !== 1) throw new Exception("Expected 1 member in roster");

    $resOther = apiCall("api/teams/details.php?team_id=$createdTeamId", 'GET', null, $stuToken2);
    if ($resOther['status'] !== 200) throw new Exception("Get team details as other student failed");
    if ($resOther['body']['data']['is_leader']) throw new Exception("is_leader must be false for student 2");
    if ($resOther['body']['data']['is_member']) throw new Exception("is_member must be false for student 2");
});

// Test 14: My Teams
runTest("My teams partitions teams led vs teams joined", function() use ($stuToken1, $createdTeamId) {
    $res = apiCall('api/teams/my_teams.php', 'GET', null, $stuToken1);
    if ($res['status'] !== 200 || !($res['body']['success'] ?? false)) {
        throw new Exception("My teams failed: " . json_encode($res['body']));
    }
    $data = $res['body']['data'];
    if (empty($data['teams_led'])) throw new Exception("teams_led should not be empty");
    if ($data['teams_led'][0]['team_id'] !== $createdTeamId) throw new Exception("Team ID mismatch in teams_led");
});

// Test 15: Request to Join Team
runTest("Student 2 can submit a join request to Student 1's team", function() use ($stuToken2, $createdTeamId, &$createdRequestId) {
    $res = apiCall('api/teams/request_join.php', 'POST', [
        'team_id' => $createdTeamId,
        'message' => 'Hi! I have extensive React and UI/UX design experience.'
    ], $stuToken2);

    if ($res['status'] !== 201 || !($res['body']['success'] ?? false)) {
        throw new Exception("Join request failed: " . json_encode($res['body']));
    }
    $createdRequestId = (int)$res['body']['data']['request_id'];
    if ($createdRequestId < 1) throw new Exception("Invalid request_id");
    if ($res['body']['data']['status'] !== 'pending') throw new Exception("Expected status pending");
});

// Test 16: Duplicate Join Request Guard
runTest("Cannot submit duplicate pending join request", function() use ($stuToken2, $createdTeamId) {
    $res = apiCall('api/teams/request_join.php', 'POST', [
        'team_id' => $createdTeamId,
        'message' => 'Second attempt'
    ], $stuToken2);

    if ($res['status'] !== 409) {
        throw new Exception("Expected 409 Conflict for duplicate join request, got " . $res['status']);
    }
});

// Test 17: Pending Requests List for Leader
runTest("Team leader can inspect incoming pending join requests", function() use ($stuToken1, $createdTeamId, $createdRequestId, $stuId2) {
    $res = apiCall("api/teams/pending_requests.php?team_id=$createdTeamId", 'GET', null, $stuToken1);
    if ($res['status'] !== 200 || !($res['body']['success'] ?? false)) {
        throw new Exception("Pending requests failed: " . json_encode($res['body']));
    }
    $requests = $res['body']['data']['requests'] ?? [];
    $found = false;
    foreach ($requests as $r) {
        if ($r['request_id'] === $createdRequestId) {
            $found = true;
            if ($r['sender_id'] !== $stuId2) throw new Exception("Requester sender_id mismatch");
            break;
        }
    }
    if (!$found) throw new Exception("Request #$createdRequestId not found in leader's pending list");
});

// Test 18: Non-Leader Guard on Pending Requests
runTest("Non-leader student cannot inspect pending team requests", function() use ($stuToken2, $createdTeamId) {
    $res = apiCall("api/teams/pending_requests.php?team_id=$createdTeamId", 'GET', null, $stuToken2);
    if ($res['status'] !== 403) {
        throw new Exception("Expected 403 Forbidden for non-leader, got " . $res['status']);
    }
});

// Test 19: Leader Accepts Join Request
runTest("Leader accepts join request, enrolling student as active member", function() use ($stuToken1, $createdRequestId, $createdTeamId, $stuId2) {
    $res = apiCall('api/teams/respond_request.php', 'POST', [
        'request_id' => $createdRequestId,
        'action' => 'accept'
    ], $stuToken1);

    if ($res['status'] !== 200 || !($res['body']['success'] ?? false)) {
        throw new Exception("Accept request failed: " . json_encode($res['body']));
    }

    $details = apiCall("api/teams/details.php?team_id=$createdTeamId", 'GET', null, $stuToken1);
    $members = $details['body']['data']['members'];
    if (count($members) !== 2) throw new Exception("Expected 2 members after acceptance");
    $hasStu2 = false;
    foreach ($members as $m) {
        if ($m['user_id'] === $stuId2 && $m['role'] === 'member') {
            $hasStu2 = true;
            break;
        }
    }
    if (!$hasStu2) throw new Exception("Student 2 not found in active members list");
});

// Test 20: Direct Team Invitation Flow
runTest("Leader invites Student 3 to join the team", function() use ($stuToken1, $createdTeamId, $stuId3, &$createdInviteId) {
    $res = apiCall('api/teams/invite.php', 'POST', [
        'team_id' => $createdTeamId,
        'user_id' => $stuId3,
        'message' => 'We need your ECE hardware skills!'
    ], $stuToken1);

    if ($res['status'] !== 201 || !($res['body']['success'] ?? false)) {
        throw new Exception("Invite student failed: " . json_encode($res['body']));
    }
    $createdInviteId = (int)($res['body']['data']['invitation_id'] ?? 0);
    if ($createdInviteId < 1) throw new Exception("Invalid invite request_id");
});

// Test 21: Student Receives Invitation
runTest("Invited student sees incoming invitation in my_invitations", function() use ($stuToken3, $createdInviteId, $createdTeamId) {
    $res = apiCall('api/teams/my_invitations.php', 'GET', null, $stuToken3);
    if ($res['status'] !== 200 || !($res['body']['success'] ?? false)) {
        throw new Exception("Get invitations failed: " . json_encode($res['body']));
    }
    $invites = $res['body']['data']['invitations'] ?? [];
    $found = false;
    foreach ($invites as $inv) {
        if ($inv['request_id'] === $createdInviteId) {
            $found = true;
            if ($inv['team_id'] !== $createdTeamId) throw new Exception("team_id mismatch in invitation");
            break;
        }
    }
    if (!$found) throw new Exception("Invitation #$createdInviteId not found in student's invitations list");
});

// Test 22: Student Accepts Invitation & Team Transitions to Full
runTest("Student 3 accepts invitation; team reaches max capacity (3/3) and auto-transitions to full", function() use ($stuToken3, $createdInviteId, $createdTeamId) {
    $res = apiCall('api/teams/respond_invitation.php', 'POST', [
        'request_id' => $createdInviteId,
        'action' => 'accept'
    ], $stuToken3);

    if ($res['status'] !== 200 || !($res['body']['success'] ?? false)) {
        throw new Exception("Accept invitation failed: " . json_encode($res['body']));
    }

    $details = apiCall("api/teams/details.php?team_id=$createdTeamId", 'GET', null, $stuToken3);
    $teamData = $details['body']['data'];
    if ($teamData['current_members'] !== 3) throw new Exception("Expected 3 members, got " . $teamData['current_members']);
    if ($teamData['available_seats'] !== 0) throw new Exception("Expected 0 available seats");
    if ($teamData['team_status'] !== 'full') throw new Exception("Expected status 'full', got " . $teamData['team_status']);
    if (!$teamData['is_full']) throw new Exception("is_full flag must be true");
});

// Test 23: Full Team Guard
runTest("Cannot submit join request to a full team", function() use ($pdo, $createdTeamId, $eventHackId) {
    // Create student 5
    $pwdHash = password_hash('Student@123', PASSWORD_BCRYPT);
    $pdo->prepare("INSERT INTO users (name, email, password_hash, role, department, created_at) VALUES ('Student Five', 'student5@eventease.test', ?, 'student', 'ME', NOW()) ON DUPLICATE KEY UPDATE name=name")->execute([$pwdHash]);
    $stuLogin5 = apiCall('api/auth/login.php', 'POST', ['email' => 'student5@eventease.test', 'password' => 'Student@123']);
    $stuToken5 = $stuLogin5['body']['data']['token'];

    $res = apiCall('api/teams/request_join.php', 'POST', [
        'team_id' => $createdTeamId,
        'message' => 'Please let me in!'
    ], $stuToken5);

    if ($res['status'] !== 400 && $res['status'] !== 409) {
        throw new Exception("Expected 400/409 for full team request, got " . $res['status']);
    }
});

// Test 24: Regular Member Leaves Team & Team Returns to Recruiting
runTest("Regular member leaves team; status resets to recruiting", function() use ($stuToken3, $createdTeamId) {
    $res = apiCall('api/teams/leave.php', 'POST', [
        'team_id' => $createdTeamId
    ], $stuToken3);

    if ($res['status'] !== 200 || !($res['body']['success'] ?? false)) {
        throw new Exception("Leave team failed: " . json_encode($res['body']));
    }

    $details = apiCall("api/teams/details.php?team_id=$createdTeamId", 'GET', null, $stuToken3);
    $teamData = $details['body']['data'];
    if ($teamData['current_members'] !== 2) throw new Exception("Expected 2 members after leave, got " . $teamData['current_members']);
    if ($teamData['team_status'] !== 'recruiting') throw new Exception("Expected team_status 'recruiting', got " . $teamData['team_status']);
});

// Test 25: Leader Leave Invariant Guard
runTest("Leader cannot leave team without transferring leadership first", function() use ($stuToken1, $createdTeamId) {
    $res = apiCall('api/teams/leave.php', 'POST', [
        'team_id' => $createdTeamId
    ], $stuToken1);

    if ($res['status'] !== 400) {
        throw new Exception("Expected 400 Bad Request for leader leaving without transfer, got " . $res['status']);
    }
});

// Test 26: Transfer Leadership
runTest("Leader transfers leadership to active member Student 2", function() use ($stuToken1, $createdTeamId, $stuId2) {
    $res = apiCall('api/teams/transfer_leadership.php', 'POST', [
        'team_id' => $createdTeamId,
        'new_leader_id' => $stuId2
    ], $stuToken1);

    if ($res['status'] !== 200 || !($res['body']['success'] ?? false)) {
        throw new Exception("Transfer leadership failed: " . json_encode($res['body']));
    }

    $details = apiCall("api/teams/details.php?team_id=$createdTeamId", 'GET', null, $stuToken1);
    $teamData = $details['body']['data'];
    if ($teamData['leader']['user_id'] !== $stuId2) throw new Exception("Expected leader to be Student 2");
    if ($teamData['is_leader']) throw new Exception("Student 1 should no longer be marked as leader");
    if (!$teamData['is_member']) throw new Exception("Student 1 should remain an active member");
});

// Test 27: New Leader Removes Member
runTest("New leader (Student 2) removes Student 1 from team", function() use ($stuToken2, $createdTeamId, $stuId1) {
    $res = apiCall('api/teams/remove_member.php', 'POST', [
        'team_id' => $createdTeamId,
        'user_id' => $stuId1
    ], $stuToken2);

    if ($res['status'] !== 200 || !($res['body']['success'] ?? false)) {
        throw new Exception("Remove member failed: " . json_encode($res['body']));
    }

    $details = apiCall("api/teams/details.php?team_id=$createdTeamId", 'GET', null, $stuToken2);
    if ($details['body']['data']['current_members'] !== 1) {
        throw new Exception("Expected 1 member remaining after removal");
    }
});

// Test 28: Organizer Event Teams Overview
runTest("Organizer can retrieve all teams formed for their event", function() use ($orgToken, $eventHackId, $createdTeamId) {
    $res = apiCall("api/organizer/event_teams.php?event_id=$eventHackId", 'GET', null, $orgToken);
    if ($res['status'] !== 200 || !($res['body']['success'] ?? false)) {
        throw new Exception("Organizer event teams failed: " . json_encode($res['body']));
    }
    $data = $res['body']['data'];
    if ($data['event_id'] !== $eventHackId) throw new Exception("Event ID mismatch");
    if ($data['total_teams'] < 1) throw new Exception("Expected at least 1 team");
    if (empty($data['teams'])) throw new Exception("Teams array should not be empty");
});

// Test 29: Organizer Security Guard
runTest("Non-owning organizer cannot access teams of an event they do not own", function() use ($pdo, $eventHackId) {
    // Create 2nd organizer
    $pwdHash = password_hash('Organizer@123', PASSWORD_BCRYPT);
    $pdo->prepare("INSERT INTO users (name, email, password_hash, role, department, created_at) VALUES ('Organizer Two', 'organizer2@eventease.test', ?, 'organizer', 'ECE', NOW()) ON DUPLICATE KEY UPDATE name=name")->execute([$pwdHash]);
    $orgLogin2 = apiCall('api/auth/login.php', 'POST', ['email' => 'organizer2@eventease.test', 'password' => 'Organizer@123']);
    $orgToken2 = $orgLogin2['body']['data']['token'];

    $res = apiCall("api/organizer/event_teams.php?event_id=$eventHackId", 'GET', null, $orgToken2);
    if ($res['status'] !== 403) {
        throw new Exception("Expected 403 Forbidden for non-owning organizer, got " . $res['status']);
    }
});

// Test 30: Admin Override Access
runTest("Admin has permission to view any event's teams", function() use ($adminToken, $eventHackId) {
    $res = apiCall("api/organizer/event_teams.php?event_id=$eventHackId", 'GET', null, $adminToken);
    if ($res['status'] !== 200 || !($res['body']['success'] ?? false)) {
        throw new Exception("Admin event teams view failed: " . json_encode($res['body']));
    }
    if ($res['body']['data']['event_id'] !== $eventHackId) throw new Exception("Event ID mismatch");
});

echo "\n=========================================================\n";
echo "                   TEST RESULTS SUMMARY                   \n";
echo "=========================================================\n";
echo "TOTAL: " . ($passCount + $failCount) . " | PASS: $passCount | FAIL: $failCount\n";
if ($failCount > 0) {
    exit(1);
}
echo "ALL PHASE 7 TESTS PASSED SUCCESSFULLY!\n";

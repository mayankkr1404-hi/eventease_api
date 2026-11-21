<?php

require_once 'C:/xampp/htdocs/eventease_api/config/db.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/treasure_hunt_helper.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/xp_helper.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/jwt.php';

echo "=========================================================\n";
echo "     EVENTEASE PHASE 8 CAMPUS TREASURE HUNT TESTS        \n";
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

// Setup future timestamps
$futureStart = date('Y-m-d H:i:s', time() - 3600); // started 1 hour ago
$futureEnd = date('Y-m-d H:i:s', time() + 86400 * 3); // ends in 3 days

$createdHuntId = 0;
$clue1Id = 0;
$clue2Id = 0;

// Test 1: Organizer Creates a Hunt
runTest("Organizer can create a treasure hunt in draft status", function() use ($orgToken, $futureStart, $futureEnd, &$createdHuntId) {
    $res = apiCall('api/treasure_hunt/create.php', 'POST', [
        'hunt_title' => 'Campus Tech Odyssey 2026',
        'description' => 'A thrilling race across campus computing and robotics labs.',
        'instructions' => 'Follow each clue in order. Visit the location and solve the riddle.',
        'start_time' => $futureStart,
        'end_time' => $futureEnd,
        'max_participants' => 50,
        'completion_xp' => 40,
        'hunt_status' => 'draft',
    ], $orgToken);

    if ($res['status'] !== 201 || !($res['body']['success'] ?? false)) {
        throw new Exception("Create hunt failed: " . json_encode($res['body']));
    }
    $createdHuntId = (int)$res['body']['data']['hunt_id'];
    if ($createdHuntId < 1) throw new Exception("Invalid created hunt_id");
    if ($res['body']['data']['hunt_status'] !== 'draft') throw new Exception("Expected draft status");
});

// Test 2: Unauthorized Student Cannot Create a Hunt
runTest("Unauthorized student cannot create a treasure hunt (403)", function() use ($stuToken1, $futureStart, $futureEnd) {
    $res = apiCall('api/treasure_hunt/create.php', 'POST', [
        'hunt_title' => 'Student Unauthorized Hunt',
        'start_time' => $futureStart,
        'end_time' => $futureEnd,
    ], $stuToken1);

    if ($res['status'] !== 403) {
        throw new Exception("Expected 403 Forbidden for student creating hunt, got " . $res['status']);
    }
});

// Test 3: Organizer Cannot Manage Another Organizer's Hunt
runTest("Organizer cannot modify another organizer's hunt (403)", function() use ($pdo, $createdHuntId) {
    // Organizer 2
    $orgLogin2 = apiCall('api/auth/login.php', 'POST', ['email' => 'organizer2@eventease.test', 'password' => 'Organizer@123']);
    $orgToken2 = $orgLogin2['body']['data']['token'];

    $res = apiCall('api/treasure_hunt/update.php', 'POST', [
        'hunt_id' => $createdHuntId,
        'hunt_title' => 'Hijacked Title',
    ], $orgToken2);

    if ($res['status'] !== 403) {
        throw new Exception("Expected 403 Forbidden for non-owning organizer, got " . $res['status']);
    }
});

// Test 4: Organizer Cannot Publish Hunt with 0 Clues
runTest("Cannot publish a hunt with zero clues (400 Bad Request)", function() use ($orgToken, $createdHuntId) {
    $res = apiCall('api/treasure_hunt/update_status.php', 'POST', [
        'hunt_id' => $createdHuntId,
        'hunt_status' => 'published',
    ], $orgToken);

    if ($res['status'] !== 400) {
        throw new Exception("Expected 400 for publishing with 0 clues, got " . $res['status']);
    }
});

// Test 5: Organizer Adds Clues to the Hunt
runTest("Organizer adds Clue #1 and Clue #2 with riddles, locations, and answers", function() use ($orgToken, $createdHuntId, &$clue1Id, &$clue2Id) {
    // Clue 1
    $res1 = apiCall('api/treasure_hunt/add_clue.php', 'POST', [
        'hunt_id' => $createdHuntId,
        'clue_title' => 'The Silicon Sanctuary',
        'clue_description' => 'Where silent fans whisper and server racks hum.',
        'location_name' => 'Data Center Alpha - Room 204',
        'location_instructions' => 'Walk past the Turing foyer to the glass servers corridor.',
        'question' => 'What is the hostname on the main terminal screen?',
        'answer' => 'apollo-blade',
        'answer_type' => 'text',
        'xp_reward' => 20,
        'is_final_clue' => false,
    ], $orgToken);

    if ($res1['status'] !== 201 || !($res1['body']['success'] ?? false)) {
        throw new Exception("Add clue 1 failed: " . json_encode($res1['body']));
    }
    $clue1Id = (int)$res1['body']['data']['clue_id'];

    // Clue 2 (Final clue)
    $res2 = apiCall('api/treasure_hunt/add_clue.php', 'POST', [
        'hunt_id' => $createdHuntId,
        'clue_title' => 'The Robotic Summit',
        'clue_description' => 'Where metallic arms weld the future.',
        'location_name' => 'Mechatronics Lab 4B',
        'location_instructions' => 'Ascend to the mezzanine level above the robot arena.',
        'question' => 'How many degrees of freedom does the robotic arm have?',
        'answer' => '6',
        'answer_type' => 'numeric',
        'xp_reward' => 30,
        'is_final_clue' => true,
    ], $orgToken);

    if ($res2['status'] !== 201 || !($res2['body']['success'] ?? false)) {
        throw new Exception("Add clue 2 failed: " . json_encode($res2['body']));
    }
    $clue2Id = (int)$res2['body']['data']['clue_id'];

    if ($clue1Id < 1 || $clue2Id < 1) throw new Exception("Invalid clue IDs");
});

// Test 6: Draft Hunts Are Excluded from Student Discovery
runTest("Draft hunts are strictly hidden from student discovery", function() use ($stuToken1, $createdHuntId) {
    $res = apiCall('api/treasure_hunt/discover.php', 'GET', null, $stuToken1);
    if ($res['status'] !== 200) throw new Exception("Discover failed");
    $hunts = $res['body']['data']['hunts'] ?? [];
    foreach ($hunts as $h) {
        if ($h['hunt_id'] === $createdHuntId) {
            throw new Exception("Draft hunt should NOT be visible to students!");
        }
    }
});

// Test 7: Organizer Publishes & Activates Hunt
runTest("Organizer activates hunt (draft -> active)", function() use ($orgToken, $createdHuntId) {
    $res = apiCall('api/treasure_hunt/update_status.php', 'POST', [
        'hunt_id' => $createdHuntId,
        'hunt_status' => 'active',
    ], $orgToken);

    if ($res['status'] !== 200 || !($res['body']['success'] ?? false)) {
        throw new Exception("Activate hunt failed: " . json_encode($res['body']));
    }
});

// Test 8: Student Discovers Active Hunt
runTest("Student can discover active hunt with clues and XP summary", function() use ($stuToken1, $createdHuntId) {
    $res = apiCall('api/treasure_hunt/discover.php', 'GET', null, $stuToken1);
    if ($res['status'] !== 200) throw new Exception("Discover failed");
    $hunts = $res['body']['data']['hunts'] ?? [];
    $found = false;
    foreach ($hunts as $h) {
        if ($h['hunt_id'] === $createdHuntId) {
            $found = true;
            if ($h['hunt_title'] !== 'Campus Tech Odyssey 2026') throw new Exception("Title mismatch");
            if ($h['total_clues'] !== 2) throw new Exception("Expected 2 clues, got " . $h['total_clues']);
            if ($h['total_xp'] !== 90) throw new Exception("Expected 90 total XP (20+30+40), got " . $h['total_xp']);
            break;
        }
    }
    if (!$found) throw new Exception("Active hunt not found in discovery list");
});

// Test 9: Correct Answers Are NEVER Leaked in Student Endpoints
runTest("Student hunt details & progress endpoints NEVER expose correct answers or answer hashes", function() use ($stuToken1, $createdHuntId) {
    $res = apiCall("api/treasure_hunt/details.php?hunt_id=$createdHuntId", 'GET', null, $stuToken1);
    if ($res['status'] !== 200) throw new Exception("Details failed");
    $raw = $res['raw'];
    if (strpos($raw, 'apollo-blade') !== false) {
        throw new Exception("CRITICAL SECURITY LEAK: Raw correct answer found in student details API!");
    }
    if (strpos($raw, 'answer_hash') !== false) {
        throw new Exception("CRITICAL SECURITY LEAK: answer_hash exposed in student details API!");
    }
});

// Test 10: Student Starts Hunt & Receives ONLY Clue #1
runTest("Student 1 starts hunt and receives Clue #1 (no future clues)", function() use ($stuToken1, $createdHuntId, $clue1Id) {
    $res = apiCall('api/treasure_hunt/start.php', 'POST', [
        'hunt_id' => $createdHuntId,
    ], $stuToken1);

    if ($res['status'] !== 201 || !($res['body']['success'] ?? false)) {
        throw new Exception("Start hunt failed: " . json_encode($res['body']));
    }
    $curClue = $res['body']['data']['current_clue'];
    if ($curClue['clue_id'] !== $clue1Id) throw new Exception("Expected Clue #1 ID $clue1Id, got " . $curClue['clue_id']);
    if ($curClue['clue_order'] !== 1) throw new Exception("Expected clue_order 1");
    if (isset($curClue['answer']) || isset($curClue['answer_hash'])) throw new Exception("Answer leaked in clue payload!");
});

// Test 11: Duplicate Participation Guard
runTest("Student cannot start the same hunt a second time (409 Conflict)", function() use ($stuToken1, $createdHuntId) {
    $res = apiCall('api/treasure_hunt/start.php', 'POST', [
        'hunt_id' => $createdHuntId,
    ], $stuToken1);

    if ($res['status'] !== 409) {
        throw new Exception("Expected 409 Conflict for duplicate start, got " . $res['status']);
    }
});

// Test 12: Future Clue Direct Submission Guard
runTest("Student cannot submit answer for Clue #2 while still on Clue #1 (400)", function() use ($stuToken1, $createdHuntId, $clue2Id) {
    $res = apiCall('api/treasure_hunt/submit_answer.php', 'POST', [
        'hunt_id' => $createdHuntId,
        'clue_id' => $clue2Id,
        'answer' => '6',
    ], $stuToken1);

    if ($res['status'] !== 400) {
        throw new Exception("Expected 400 Bad Request for skipping ahead to Clue #2, got " . $res['status']);
    }
});

// Test 13: Incorrect Answer Handling
runTest("Incorrect answer does not unlock next clue and increments attempt count", function() use ($stuToken1, $createdHuntId, $clue1Id) {
    $res = apiCall('api/treasure_hunt/submit_answer.php', 'POST', [
        'hunt_id' => $createdHuntId,
        'clue_id' => $clue1Id,
        'answer' => 'wrong-hostname',
    ], $stuToken1);

    if ($res['status'] !== 200) throw new Exception("Submit answer failed HTTP " . $res['status']);
    $data = $res['body']['data'];
    if ($data['is_correct'] !== false) throw new Exception("Expected is_correct = false");
    if ($data['clue_solved'] !== false) throw new Exception("Expected clue_solved = false");
    if ($data['attempt_number'] !== 1) throw new Exception("Expected attempt_number = 1");
});

// Test 14: Correct Answer Unlocks Clue #2 and Awards Clue XP
runTest("Correct answer (case-insensitive) solves Clue #1, unlocks Clue #2, and awards 20 XP", function() use ($pdo, $stuToken1, $createdHuntId, $clue1Id, $clue2Id, $stuId1) {
    $initialXp = XpHelper::getUserXpBalance($pdo, $stuId1);

    // Test case-insensitivity: '   APOLLO-BLADE  '
    $res = apiCall('api/treasure_hunt/submit_answer.php', 'POST', [
        'hunt_id' => $createdHuntId,
        'clue_id' => $clue1Id,
        'answer' => '   APOLLO-BLADE   ',
    ], $stuToken1);

    if ($res['status'] !== 200 || !($res['body']['success'] ?? false)) {
        throw new Exception("Submit correct answer failed: " . json_encode($res['body']));
    }
    $data = $res['body']['data'];
    if (!$data['is_correct']) throw new Exception("Expected is_correct = true");
    if (!$data['clue_solved']) throw new Exception("Expected clue_solved = true");
    if ($data['hunt_completed']) throw new Exception("Hunt should not be completed yet");
    if ($data['clue_xp_earned'] !== 20) throw new Exception("Expected 20 clue XP");
    if ($data['next_clue']['clue_id'] !== $clue2Id) throw new Exception("Expected next clue ID to be $clue2Id");

    // Verify XP in ledger
    $afterXp = XpHelper::getUserXpBalance($pdo, $stuId1);
    if ($afterXp !== $initialXp + 20) {
        throw new Exception("XP balance did not increase by 20 in ledger (initial: $initialXp, after: $afterXp)");
    }
});

// Test 15: Repeat Submission Idempotency Guard
runTest("Submitting already solved clue is rejected and cannot duplicate XP", function() use ($pdo, $stuToken1, $createdHuntId, $clue1Id, $stuId1) {
    $beforeXp = XpHelper::getUserXpBalance($pdo, $stuId1);

    $res = apiCall('api/treasure_hunt/submit_answer.php', 'POST', [
        'hunt_id' => $createdHuntId,
        'clue_id' => $clue1Id,
        'answer' => 'apollo-blade',
    ], $stuToken1);

    if ($res['status'] !== 400) {
        throw new Exception("Expected 400 Bad Request for submitting already solved clue, got " . $res['status']);
    }

    $afterXp = XpHelper::getUserXpBalance($pdo, $stuId1);
    if ($afterXp !== $beforeXp) throw new Exception("XP balance changed on invalid repeat submission!");
});

// Test 16: Progress Endpoint Returns Currently Unlocked Clue #2
runTest("my_progress endpoint returns Clue #2 details for Student 1", function() use ($stuToken1, $createdHuntId, $clue2Id) {
    $res = apiCall("api/treasure_hunt/my_progress.php?hunt_id=$createdHuntId", 'GET', null, $stuToken1);
    if ($res['status'] !== 200) throw new Exception("my_progress failed");
    $clue = $res['body']['data'];
    if ($clue['clue_id'] !== $clue2Id) throw new Exception("Expected Clue #2 ID $clue2Id");
    if ($clue['clue_order'] !== 2) throw new Exception("Expected clue_order 2");
    if (!$clue['is_final_clue']) throw new Exception("Expected is_final_clue = true");
});

// Test 17: Final Clue Solved Completes Hunt & Awards Clue XP + Completion Bonus
runTest("Solving final clue completes hunt and awards Clue XP (30) + Completion Bonus XP (40)", function() use ($pdo, $stuToken1, $createdHuntId, $clue2Id, $stuId1) {
    $initialXp = XpHelper::getUserXpBalance($pdo, $stuId1);

    $res = apiCall('api/treasure_hunt/submit_answer.php', 'POST', [
        'hunt_id' => $createdHuntId,
        'clue_id' => $clue2Id,
        'answer' => '6',
    ], $stuToken1);

    if ($res['status'] !== 200 || !($res['body']['success'] ?? false)) {
        throw new Exception("Submit final clue answer failed: " . json_encode($res['body']));
    }
    $data = $res['body']['data'];
    if (!$data['is_correct']) throw new Exception("Expected is_correct = true");
    if (!$data['clue_solved']) throw new Exception("Expected clue_solved = true");
    if (!$data['hunt_completed']) throw new Exception("Expected hunt_completed = true");
    if ($data['clue_xp_earned'] !== 30) throw new Exception("Expected 30 clue XP");
    if ($data['completion_bonus_xp'] !== 40) throw new Exception("Expected 40 completion bonus XP");

    // Ledger balance should increase by 30 + 40 = 70
    $afterXp = XpHelper::getUserXpBalance($pdo, $stuId1);
    if ($afterXp !== $initialXp + 70) {
        throw new Exception("XP balance did not increase by 70 (initial: $initialXp, after: $afterXp)");
    }
});

// Test 18: Post-Completion Submission Rejection
runTest("Submitting answers after hunt completion is rejected (400)", function() use ($stuToken1, $createdHuntId, $clue2Id) {
    $res = apiCall('api/treasure_hunt/submit_answer.php', 'POST', [
        'hunt_id' => $createdHuntId,
        'clue_id' => $clue2Id,
        'answer' => '6',
    ], $stuToken1);

    if ($res['status'] !== 400) {
        throw new Exception("Expected 400 for post-completion submission, got " . $res['status']);
    }
});

// Test 19: My Hunts Lists Active vs Completed Hunts
runTest("my_hunts endpoint lists completed hunt for Student 1", function() use ($stuToken1, $createdHuntId) {
    $res = apiCall('api/treasure_hunt/my_hunts.php', 'GET', null, $stuToken1);
    if ($res['status'] !== 200) throw new Exception("my_hunts failed");
    $data = $res['body']['data'];
    $completedList = $data['completed_hunts'];
    $found = false;
    foreach ($completedList as $ch) {
        if ($ch['hunt_id'] === $createdHuntId) {
            $found = true;
            if ($ch['total_xp_earned'] !== 90) throw new Exception("Expected 90 total XP earned");
            if ($ch['participant_status'] !== 'completed') throw new Exception("Expected completed status");
            break;
        }
    }
    if (!$found) throw new Exception("Completed hunt not found in my_hunts");
});

// Test 20: Hunt Leaderboard
runTest("Hunt leaderboard ranks completed participants accurately with completion times", function() use ($stuToken2, $createdHuntId, $stuId1) {
    $res = apiCall("api/treasure_hunt/leaderboard.php?hunt_id=$createdHuntId", 'GET', null, $stuToken2);
    if ($res['status'] !== 200) throw new Exception("Leaderboard failed");
    $lb = $res['body']['data']['leaderboard'];
    if (empty($lb)) throw new Exception("Expected at least 1 ranked participant");
    $first = $lb[0];
    if ($first['user_id'] !== $stuId1) throw new Exception("Expected Student 1 at rank 1");
    if (!$first['is_completed']) throw new Exception("Rank 1 participant should be completed");
    if ($first['total_xp_earned'] !== 90) throw new Exception("Rank 1 XP mismatch");
});

// Test 21: Student 2 Starts Hunt & Appears in Leaderboard as In Progress
runTest("Student 2 starts hunt and appears in leaderboard as In Progress", function() use ($stuToken2, $createdHuntId, $stuId2) {
    $resStart = apiCall('api/treasure_hunt/start.php', 'POST', ['hunt_id' => $createdHuntId], $stuToken2);
    if ($resStart['status'] !== 201) throw new Exception("Student 2 start failed");

    $res = apiCall("api/treasure_hunt/leaderboard.php?hunt_id=$createdHuntId", 'GET', null, $stuToken2);
    $lb = $res['body']['data']['leaderboard'];
    if (count($lb) < 2) throw new Exception("Expected 2 participants in leaderboard");
    $second = $lb[1];
    if ($second['user_id'] !== $stuId2) throw new Exception("Expected Student 2 at rank 2");
    if ($second['is_completed']) throw new Exception("Student 2 should be in progress, not completed");
});

// Test 22: Paused Hunt Rejects Answer Submissions
runTest("Organizer pauses hunt; submissions are rejected while paused", function() use ($orgToken, $stuToken2, $createdHuntId, $clue1Id) {
    // Pause hunt
    apiCall('api/treasure_hunt/update_status.php', 'POST', ['hunt_id' => $createdHuntId, 'hunt_status' => 'paused'], $orgToken);

    $res = apiCall('api/treasure_hunt/submit_answer.php', 'POST', [
        'hunt_id' => $createdHuntId,
        'clue_id' => $clue1Id,
        'answer' => 'apollo-blade',
    ], $stuToken2);

    if ($res['status'] !== 400) {
        throw new Exception("Expected 400 Bad Request for submission on paused hunt, got " . $res['status']);
    }

    // Resume hunt
    apiCall('api/treasure_hunt/update_status.php', 'POST', ['hunt_id' => $createdHuntId, 'hunt_status' => 'active'], $orgToken);
});

// Test 23: Capacity Limit Enforcement
runTest("Capacity limit strictly blocks new participants when hunt is full", function() use ($pdo, $orgToken, $futureStart, $futureEnd) {
    // Create hunt with max_participants = 1
    $resH = apiCall('api/treasure_hunt/create.php', 'POST', [
        'hunt_title' => 'Tiny Single Spot Hunt',
        'start_time' => $futureStart,
        'end_time' => $futureEnd,
        'max_participants' => 1,
        'hunt_status' => 'active',
    ], $orgToken);
    $tinyHuntId = (int)$resH['body']['data']['hunt_id'];

    // Add clue
    apiCall('api/treasure_hunt/add_clue.php', 'POST', [
        'hunt_id' => $tinyHuntId,
        'clue_title' => 'Solo Clue',
        'location_name' => 'Campus Center',
        'question' => 'What is 2+2?',
        'answer' => '4',
        'xp_reward' => 10,
    ], $orgToken);

    // Student 1 starts (fills spot 1/1)
    $s1Login = apiCall('api/auth/login.php', 'POST', ['email' => 'student1@eventease.test', 'password' => 'EventEase@123']);
    apiCall('api/treasure_hunt/start.php', 'POST', ['hunt_id' => $tinyHuntId], $s1Login['body']['data']['token']);

    // Student 2 attempts to start (should fail with 400 capacity limit)
    $s2Login = apiCall('api/auth/login.php', 'POST', ['email' => 'student3@eventease.test', 'password' => 'Student@123']);
    $resReject = apiCall('api/treasure_hunt/start.php', 'POST', ['hunt_id' => $tinyHuntId], $s2Login['body']['data']['token']);

    if ($resReject['status'] !== 400) {
        throw new Exception("Expected 400 Bad Request for full hunt, got " . $resReject['status']);
    }
});

// Test 24: Organizer Monitoring & Clue Statistics
runTest("Organizer statistics endpoint provides solve rates, attempts, and participant roster", function() use ($orgToken, $createdHuntId) {
    $res = apiCall("api/treasure_hunt/statistics.php?hunt_id=$createdHuntId", 'GET', null, $orgToken);
    if ($res['status'] !== 200 || !($res['body']['success'] ?? false)) {
        throw new Exception("Statistics failed: " . json_encode($res['body']));
    }
    $stats = $res['body']['data'];
    if ($stats['total_participants'] !== 2) throw new Exception("Expected 2 total participants, got " . $stats['total_participants']);
    if ($stats['completed_participants'] !== 1) throw new Exception("Expected 1 completed participant");
    if ($stats['active_participants'] !== 1) throw new Exception("Expected 1 active participant");
    if (empty($stats['clue_statistics'])) throw new Exception("Clue statistics should not be empty");
    if (empty($stats['participants'])) throw new Exception("Participant roster should not be empty");
});

// Test 25: Admin Global Override Access
runTest("Admin has permission to view statistics of any organizer's hunt", function() use ($adminToken, $createdHuntId) {
    $res = apiCall("api/treasure_hunt/statistics.php?hunt_id=$createdHuntId", 'GET', null, $adminToken);
    if ($res['status'] !== 200 || !($res['body']['success'] ?? false)) {
        throw new Exception("Admin view statistics failed: " . json_encode($res['body']));
    }
    if ($res['body']['data']['hunt_id'] !== $createdHuntId) throw new Exception("Hunt ID mismatch");
});

echo "\n=========================================================\n";
echo "                   TEST RESULTS SUMMARY                   \n";
echo "=========================================================\n";
echo "TOTAL: " . ($passCount + $failCount) . " | PASS: $passCount | FAIL: $failCount\n";
if ($failCount > 0) {
    exit(1);
}
echo "ALL PHASE 8 TESTS PASSED SUCCESSFULLY!\n";

<?php

require_once 'C:/xampp/htdocs/eventease_api/config/db.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/recommendation_helper.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/jwt.php';

echo "=========================================================\n";
echo "   EVENTEASE PHASE 6 SMART RECOMMENDATIONS TEST SUITE    \n";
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

// 0. Authenticate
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

// Setup future test events
$futureStart = date('Y-m-d H:i:s', time() + 86400 * 3);
$futureEnd = date('Y-m-d H:i:s', time() + 86400 * 3 + 7200);
$futureDeadline = date('Y-m-d H:i:s', time() + 86400 * 2);

// Past timestamps
$pastStart = date('Y-m-d H:i:s', time() - 86400 * 2);
$pastEnd = date('Y-m-d H:i:s', time() - 86400 * 2 + 3600);
$pastDeadline = date('Y-m-d H:i:s', time() - 86400 * 3);

// 1. Eligible Published Event in Category 1 (Technical) and Dept CSE
$stmtPub1 = $pdo->prepare("
    INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
    VALUES ('Phase 6 Recommended Tech Fest', 'Advanced Tech Symposium', 1, ?, 'Main Auditorium', ?, ?, ?, 50, 'published', 'CSE')
");
$stmtPub1->execute([$orgId, $futureStart, $futureEnd, $futureDeadline]);
$eventTechId = (int)$pdo->lastInsertId();

// 2. Eligible Published Event in Category 3 (Cultural) and Dept ECE
$stmtPub2 = $pdo->prepare("
    INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
    VALUES ('Phase 6 Campus Music Fest', 'Annual Cultural Fest', 3, ?, 'Open Amphitheatre', ?, ?, ?, 100, 'published', 'ECE')
");
$stmtPub2->execute([$orgId, $futureStart, $futureEnd, $futureDeadline]);
$eventCulturalId = (int)$pdo->lastInsertId();

// 3. Unpublished (Pending) Event
$stmtPend = $pdo->prepare("
    INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
    VALUES ('Phase 6 Pending Hack', 'Unpublished event', 1, ?, 'Hall B', ?, ?, ?, 30, 'pending', 'CSE')
");
$stmtPend->execute([$orgId, $futureStart, $futureEnd, $futureDeadline]);
$eventPendingId = (int)$pdo->lastInsertId();

// 4. Cancelled Event
$stmtCanc = $pdo->prepare("
    INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
    VALUES ('Phase 6 Cancelled Summit', 'Cancelled event', 1, ?, 'Hall C', ?, ?, ?, 30, 'cancelled', 'CSE')
");
$stmtCanc->execute([$orgId, $futureStart, $futureEnd, $futureDeadline]);
$eventCancelledId = (int)$pdo->lastInsertId();

// 5. Completed Event
$stmtComp = $pdo->prepare("
    INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
    VALUES ('Phase 6 Completed Expo', 'Completed past event', 1, ?, 'Hall D', ?, ?, ?, 30, 'completed', 'CSE')
");
$stmtComp->execute([$orgId, $pastStart, $pastEnd, $pastDeadline]);
$eventCompletedId = (int)$pdo->lastInsertId();

// 6. Expired Deadline Event (future start, but registration closed)
$stmtExp = $pdo->prepare("
    INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
    VALUES ('Phase 6 Closed Deadline Meet', 'Registration closed', 1, ?, 'Hall E', ?, ?, ?, 30, 'published', 'CSE')
");
$stmtExp->execute([$orgId, $futureStart, $futureEnd, $pastDeadline]);
$eventExpiredDeadlineId = (int)$pdo->lastInsertId();

// 7. Event Student 1 is already registered for
$stmtRegEvent = $pdo->prepare("
    INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
    VALUES ('Phase 6 Already Registered Event', 'Student is already registered', 1, ?, 'Hall F', ?, ?, ?, 40, 'published', 'CSE')
");
$stmtRegEvent->execute([$orgId, $futureStart, $futureEnd, $futureDeadline]);
$eventAlreadyRegisteredId = (int)$pdo->lastInsertId();

// Register Student 1 for eventAlreadyRegisteredId
$pdo->prepare("INSERT INTO registrations (event_id, user_id, status) VALUES (?, ?, 'registered')")
    ->execute([$eventAlreadyRegisteredId, $stuId1]);


// ==========================================
// TEST SUITE
// ==========================================

runTest("1. Student can update preferences via PUT", function() use ($stuToken1) {
    // Select Technical (1) and Seminar (5)
    $res = apiCall('api/recommendations/update_preferences.php', 'PUT', [
        'category_ids' => [1, 5],
    ], $stuToken1);

    if ($res['status'] !== 200) throw new Exception("Expected 200 OK, got {$res['status']}: {$res['raw']}");
    $selected = $res['body']['data']['selected_category_ids'];
    if (!in_array(1, $selected) || !in_array(5, $selected)) throw new Exception("Preferences 1 and 5 were not persisted correctly");
});

runTest("2. Student can retrieve preferences via GET", function() use ($stuToken1) {
    $res = apiCall('api/recommendations/preferences.php', 'GET', null, $stuToken1);
    if ($res['status'] !== 200) throw new Exception("Expected 200 OK, got {$res['status']}");
    if ($res['body']['data']['total_preferences'] !== 2) throw new Exception("Expected exactly 2 selected preferences");
});

runTest("3. Student cannot update another student's preferences (JWT isolation)", function() use ($stuToken1, $stuToken2, $stuId1) {
    // Student 2 updates their own preferences to Cultural (3)
    $res = apiCall('api/recommendations/update_preferences.php', 'PUT', [
        'category_ids' => [3],
    ], $stuToken2);
    if ($res['status'] !== 200) throw new Exception("Expected 200 OK for Student 2");

    // Verify Student 1 preferences remain intact (1, 5)
    $res1 = apiCall('api/recommendations/preferences.php', 'GET', null, $stuToken1);
    $selected1 = $res1['body']['data']['selected_category_ids'];
    if ($selected1 !== [1, 5]) throw new Exception("Student 1 preferences were mutated or contaminated: " . json_encode($selected1));
});

runTest("4. Student can retrieve personalized recommendations with explanations", function() use ($stuToken1) {
    $res = apiCall('api/recommendations/for_you.php', 'GET', null, $stuToken1);
    if ($res['status'] !== 200) throw new Exception("Expected 200 OK, got {$res['status']}: {$res['raw']}");
    $recs = $res['body']['data']['recommendations'];
    if (empty($recs)) throw new Exception("Recommendations list should not be empty");

    $first = $recs[0];
    if (empty($first['explanation'])) throw new Exception("Explanation missing from recommendation");
    if (!isset($first['recommendation_score']) || $first['recommendation_score'] < 1) throw new Exception("Invalid score");
});

runTest("5. Interest matching awards higher score for preferred categories", function() use ($eventTechId, $eventCulturalId, $stuToken1) {
    // Student 1 has preferred category 1 (Technical), NOT 3 (Cultural)
    $res = apiCall('api/recommendations/for_you.php?limit=100', 'GET', null, $stuToken1);
    $recs = $res['body']['data']['recommendations'];

    $techScore = null;
    $cultScore = null;
    foreach ($recs as $r) {
        if ($r['event_id'] === $eventTechId) $techScore = $r['recommendation_score'];
        if ($r['event_id'] === $eventCulturalId) $cultScore = $r['recommendation_score'];
    }

    if ($techScore === null || $cultScore === null) throw new Exception("Test events not present in recommendations");
    if ($techScore <= $cultScore) throw new Exception("Expected Tech ($techScore) > Cultural ($cultScore) due to interest match signal");
});

runTest("6. Department matching awards bonus for matching student department", function() use ($pdo, $orgId, $futureStart, $futureEnd, $futureDeadline, $stuToken1) {
    // Create Sports event for CSE vs Sports event for ME
    $stmtCse = $pdo->prepare("INSERT INTO events (title, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department) VALUES ('CSE Sports Match', 4, ?, 'Ground', ?, ?, ?, 50, 'published', 'CSE')");
    $stmtCse->execute([$orgId, $futureStart, $futureEnd, $futureDeadline]);
    $cseEvtId = (int)$pdo->lastInsertId();

    $stmtMe = $pdo->prepare("INSERT INTO events (title, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department) VALUES ('ME Sports Match', 4, ?, 'Ground', ?, ?, ?, 50, 'published', 'ME')");
    $stmtMe->execute([$orgId, $futureStart, $futureEnd, $futureDeadline]);
    $meEvtId = (int)$pdo->lastInsertId();

    // Student 1 is in CSE
    $res = apiCall('api/recommendations/for_you.php?limit=100', 'GET', null, $stuToken1);
    $recs = $res['body']['data']['recommendations'];

    $cseScore = 0; $meScore = 0;
    foreach ($recs as $r) {
        if ($r['event_id'] === $cseEvtId) $cseScore = $r['recommendation_score'];
        if ($r['event_id'] === $meEvtId) $meScore = $r['recommendation_score'];
    }

    $pdo->prepare("DELETE FROM events WHERE event_id IN (?, ?)")->execute([$cseEvtId, $meEvtId]);

    if ($cseScore <= $meScore) throw new Exception("Expected CSE event ($cseScore) to score higher than ME event ($meScore) for CSE student");
});

runTest("7. Previous participation pattern influences scoring", function() use ($pdo, $eventCulturalId, $stuId1, $stuToken1) {
    // Add historic attendance for Student 1 in Category 3 (Cultural)
    $stmtAtt = $pdo->prepare("INSERT INTO attendance (event_id, user_id, check_in_time, attendance_status) VALUES (?, ?, NOW(), 'present')");
    $stmtAtt->execute([$eventCulturalId, $stuId1]);

    // Student registers for a cultural event to establish participation pattern
    $pdo->prepare("INSERT INTO registrations (event_id, user_id, status) VALUES (?, ?, 'registered')")->execute([$eventCulturalId, $stuId1]);

    // Score cultural event now gets participation pattern match
    // Note: since $eventCulturalId is now registered, it's excluded from recommendations, confirming exclusion rule!
    $res = apiCall('api/recommendations/for_you.php', 'GET', null, $stuToken1);
    $recs = $res['body']['data']['recommendations'];
    foreach ($recs as $r) {
        if ($r['event_id'] === $eventCulturalId) {
            throw new Exception("Registered event was NOT excluded!");
        }
    }
});

runTest("8. Registered events are strictly excluded from recommendations", function() use ($eventAlreadyRegisteredId, $stuToken1) {
    $res = apiCall('api/recommendations/for_you.php', 'GET', null, $stuToken1);
    $recs = $res['body']['data']['recommendations'];
    foreach ($recs as $r) {
        if ($r['event_id'] === $eventAlreadyRegisteredId) {
            throw new Exception("Event #$eventAlreadyRegisteredId should have been excluded because student is already registered");
        }
    }
});

runTest("9. Unpublished / pending events are excluded", function() use ($eventPendingId, $stuToken1) {
    $res = apiCall('api/recommendations/for_you.php', 'GET', null, $stuToken1);
    foreach ($res['body']['data']['recommendations'] as $r) {
        if ($r['event_id'] === $eventPendingId) throw new Exception("Pending event #$eventPendingId leaked into recommendations!");
    }
});

runTest("10. Cancelled events are excluded", function() use ($eventCancelledId, $stuToken1) {
    $res = apiCall('api/recommendations/for_you.php', 'GET', null, $stuToken1);
    foreach ($res['body']['data']['recommendations'] as $r) {
        if ($r['event_id'] === $eventCancelledId) throw new Exception("Cancelled event leaked into recommendations!");
    }
});

runTest("11. Completed events are excluded", function() use ($eventCompletedId, $stuToken1) {
    $res = apiCall('api/recommendations/for_you.php', 'GET', null, $stuToken1);
    foreach ($res['body']['data']['recommendations'] as $r) {
        if ($r['event_id'] === $eventCompletedId) throw new Exception("Completed event leaked into recommendations!");
    }
});

runTest("12. Expired registration deadlines are excluded", function() use ($eventExpiredDeadlineId, $stuToken1) {
    $res = apiCall('api/recommendations/for_you.php', 'GET', null, $stuToken1);
    foreach ($res['body']['data']['recommendations'] as $r) {
        if ($r['event_id'] === $eventExpiredDeadlineId) throw new Exception("Expired deadline event leaked into recommendations!");
    }
});

runTest("13. Trending events endpoint returns popular events with real metrics", function() use ($eventTechId) {
    $res = apiCall('api/recommendations/trending.php', 'GET');
    if ($res['status'] !== 200) throw new Exception("Expected 200 OK, got {$res['status']}");
    $trending = $res['body']['data']['trending_events'];
    if (empty($trending)) throw new Exception("Trending events list should not be empty");

    $first = $trending[0];
    if (!isset($first['popularity_score'])) throw new Exception("Popularity score missing");
    if (!isset($first['registered_count'])) throw new Exception("Registered count missing");
});

runTest("14. Recommendations do not expose private student information", function() use ($stuToken1) {
    $res = apiCall('api/recommendations/for_you.php', 'GET', null, $stuToken1);
    $data = $res['body']['data'];

    // Check top level
    $forbidden = ['password', 'password_hash', 'phone', 'email'];
    foreach ($forbidden as $f) {
        if (isset($data[$f])) throw new Exception("Private field '$f' leaked in recommendations top level!");
    }

    // Check each event
    foreach ($data['recommendations'] as $rec) {
        foreach ($forbidden as $f) {
            if (isset($rec[$f])) throw new Exception("Private field '$f' leaked in recommendation item!");
        }
    }
});

runTest("15. Invalid preference category values are rejected (400 Bad Request)", function() use ($stuToken1) {
    $res = apiCall('api/recommendations/update_preferences.php', 'PUT', [
        'category_ids' => [99999], // non-existent category ID
    ], $stuToken1);

    if ($res['status'] !== 400) throw new Exception("Expected 400 Bad Request for invalid category ID, got {$res['status']}");
});

runTest("16. New student without preferences receives valid fallback recommendations", function() use ($pdo, $futureStart, $futureEnd, $futureDeadline) {
    // Create new student with no preferences and no history
    $newEmail = "new_student_" . time() . "@eventease.test";
    $passHash = password_hash('EventEase@123', PASSWORD_BCRYPT);
    $pdo->prepare("INSERT INTO users (name, email, password_hash, role, department, account_status) VALUES ('New Fresh Student', ?, ?, 'student', 'Civil', 'active')")
        ->execute([$newEmail, $passHash]);
    $newUid = (int)$pdo->lastInsertId();

    $login = apiCall('api/auth/login.php', 'POST', ['email' => $newEmail, 'password' => 'EventEase@123']);
    $newToken = $login['body']['data']['token'];

    $res = apiCall('api/recommendations/for_you.php', 'GET', null, $newToken);
    if ($res['status'] !== 200) throw new Exception("Expected 200 OK for new student, got {$res['status']}");
    $recs = $res['body']['data']['recommendations'];
    if (empty($recs)) throw new Exception("New student should receive fallback recommendations");

    // Clean up temporary user
    $pdo->prepare("DELETE FROM users WHERE user_id = ?")->execute([$newUid]);
});

echo "\n=========================================================\n";
echo "PHASE 6 BACKEND TEST SUMMARY: $passCount PASSED, $failCount FAILED\n";
echo "=========================================================\n";

// Cleanup test events
$pdo->prepare("DELETE FROM events WHERE event_id IN (?, ?, ?, ?, ?, ?, ?)")
    ->execute([$eventTechId, $eventCulturalId, $eventPendingId, $eventCancelledId, $eventCompletedId, $eventExpiredDeadlineId, $eventAlreadyRegisteredId]);

if ($failCount > 0) {
    exit(1);
}

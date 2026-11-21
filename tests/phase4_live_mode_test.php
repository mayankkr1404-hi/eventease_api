<?php

require_once 'C:/xampp/htdocs/eventease_api/config/db.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/live_helper.php';
require_once 'C:/xampp/htdocs/eventease_api/utils/jwt.php';

echo "=========================================================\n";
echo "   EVENTEASE PHASE 4 LIVE EVENT MODE BACKEND TEST SUITE  \n";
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

// 0. Setup authentication for Student, Organizer 1, Organizer 2, Admin
$stuLogin = apiCall('api/auth/login.php', 'POST', ['email' => 'student1@eventease.test', 'password' => 'EventEase@123']);
if ($stuLogin['status'] !== 200) throw new Exception("Student login failed");
$stuToken = $stuLogin['body']['data']['token'];
$stuId = (int) $stuLogin['body']['data']['user']['user_id'];

$orgLogin = apiCall('api/auth/login.php', 'POST', ['email' => 'student2@eventease.test', 'password' => 'Organizer@123']);
if ($orgLogin['status'] !== 200) throw new Exception("Organizer 1 login failed");
$orgToken = $orgLogin['body']['data']['token'];
$orgId = (int) $orgLogin['body']['data']['user']['user_id'];

$admLogin = apiCall('api/auth/login.php', 'POST', ['email' => 'admin1@eventease.test', 'password' => 'Admin@123']);
if ($admLogin['status'] !== 200) throw new Exception("Admin login failed");
$admToken = $admLogin['body']['data']['token'];
$admId = (int) $admLogin['body']['data']['user']['user_id'];

// Create temporary published event owned by Organizer 1
$start = date('Y-m-d H:i:s', time() + 3600);
$end = date('Y-m-d H:i:s', time() + 7200);
$deadline = date('Y-m-d H:i:s', time() + 1800);

$stmt = $pdo->prepare("
    INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
    VALUES ('Phase 4 Live Hackathon 2026', 'Testing Live Event Mode', 1, ?, 'Main Auditorium', ?, ?, ?, 50, 'published', 'CSE')
");
$stmt->execute([$orgId, $start, $end, $deadline]);
$testEventId = (int) $pdo->lastInsertId();

// Create temporary unapproved event (status = 'pending')
$stmtUnapp = $pdo->prepare("
    INSERT INTO events (title, description, category_id, organizer_id, venue, start_time, end_time, registration_deadline, capacity, status, department)
    VALUES ('Unapproved Event', 'Testing pending restriction', 1, ?, 'Room 202', ?, ?, ?, 20, 'pending', 'ECE')
");
$stmtUnapp->execute([$orgId, $start, $end, $deadline]);
$unapprovedEventId = (int) $pdo->lastInsertId();

try {
    // TEST 1: Student can view eligible published event's Live Mode status
    runTest("Student can view published event Live Mode status", function() use ($testEventId, $stuToken) {
        $res = apiCall("api/live/status.php?event_id=$testEventId", 'GET', null, $stuToken);
        if ($res['status'] !== 200) {
            throw new Exception("Expected 200 OK, got HTTP {$res['status']}: {$res['raw']}");
        }
        $data = $res['body']['data'];
        if ($data['live_session']['status'] !== 'not_started') {
            throw new Exception("Initial status should be 'not_started', got '{$data['live_session']['status']}'");
        }
        if ($data['is_organizer'] !== false) {
            throw new Exception("Student should not be marked as organizer");
        }
    });

    // TEST 2: Unauthenticated users cannot start Live Mode
    runTest("Unauthenticated user cannot start Live Mode (401)", function() use ($testEventId) {
        $res = apiCall("api/live/start.php", 'POST', ['event_id' => $testEventId]);
        if ($res['status'] !== 401) {
            throw new Exception("Expected 401 Unauthorized, got HTTP {$res['status']}");
        }
    });

    // TEST 3: Student cannot start Live Mode
    runTest("Student cannot start Live Mode (403 Forbidden)", function() use ($testEventId, $stuToken) {
        $res = apiCall("api/live/start.php", 'POST', ['event_id' => $testEventId], $stuToken);
        if ($res['status'] !== 403) {
            throw new Exception("Expected 403 Forbidden for student, got HTTP {$res['status']}");
        }
    });

    // TEST 4: Organizer cannot start an unapproved event
    runTest("Organizer cannot start Live Mode for an unapproved event (400)", function() use ($unapprovedEventId, $orgToken) {
        $res = apiCall("api/live/start.php", 'POST', ['event_id' => $unapprovedEventId], $orgToken);
        if ($res['status'] !== 400) {
            throw new Exception("Expected 400 Bad Request, got HTTP {$res['status']}: {$res['raw']}");
        }
    });

    // TEST 5: Organizer can start Live Mode for their own approved event
    runTest("Organizer can start Live Mode for owned approved event (200)", function() use ($testEventId, $orgToken) {
        $res = apiCall("api/live/start.php", 'POST', ['event_id' => $testEventId], $orgToken);
        if ($res['status'] !== 200) {
            throw new Exception("Expected 200 OK, got HTTP {$res['status']}: {$res['raw']}");
        }
        if ($res['body']['data']['status'] !== 'live') {
            throw new Exception("Status should be 'live', got '{$res['body']['data']['status']}'");
        }
    });

    // TEST 6: Invalid state transition: Starting an already live event is rejected
    runTest("Starting an already live event is rejected with 400", function() use ($testEventId, $orgToken) {
        $res = apiCall("api/live/start.php", 'POST', ['event_id' => $testEventId], $orgToken);
        if ($res['status'] !== 400) {
            throw new Exception("Expected 400 Bad Request for duplicate start, got HTTP {$res['status']}");
        }
    });

    // TEST 7: Organizer can pause Live Mode
    runTest("Organizer can pause Live Mode (200)", function() use ($testEventId, $orgToken) {
        $res = apiCall("api/live/pause.php", 'POST', ['event_id' => $testEventId], $orgToken);
        if ($res['status'] !== 200) {
            throw new Exception("Expected 200 OK, got HTTP {$res['status']}: {$res['raw']}");
        }
        if ($res['body']['data']['status'] !== 'paused') {
            throw new Exception("Status should be 'paused'");
        }
    });

    // TEST 8: Invalid state transition: Pausing when already paused is rejected
    runTest("Pausing when already paused is rejected with 400", function() use ($testEventId, $orgToken) {
        $res = apiCall("api/live/pause.php", 'POST', ['event_id' => $testEventId], $orgToken);
        if ($res['status'] !== 400) {
            throw new Exception("Expected 400 Bad Request, got HTTP {$res['status']}");
        }
    });

    // TEST 9: Organizer can resume paused Live Mode
    runTest("Organizer can resume paused Live Mode (200)", function() use ($testEventId, $orgToken) {
        $res = apiCall("api/live/resume.php", 'POST', ['event_id' => $testEventId], $orgToken);
        if ($res['status'] !== 200) {
            throw new Exception("Expected 200 OK, got HTTP {$res['status']}: {$res['raw']}");
        }
        if ($res['body']['data']['status'] !== 'live') {
            throw new Exception("Status should be 'live'");
        }
    });

    // TEST 10: Organizer can publish a live announcement
    $createdAnnouncementId = null;
    runTest("Organizer can publish a live announcement (201)", function() use ($testEventId, $orgToken, &$createdAnnouncementId) {
        $res = apiCall("api/live/create_announcement.php", 'POST', [
            'event_id' => $testEventId,
            'title' => 'Keynote Starting in 10 Mins',
            'message' => 'Please take your seats in Auditorium Hall B.',
            'announcement_type' => 'important'
        ], $orgToken);
        if ($res['status'] !== 201) {
            throw new Exception("Expected 201 Created, got HTTP {$res['status']}: {$res['raw']}");
        }
        $createdAnnouncementId = (int) $res['body']['data']['announcement_id'];
        if ($createdAnnouncementId < 1) {
            throw new Exception("Invalid announcement_id returned");
        }
    });

    // TEST 11: Student cannot publish an announcement
    runTest("Student cannot publish an announcement (403)", function() use ($testEventId, $stuToken) {
        $res = apiCall("api/live/create_announcement.php", 'POST', [
            'event_id' => $testEventId,
            'title' => 'Unauthorized Post',
            'message' => 'Student trying to post',
            'announcement_type' => 'general'
        ], $stuToken);
        if ($res['status'] !== 403) {
            throw new Exception("Expected 403 Forbidden, got HTTP {$res['status']}");
        }
    });

    // TEST 12: Announcement validation rejects invalid inputs
    runTest("Announcement validation rejects empty title or message (400)", function() use ($testEventId, $orgToken) {
        $res = apiCall("api/live/create_announcement.php", 'POST', [
            'event_id' => $testEventId,
            'title' => '',
            'message' => '',
            'announcement_type' => 'general'
        ], $orgToken);
        if ($res['status'] !== 400) {
            throw new Exception("Expected 400 Bad Request, got HTTP {$res['status']}");
        }
    });

    // TEST 13: Organizer can update announcement
    runTest("Organizer can update their own announcement (200)", function() use ($createdAnnouncementId, $orgToken) {
        $res = apiCall("api/live/update_announcement.php", 'POST', [
            'announcement_id' => $createdAnnouncementId,
            'title' => 'Keynote Starting NOW',
            'message' => 'Seats are filling up quickly in Auditorium Hall B.',
            'announcement_type' => 'important'
        ], $orgToken);
        if ($res['status'] !== 200) {
            throw new Exception("Expected 200 OK, got HTTP {$res['status']}: {$res['raw']}");
        }
        if ($res['body']['data']['title'] !== 'Keynote Starting NOW') {
            throw new Exception("Title not updated");
        }
    });

    // TEST 14: Organizer can create schedule item
    $createdScheduleItemId = null;
    runTest("Organizer can create a schedule item (201)", function() use ($testEventId, $orgToken, &$createdScheduleItemId) {
        $s1 = date('Y-m-d H:i:s', time() + 600);
        $e1 = date('Y-m-d H:i:s', time() + 3600);

        $res = apiCall("api/live/create_schedule_item.php", 'POST', [
            'event_id' => $testEventId,
            'title' => 'Opening Ceremony & Keynote',
            'description' => 'Welcome address and problem statement reveals',
            'venue' => 'Main Stage',
            'start_at' => $s1,
            'end_at' => $e1,
            'display_order' => 1,
            'status' => 'ongoing'
        ], $orgToken);
        if ($res['status'] !== 201) {
            throw new Exception("Expected 201 Created, got HTTP {$res['status']}: {$res['raw']}");
        }
        $createdScheduleItemId = (int) $res['body']['data']['item_id'];
    });

    // TEST 15: Invalid schedule times are rejected (end_at <= start_at)
    runTest("Schedule validation rejects end_at earlier than start_at (400)", function() use ($testEventId, $orgToken) {
        $res = apiCall("api/live/create_schedule_item.php", 'POST', [
            'event_id' => $testEventId,
            'title' => 'Invalid Timing Session',
            'start_at' => date('Y-m-d H:i:s', time() + 3600),
            'end_at' => date('Y-m-d H:i:s', time() + 1800), // earlier!
            'status' => 'upcoming'
        ], $orgToken);
        if ($res['status'] !== 400) {
            throw new Exception("Expected 400 Bad Request, got HTTP {$res['status']}");
        }
    });

    // TEST 16: Live statistics accurately reflect registration and attendance
    runTest("Live statistics return accurate registered and attendance counts", function() use ($pdo, $testEventId, $stuId) {
        // Register student and check in
        $pdo->exec("INSERT INTO registrations (event_id, user_id, status, registered_at) VALUES ($testEventId, $stuId, 'registered', NOW())");
        $pdo->exec("INSERT INTO attendance (event_id, user_id, attendance_status, check_in_time) VALUES ($testEventId, $stuId, 'present', NOW())");

        $res = apiCall("api/live/statistics.php?event_id=$testEventId", 'GET');
        if ($res['status'] !== 200) {
            throw new Exception("Expected 200 OK, got HTTP {$res['status']}: {$res['raw']}");
        }
        $stats = $res['body']['data'];
        if ($stats['registered_count'] < 1) {
            throw new Exception("Registered count should be >= 1");
        }
        if ($stats['attendance_count'] < 1) {
            throw new Exception("Attendance count should be >= 1");
        }
        if ($stats['attendance_percentage'] <= 0.0) {
            throw new Exception("Attendance percentage should be > 0.0");
        }
    });

    // TEST 17: Organizer can end Live Mode
    runTest("Organizer can end Live Mode (200)", function() use ($testEventId, $orgToken) {
        $res = apiCall("api/live/end.php", 'POST', ['event_id' => $testEventId], $orgToken);
        if ($res['status'] !== 200) {
            throw new Exception("Expected 200 OK, got HTTP {$res['status']}: {$res['raw']}");
        }
        if ($res['body']['data']['status'] !== 'ended') {
            throw new Exception("Status should be 'ended'");
        }
    });

    // TEST 18: Ended event cannot be restarted
    runTest("Ended event cannot be restarted via invalid state transition (400)", function() use ($testEventId, $orgToken) {
        $res = apiCall("api/live/start.php", 'POST', ['event_id' => $testEventId], $orgToken);
        if ($res['status'] !== 400) {
            throw new Exception("Expected 400 Bad Request, got HTTP {$res['status']}");
        }
    });

} finally {
    // Clean up test events
    $pdo->exec("DELETE FROM event_announcements WHERE event_id IN ($testEventId, $unapprovedEventId)");
    $pdo->exec("DELETE FROM event_schedule_items WHERE event_id IN ($testEventId, $unapprovedEventId)");
    $pdo->exec("DELETE FROM event_live_sessions WHERE event_id IN ($testEventId, $unapprovedEventId)");
    $pdo->exec("DELETE FROM attendance WHERE event_id IN ($testEventId, $unapprovedEventId)");
    $pdo->exec("DELETE FROM registrations WHERE event_id IN ($testEventId, $unapprovedEventId)");
    $pdo->exec("DELETE FROM events WHERE event_id IN ($testEventId, $unapprovedEventId)");
}

echo "\n=========================================================\n";
echo "PHASE 4 BACKEND TEST SUMMARY: $passCount PASSED, $failCount FAILED\n";
echo "=========================================================\n";

if ($failCount > 0) {
    exit(1);
}
exit(0);

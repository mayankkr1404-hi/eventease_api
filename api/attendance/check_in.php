
<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Only POST requests are allowed.', null, 405);
}

$user = authorizeRoles(['organizer']);

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    sendResponse(false, 'Invalid JSON request.', null, 400);
}

$eventId = filter_var($input['event_id'] ?? null, FILTER_VALIDATE_INT);
$studentId = filter_var($input['student_id'] ?? null, FILTER_VALIDATE_INT);

if (!$eventId || $eventId < 1 || !$studentId || $studentId < 1) {
    sendResponse(false, 'Valid event and student IDs are required.', null, 400);
}

try {
    $eventStmt = $pdo->prepare(
        "SELECT event_id, title, organizer_id, status, start_time, end_time
         FROM events
         WHERE event_id = ?"
    );

    $eventStmt->execute([$eventId]);
    $event = $eventStmt->fetch();

    if (!$event) {
        sendResponse(false, 'Event not found.', null, 404);
    }

    if ((int) $event['organizer_id'] !== (int) $user->user_id) {
        sendResponse(false, 'You cannot manage attendance for this event.', null, 403);
    }

    if ($event['status'] !== 'published') {
        sendResponse(false, 'Attendance is available only for published events.', null, 400);
    }

    $now = time();

    if (
        $now < strtotime($event['start_time']) ||
        $now > strtotime($event['end_time'])
    ) {
        sendResponse(false, 'Attendance can only be recorded during the event.', null, 400);
    }

    $registrationStmt = $pdo->prepare(
        "SELECT registration_id
         FROM registrations
         WHERE event_id = ?
           AND user_id = ?
           AND status = 'registered'"
    );

    $registrationStmt->execute([$eventId, $studentId]);

    if (!$registrationStmt->fetch()) {
        sendResponse(false, 'Student does not have an active registration for this event.', null, 400);
    }

    $studentStmt = $pdo->prepare(
        "SELECT user_id, name, email
         FROM users
         WHERE user_id = ? AND role = 'student'"
    );

    $studentStmt->execute([$studentId]);
    $student = $studentStmt->fetch();

    if (!$student) {
        sendResponse(false, 'Student account not found.', null, 404);
    }

    // Check if student is already marked present
    $attCheck = $pdo->prepare("SELECT attendance_id, attendance_status FROM attendance WHERE event_id = ? AND user_id = ?");
    $attCheck->execute([$eventId, $studentId]);
    $existingAtt = $attCheck->fetch();

    if ($existingAtt && $existingAtt['attendance_status'] === 'present') {
        sendResponse(false, 'Attendance has already been recorded for this student.', null, 409);
    }

    $attendanceId = null;
    if ($existingAtt) {
        $attendanceId = (int) $existingAtt['attendance_id'];
        $updateStmt = $pdo->prepare(
            "UPDATE attendance
             SET attendance_status = 'present', check_in_time = NOW()
             WHERE attendance_id = ?"
        );
        $updateStmt->execute([$attendanceId]);
    } else {
        $insertStmt = $pdo->prepare(
            "INSERT INTO attendance
             (event_id, user_id, attendance_status, check_in_time)
             VALUES (?, ?, 'present', NOW())"
        );
        $insertStmt->execute([$eventId, $studentId]);
        $attendanceId = (int) $pdo->lastInsertId();
    }

    // Synchronize ticket status to checked_in so QR cannot be reused
    $ticketSync = $pdo->prepare(
        "UPDATE event_tickets
         SET status = 'checked_in', checked_in_at = NOW(), checked_in_by = ?
         WHERE event_id = ? AND user_id = ? AND status = 'active'"
    );
    $ticketSync->execute([$user->user_id, $eventId, $studentId]);

    // Phase 2: Award Campus XP and evaluate achievements
    require_once __DIR__ . '/../../utils/xp_helper.php';
    $xpSummary = XpHelper::awardAttendanceXp($pdo, (int) $studentId, (int) $eventId);

    // Phase 3: Award Digital Campus Passport Stamp
    require_once __DIR__ . '/../../utils/passport_helper.php';
    $stampData = PassportHelper::awardEventStamp($pdo, (int) $studentId, (int) $eventId, $attendanceId);

    sendResponse(
        true,
        'Student attendance recorded successfully.',
        [
            'event_id' => (int) $eventId,
            'event_title' => $event['title'],
            'student_id' => (int) $student['user_id'],
            'student_name' => $student['name'],
            'attendance_status' => 'present',
            'xp_awarded' => $xpSummary['xp_gained'],
            'new_achievements' => $xpSummary['new_achievements'],
            'stamp' => $stampData,
        ],
        201
    );

} catch (PDOException $e) {
    if ($e->getCode() === '23000') {
        sendResponse(false, 'Attendance has already been recorded for this student.', null, 409);
    }

    error_log('Attendance check-in error: ' . $e->getMessage());
    sendResponse(false, 'Unable to record attendance.', null, 500);
}

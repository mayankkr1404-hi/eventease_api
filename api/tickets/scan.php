<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/ticket_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Only POST requests are allowed.', null, 405);
}

$user = authorizeRoles(['organizer', 'admin']);

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    sendResponse(false, 'Invalid JSON body.', null, 400);
}

$eventId = filter_var($input['event_id'] ?? null, FILTER_VALIDATE_INT);
$qrToken = trim($input['qr_token'] ?? '');
$ticketCode = trim($input['ticket_code'] ?? '');

if (!$eventId || $eventId < 1) {
    sendResponse(false, 'A valid event_id is required.', null, 400);
}

if ($qrToken === '' && $ticketCode === '') {
    sendResponse(false, 'Either qr_token or ticket_code must be provided.', null, 400);
}

$ipAddress = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

// Helper to log scan attempt
function logScanAttempt(PDO $pdo, int $scannerId, int $eventId, ?string $codeHash, string $result, string $ip): void
{
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO ticket_scan_logs (scanner_user_id, event_id, attempted_code_hash, scan_result, ip_address)
             VALUES (?, ?, ?, ?, ?)"
        );
        $stmt->execute([$scannerId, $eventId, $codeHash, $result, $ip]);
    } catch (Exception $e) {
        error_log('Failed to log scan attempt: ' . $e->getMessage());
    }
}

try {
    // 1. Rate Limiting Check: Max 20 scans per minute, and max 5 failed scans per minute
    $rateStmt = $pdo->prepare(
        "SELECT
            COUNT(*) AS total_recent,
            SUM(CASE WHEN scan_result != 'success' THEN 1 ELSE 0 END) AS failed_recent
         FROM ticket_scan_logs
         WHERE scanner_user_id = ?
           AND created_at > DATE_SUB(NOW(), INTERVAL 1 MINUTE)"
    );
    $rateStmt->execute([$user->user_id]);
    $rateData = $rateStmt->fetch();

    if ($rateData && ((int) $rateData['total_recent'] >= 30 || (int) $rateData['failed_recent'] >= 10)) {
        sendResponse(false, 'Rate limit exceeded. Please wait a minute before attempting another scan.', null, 429);
    }

    // 2. Event and Permission Check
    $eventStmt = $pdo->prepare(
        "SELECT event_id, title, organizer_id, status, start_time, end_time,
                (NOW() >= DATE_SUB(start_time, INTERVAL 1 HOUR)) AS window_opened,
                (NOW() <= DATE_ADD(end_time, INTERVAL 2 HOUR)) AS window_valid
         FROM events
         WHERE event_id = ?"
    );
    $eventStmt->execute([$eventId]);
    $event = $eventStmt->fetch();

    if (!$event) {
        logScanAttempt($pdo, $user->user_id, $eventId, null, 'wrong_event', $ipAddress);
        sendResponse(false, 'Event not found.', null, 404);
    }

    if ($user->role !== 'admin' && (int) $event['organizer_id'] !== (int) $user->user_id) {
        logScanAttempt($pdo, $user->user_id, $eventId, null, 'unauthorized', $ipAddress);
        sendResponse(false, 'You do not have permission to scan tickets for this event.', null, 403);
    }

    if ($event['status'] !== 'published') {
        sendResponse(false, 'Event is not in published status (status: ' . $event['status'] . ').', null, 400);
    }

    // Check-in window evaluated by database server context
    if (empty($event['window_opened'])) {
        sendResponse(false, 'Check-in has not opened yet. Check-in opens 1 hour prior to event start.', null, 400);
    }
    if (empty($event['window_valid'])) {
        sendResponse(false, 'Check-in window has closed for this event.', null, 400);
    }

    // 3. Locate Ticket Record
    $ticketNumber = null;
    $attemptedHash = null;

    if ($qrToken !== '') {
        $decoded = TicketHelper::decodeAndVerifyQrToken($qrToken);
        if (!$decoded) {
            logScanAttempt($pdo, $user->user_id, $eventId, hash('sha256', $qrToken), 'invalid', $ipAddress);
            sendResponse(false, 'Invalid or forged QR ticket signature.', null, 400);
        }
        $ticketNumber = $decoded['num'] ?? null;
        $attemptedHash = hash('sha256', $qrToken);

        $ticketStmt = $pdo->prepare(
            "SELECT t.*, r.status AS reg_status, u.name AS student_name, u.email AS student_email, u.department, e.title AS event_title
             FROM event_tickets t
             JOIN registrations r ON t.registration_id = r.registration_id
             JOIN users u ON t.user_id = u.user_id
             JOIN events e ON t.event_id = e.event_id
             WHERE t.ticket_number = ?"
        );
        $ticketStmt->execute([$ticketNumber]);
        $ticket = $ticketStmt->fetch();

        if ($ticket) {
            // Validate all token claims match database record
            if (
                (int) ($decoded['evt'] ?? 0) !== (int) $ticket['event_id'] ||
                (int) ($decoded['reg'] ?? 0) !== (int) $ticket['registration_id'] ||
                (int) ($decoded['uid'] ?? 0) !== (int) $ticket['user_id']
            ) {
                logScanAttempt($pdo, $user->user_id, $eventId, $attemptedHash, 'invalid', $ipAddress);
                sendResponse(false, 'Ticket token claims do not match registration records.', null, 400);
            }

            // Validate that the presented token matches active ticket_hash
            // Prevents superseded (reissued) QR tokens from being used
            if (!hash_equals($ticket['ticket_hash'], $attemptedHash)) {
                logScanAttempt($pdo, $user->user_id, $eventId, $attemptedHash, 'invalid', $ipAddress);
                sendResponse(false, 'This QR code is no longer active. A newer ticket has been reissued.', null, 400);
            }
        }
    } else {
        $cleanCode = strtoupper(trim($ticketCode));
        $attemptedHash = hash('sha256', $cleanCode);

        $ticketStmt = $pdo->prepare(
            "SELECT t.*, r.status AS reg_status, u.name AS student_name, u.email AS student_email, u.department, e.title AS event_title
             FROM event_tickets t
             JOIN registrations r ON t.registration_id = r.registration_id
             JOIN users u ON t.user_id = u.user_id
             JOIN events e ON t.event_id = e.event_id
             WHERE t.ticket_code = ?"
        );
        $ticketStmt->execute([$cleanCode]);
        $ticket = $ticketStmt->fetch();
    }

    if (!$ticket) {
        logScanAttempt($pdo, $user->user_id, $eventId, $attemptedHash, 'invalid', $ipAddress);
        sendResponse(false, 'Ticket record not found. Please verify the code or QR ticket.', null, 404);
    }

    // 4. Validate Ticket Status & Ownership
    if ((int) $ticket['event_id'] !== (int) $eventId) {
        logScanAttempt($pdo, $user->user_id, $eventId, $attemptedHash, 'wrong_event', $ipAddress);
        sendResponse(false, 'This ticket was issued for a different event ("' . $ticket['event_title'] . '").', null, 400);
    }

    if ($ticket['status'] === 'checked_in') {
        logScanAttempt($pdo, $user->user_id, $eventId, $attemptedHash, 'duplicate', $ipAddress);
        sendResponse(false, 'Duplicate check-in: this ticket was already scanned at ' . $ticket['checked_in_at'] . '.', [
            'student_name' => $ticket['student_name'],
            'student_id' => (int) $ticket['user_id'],
            'ticket_number' => $ticket['ticket_number'],
            'checked_in_at' => $ticket['checked_in_at'],
        ], 409);
    }

    if ($ticket['status'] === 'revoked') {
        logScanAttempt($pdo, $user->user_id, $eventId, $attemptedHash, 'revoked', $ipAddress);
        sendResponse(false, 'Ticket is revoked (' . ($ticket['revoked_reason'] ?? 'registration cancelled') . ').', null, 400);
    }

    if ($ticket['status'] === 'expired' || strtotime($ticket['expires_at']) < time()) {
        logScanAttempt($pdo, $user->user_id, $eventId, $attemptedHash, 'expired', $ipAddress);
        sendResponse(false, 'Ticket has expired.', null, 400);
    }

    if ($ticket['reg_status'] !== 'registered') {
        logScanAttempt($pdo, $user->user_id, $eventId, $attemptedHash, 'invalid', $ipAddress);
        sendResponse(false, 'Registration is no longer valid (status: ' . $ticket['reg_status'] . ').', null, 400);
    }

    // 5. Atomic Transaction Check-in with Row Lock
    $pdo->beginTransaction();

    $lockStmt = $pdo->prepare(
        "SELECT ticket_id, status FROM event_tickets WHERE ticket_id = ? FOR UPDATE"
    );
    $lockStmt->execute([$ticket['ticket_id']]);
    $lockedTicket = $lockStmt->fetch();

    if (!$lockedTicket || $lockedTicket['status'] !== 'active') {
        $pdo->rollBack();
        logScanAttempt($pdo, $user->user_id, $eventId, $attemptedHash, 'duplicate', $ipAddress);
        sendResponse(false, 'Ticket state changed or duplicate scan in progress.', null, 409);
    }

    // Update ticket to checked_in
    $checkInTime = date('Y-m-d H:i:s');
    $updateTicketStmt = $pdo->prepare(
        "UPDATE event_tickets
         SET status = 'checked_in',
             checked_in_at = ?,
             checked_in_by = ?
         WHERE ticket_id = ?"
    );
    $updateTicketStmt->execute([$checkInTime, $user->user_id, $ticket['ticket_id']]);

    // Insert or update attendance record
    $attStmt = $pdo->prepare(
        "SELECT attendance_id FROM attendance WHERE event_id = ? AND user_id = ?"
    );
    $attStmt->execute([$eventId, $ticket['user_id']]);
    $existingAtt = $attStmt->fetch();

    $attendanceId = null;
    if ($existingAtt) {
        $attendanceId = (int) $existingAtt['attendance_id'];
        $updateAttStmt = $pdo->prepare(
            "UPDATE attendance
             SET attendance_status = 'present',
                 check_in_time = COALESCE(check_in_time, ?)
             WHERE attendance_id = ?"
        );
        $updateAttStmt->execute([$checkInTime, $attendanceId]);
    } else {
        $insertAttStmt = $pdo->prepare(
            "INSERT INTO attendance (event_id, user_id, check_in_time, attendance_status)
             VALUES (?, ?, ?, 'present')"
        );
        $insertAttStmt->execute([$eventId, $ticket['user_id'], $checkInTime]);
        $attendanceId = (int) $pdo->lastInsertId();
    }

    // Log success
    logScanAttempt($pdo, $user->user_id, $eventId, $attemptedHash, 'success', $ipAddress);

    $pdo->commit();

    // Phase 2: Award Campus XP and evaluate achievements
    require_once __DIR__ . '/../../utils/xp_helper.php';
    $xpSummary = XpHelper::awardAttendanceXp($pdo, (int) $ticket['user_id'], (int) $eventId);

    // Phase 3: Award Digital Campus Passport Stamp
    require_once __DIR__ . '/../../utils/passport_helper.php';
    $stampData = PassportHelper::awardEventStamp($pdo, (int) $ticket['user_id'], (int) $eventId, $attendanceId);

    sendResponse(true, 'Attendee verified and checked in successfully!', [
        'student_id' => (int) $ticket['user_id'],
        'student_name' => $ticket['student_name'],
        'student_email' => $ticket['student_email'],
        'department' => $ticket['department'],
        'ticket_number' => $ticket['ticket_number'],
        'ticket_code' => $ticket['ticket_code'],
        'checked_in_at' => $checkInTime,
        'event_id' => (int) $eventId,
        'event_title' => $event['title'],
        'xp_awarded' => $xpSummary['xp_gained'],
        'new_achievements' => $xpSummary['new_achievements'],
        'stamp' => $stampData,
    ]);

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Ticket scan error: ' . $e->getMessage());
    sendResponse(false, 'Database error processing ticket scan.', null, 500);
}

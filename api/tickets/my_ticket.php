<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/ticket_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authorizeRoles(['student', 'admin', 'organizer']);

$eventId = filter_var($_GET['event_id'] ?? null, FILTER_VALIDATE_INT);
$registrationId = filter_var($_GET['registration_id'] ?? null, FILTER_VALIDATE_INT);

if (!$eventId && !$registrationId) {
    sendResponse(false, 'Either event_id or registration_id is required.', null, 400);
}

try {
    // Find active registration
    if ($registrationId) {
        $regStmt = $pdo->prepare(
            "SELECT r.registration_id, r.event_id, r.user_id, r.status,
                    e.title AS event_title, e.venue, e.start_time, e.end_time,
                    u.name AS student_name, u.email AS student_email, u.department
             FROM registrations r
             JOIN events e ON r.event_id = e.event_id
             JOIN users u ON r.user_id = u.user_id
             WHERE r.registration_id = ? AND r.user_id = ?"
        );
        $regStmt->execute([$registrationId, $user->user_id]);
    } else {
        $regStmt = $pdo->prepare(
            "SELECT r.registration_id, r.event_id, r.user_id, r.status,
                    e.title AS event_title, e.venue, e.start_time, e.end_time,
                    u.name AS student_name, u.email AS student_email, u.department
             FROM registrations r
             JOIN events e ON r.event_id = e.event_id
             JOIN users u ON r.user_id = u.user_id
             WHERE r.event_id = ? AND r.user_id = ?"
        );
        $regStmt->execute([$eventId, $user->user_id]);
    }

    $registration = $regStmt->fetch();

    if (!$registration) {
        sendResponse(false, 'No registration found for this event.', null, 404);
    }

    if ($registration['status'] !== 'registered') {
        sendResponse(false, 'Registration is no longer active (status: ' . $registration['status'] . ').', null, 400);
    }

    // Issue or retrieve active ticket
    $ticket = TicketHelper::issueTicketForRegistration(
        $pdo,
        (int) $registration['registration_id'],
        (int) $registration['event_id'],
        (int) $registration['user_id'],
        $registration['end_time']
    );

    sendResponse(true, 'Ticket retrieved successfully.', [
        'ticket_id' => $ticket['ticket_id'],
        'ticket_number' => $ticket['ticket_number'],
        'ticket_code' => $ticket['ticket_code'],
        'qr_token' => $ticket['qr_token'],
        'status' => $ticket['status'],
        'expires_at' => $ticket['expires_at'],
        'event_id' => (int) $registration['event_id'],
        'event_title' => $registration['event_title'],
        'venue' => $registration['venue'],
        'start_time' => $registration['start_time'],
        'end_time' => $registration['end_time'],
        'student_name' => $registration['student_name'],
        'student_email' => $registration['student_email'],
        'department' => $registration['department'],
    ]);

} catch (PDOException $e) {
    error_log('Ticket retrieval error: ' . $e->getMessage());
    sendResponse(false, 'Database error retrieving ticket.', null, 500);
} catch (Exception $e) {
    error_log('Ticket error: ' . $e->getMessage());
    sendResponse(false, $e->getMessage(), null, 500);
}

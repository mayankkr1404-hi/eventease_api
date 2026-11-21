<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';

// Only organizers can edit their events.
$user = authorizeRoles(['organizer']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'PUT') {
    sendResponse(false, 'Only POST or PUT requests are allowed.', null, 405);
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    sendResponse(false, 'Invalid JSON request.', null, 400);
}

$eventId = filter_var($input['event_id'] ?? null, FILTER_VALIDATE_INT);
$title = trim($input['title'] ?? '');
$description = trim($input['description'] ?? '');
$categoryId = filter_var($input['category_id'] ?? null, FILTER_VALIDATE_INT);
$department = trim($input['department'] ?? '');
$venue = trim($input['venue'] ?? '');
$startTime = $input['start_time'] ?? '';
$endTime = $input['end_time'] ?? '';
$registrationDeadline = $input['registration_deadline'] ?? '';
$capacity = filter_var($input['capacity'] ?? null, FILTER_VALIDATE_INT);

if (!$eventId || $eventId < 1) {
    sendResponse(false, 'A valid event ID is required.', null, 400);
}

// Validate required fields.
if (
    $title === '' ||
    !$categoryId ||
    $department === '' ||
    $venue === '' ||
    !$startTime ||
    !$endTime ||
    !$registrationDeadline ||
    !$capacity
) {
    sendResponse(false, 'All required event fields must be provided.', null, 400);
}

if ($capacity < 1) {
    sendResponse(false, 'Event capacity must be greater than zero.', null, 400);
}

function validDateTimeFormat($value)
{
    if (!is_string($value)) {
        return false;
    }

    $date = DateTime::createFromFormat('!Y-m-d H:i:s', $value);
    $errors = DateTime::getLastErrors();

    return $date !== false &&
        ($errors === false ||
        ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) &&
        $date->format('Y-m-d H:i:s') === $value;
}

if (
    !validDateTimeFormat($startTime) ||
    !validDateTimeFormat($endTime) ||
    !validDateTimeFormat($registrationDeadline)
) {
    sendResponse(false, 'Dates must use YYYY-MM-DD HH:MM:SS format.', null, 400);
}

if (strtotime($endTime) <= strtotime($startTime)) {
    sendResponse(false, 'Event end time must be after start time.', null, 400);
}

if (strtotime($registrationDeadline) > strtotime($startTime)) {
    sendResponse(false, 'Registration deadline cannot be after event start time.', null, 400);
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        "SELECT event_id, organizer_id, status,
                (SELECT COUNT(*) FROM registrations WHERE event_id = events.event_id AND status = 'registered') AS registered_count
         FROM events
         WHERE event_id = ?
         FOR UPDATE"
    );
    $stmt->execute([$eventId]);
    $event = $stmt->fetch();

    if (!$event) {
        $pdo->rollBack();
        sendResponse(false, 'Event not found.', null, 404);
    }

    if ((int) $event['organizer_id'] !== (int) $user->user_id) {
        $pdo->rollBack();
        sendResponse(false, 'You do not have permission to edit this event.', null, 403);
    }

    if (in_array($event['status'], ['completed', 'cancelled'], true)) {
        $pdo->rollBack();
        sendResponse(false, 'Completed or cancelled events cannot be modified.', null, 400);
    }

    if ($capacity < (int) $event['registered_count']) {
        $pdo->rollBack();
        sendResponse(false, 'Capacity cannot be less than current registered participants (' . $event['registered_count'] . ').', null, 400);
    }

    // If event was previously rejected, resubmitting sets it back to pending for re-review
    $newStatus = $event['status'] === 'rejected' ? 'pending' : $event['status'];

    $updateSql = "
        UPDATE events
        SET title = ?,
            description = ?,
            category_id = ?,
            department = ?,
            venue = ?,
            start_time = ?,
            end_time = ?,
            registration_deadline = ?,
            capacity = ?,
            status = ?
        WHERE event_id = ?
    ";

    $updateStmt = $pdo->prepare($updateSql);
    $updateStmt->execute([
        $title,
        $description !== '' ? $description : null,
        $categoryId,
        $department,
        $venue,
        $startTime,
        $endTime,
        $registrationDeadline,
        $capacity,
        $newStatus,
        $eventId
    ]);

    $pdo->commit();

    sendResponse(
        true,
        'Event updated successfully.',
        [
            'event_id' => (int) $eventId,
            'title' => $title,
            'status' => $newStatus
        ]
    );

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Event update error: ' . $e->getMessage());
    sendResponse(false, 'Unable to update event.', null, 500);
}

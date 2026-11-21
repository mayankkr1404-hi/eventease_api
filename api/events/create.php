
<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';

// Only organizers can create events.
$user = authorizeRoles(['organizer']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Only POST requests are allowed.', null, 405);
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    sendResponse(false, 'Invalid JSON request.', null, 400);
}

$title = trim($input['title'] ?? '');
$description = trim($input['description'] ?? '');
$categoryId = filter_var(
    $input['category_id'] ?? null,
    FILTER_VALIDATE_INT
);
$department = trim($input['department'] ?? '');
$venue = trim($input['venue'] ?? '');
$startTime = $input['start_time'] ?? '';
$endTime = $input['end_time'] ?? '';
$registrationDeadline = $input['registration_deadline'] ?? '';
$capacity = filter_var(
    $input['capacity'] ?? null,
    FILTER_VALIDATE_INT
);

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

// Validate date format.
function validDateTime($value)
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
    !validDateTime($startTime) ||
    !validDateTime($endTime) ||
    !validDateTime($registrationDeadline)
) {
    sendResponse(
        false,
        'Dates must use YYYY-MM-DD HH:MM:SS format.',
        null,
        400
    );
}

if (strtotime($endTime) <= strtotime($startTime)) {
    sendResponse(false, 'Event end time must be after start time.', null, 400);
}

if (strtotime($registrationDeadline) > strtotime($startTime)) {
    sendResponse(
        false,
        'Registration deadline cannot be after event start time.',
        null,
        400
    );
}

try {
    $sql = "INSERT INTO events
        (
            organizer_id,
            category_id,
            title,
            description,
            department,
            venue,
            start_time,
            end_time,
            registration_deadline,
            capacity,
            status
        )
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        $user->user_id,
        $categoryId,
        $title,
        $description !== '' ? $description : null,
        $department,
        $venue,
        $startTime,
        $endTime,
        $registrationDeadline,
        $capacity
    ]);

    sendResponse(
        true,
        'Event submitted successfully for administrator approval.',
        [
            'event_id' => (int) $pdo->lastInsertId(),
            'title' => $title,
            'status' => 'pending'
        ],
        201
    );

} catch (PDOException $e) {
    error_log('Event creation error: ' . $e->getMessage());

    if ($e->getCode() === '23000') {
        sendResponse(
            false,
            'Invalid category or event information.',
            null,
            400
        );
    }

    sendResponse(false, 'Unable to create event.', null, 500);
}

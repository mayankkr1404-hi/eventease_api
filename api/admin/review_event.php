
<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Only POST requests are allowed.', null, 405);
}

$user = authorizeRoles(['admin']);

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    sendResponse(false, 'Invalid JSON request.', null, 400);
}

$eventId = filter_var(
    $input['event_id'] ?? null,
    FILTER_VALIDATE_INT
);

$decision = strtolower(trim($input['decision'] ?? ''));
$remarks = trim($input['remarks'] ?? '');

if (!$eventId || $eventId < 1) {
    sendResponse(false, 'A valid event ID is required.', null, 400);
}

if (!in_array($decision, ['approved', 'rejected'], true)) {
    sendResponse(
        false,
        'Decision must be approved or rejected.',
        null,
        400
    );
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        "SELECT event_id, title, status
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

    if ($event['status'] !== 'pending') {
        $pdo->rollBack();
        sendResponse(
            false,
            'This event has already been reviewed or is no longer pending.',
            null,
            409
        );
    }

    $newStatus = $decision === 'approved'
        ? 'published'
        : 'rejected';

    $approvalSql = "
        INSERT INTO event_approvals
        (event_id, reviewer_id, decision, remarks, reviewed_at)
        VALUES (?, ?, ?, ?, NOW())
    ";

    $approvalStmt = $pdo->prepare($approvalSql);

    $approvalStmt->execute([
        $eventId,
        $user->user_id,
        $decision,
        $remarks !== '' ? $remarks : null
    ]);

    $updateStmt = $pdo->prepare(
        "UPDATE events
         SET status = ?
         WHERE event_id = ?"
    );

    $updateStmt->execute([$newStatus, $eventId]);

    $pdo->commit();

    sendResponse(
        true,
        $decision === 'approved'
            ? 'Event approved and published successfully.'
            : 'Event rejected successfully.',
        [
            'event_id' => (int) $eventId,
            'title' => $event['title'],
            'decision' => $decision,
            'status' => $newStatus,
            'remarks' => $remarks
        ]
    );

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Event review error: ' . $e->getMessage());

    sendResponse(false, 'Unable to review this event.', null, 500);
}

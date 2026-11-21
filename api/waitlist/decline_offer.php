<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/waitlist_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Only POST requests are allowed.', null, 405);
}

$user = authorizeRoles(['student']);

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    sendResponse(false, 'Invalid JSON body.', null, 400);
}

$waitlistId = filter_var($input['waitlist_id'] ?? null, FILTER_VALIDATE_INT);
if (!$waitlistId || $waitlistId < 1) {
    sendResponse(false, 'A valid waitlist_id is required.', null, 400);
}

try {
    $pdo->beginTransaction();

    $result = WaitlistHelper::declineOffer($pdo, (int) $waitlistId, (int) $user->user_id);

    $pdo->commit();

    sendResponse(true, 'Seat offer declined. The seat has been offered to the next student.', [
        'waitlist_id' => $result['waitlist_id'],
        'event_id' => $result['event_id'],
        'status' => $result['status'],
    ], 200);

} catch (RuntimeException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    sendResponse(false, $e->getMessage(), null, 400);
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Error in decline_offer.php: ' . $e->getMessage());
    sendResponse(false, 'Unable to decline seat offer.', null, 500);
}

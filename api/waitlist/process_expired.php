<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../utils/waitlist_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Only POST requests are allowed.', null, 405);
}

// 1. Check for trusted cron key or CLI execution
$cronKeyHeader = $_SERVER['HTTP_X_MAINTENANCE_KEY'] ?? '';
$configuredCronKey = env('MAINTENANCE_KEY');

$isTrustedScheduler = false;
if (php_sapi_name() === 'cli') {
    $isTrustedScheduler = true;
} elseif (!empty($configuredCronKey) && hash_equals($configuredCronKey, $cronKeyHeader)) {
    $isTrustedScheduler = true;
}

$user = null;
if (!$isTrustedScheduler) {
    // Authenticate user via JWT middleware
    require_once __DIR__ . '/../../middleware/auth.php';
    // Students are strictly forbidden from triggering maintenance
    $user = authorizeRoles(['admin', 'organizer']);
}

$eventId = filter_var($_GET['event_id'] ?? null, FILTER_VALIDATE_INT);

// 2. Validate Organizer Authorization (Must be scoped strictly to owned event)
if ($user && $user->role === 'organizer') {
    if (!$eventId || $eventId < 1) {
        sendResponse(false, 'Organizers must specify a valid event_id. Unrestricted system maintenance is prohibited.', null, 403);
    }

    $eventCheck = $pdo->prepare("SELECT organizer_id FROM events WHERE event_id = ?");
    $eventCheck->execute([$eventId]);
    $eventOwnerId = $eventCheck->fetchColumn();

    if (!$eventOwnerId || (int) $eventOwnerId !== (int) $user->user_id) {
        sendResponse(false, 'You do not have permission to run maintenance for this event.', null, 403);
    }
}

try {
    $pdo->beginTransaction();

    $processed = WaitlistHelper::processExpiredOffers($pdo, $eventId ?: null);

    $pdo->commit();

    sendResponse(true, 'Expired waitlist offers processed successfully.', [
        'scope' => $eventId ? "event_$eventId" : "system_wide",
        'triggered_by' => $isTrustedScheduler ? 'scheduler' : $user->role,
        'expired_count' => count($processed),
        'details' => $processed,
    ]);

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Error in process_expired.php: ' . $e->getMessage());
    sendResponse(false, 'Unable to process expired offers.', null, 500);
}

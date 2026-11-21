<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/certificate_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Only POST requests are allowed.', null, 405);
}

$user = authorizeRoles(['organizer', 'admin']);

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$eventId = filter_var($input['event_id'] ?? null, FILTER_VALIDATE_INT);
$targetUserIds = isset($input['user_ids']) && is_array($input['user_ids']) ? $input['user_ids'] : null;

if (!$eventId || $eventId < 1) {
    sendResponse(false, 'A valid event_id is required.', null, 400);
}

try {
    $res = CertificateHelper::bulkIssueCertificates($pdo, $eventId, (int)$user->user_id, $user->role, $targetUserIds);
    sendResponse(true, "Bulk certificate issuance completed. {$res['issued_count']} issued, {$res['skipped_count']} skipped.", $res);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Throwable $e) {
    sendResponse(false, $e->getMessage(), null, 500);
}

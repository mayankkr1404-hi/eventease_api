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
$userId = filter_var($input['user_id'] ?? null, FILTER_VALIDATE_INT);
$certType = trim($input['certificate_type'] ?? 'participation');

if (!$eventId || $eventId < 1) {
    sendResponse(false, 'A valid event_id is required.', null, 400);
}
if (!$userId || $userId < 1) {
    sendResponse(false, 'A valid user_id is required.', null, 400);
}

try {
    $res = CertificateHelper::issueCertificate($pdo, $eventId, $userId, (int)$user->user_id, $user->role, $certType);
    sendResponse(true, 'Certificate issued successfully.', $res, 201);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Throwable $e) {
    sendResponse(false, $e->getMessage(), null, 500);
}

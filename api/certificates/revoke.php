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
$certId = filter_var($input['certificate_id'] ?? null, FILTER_VALIDATE_INT);
$reason = trim($input['reason'] ?? '');

if (!$certId || $certId < 1) {
    sendResponse(false, 'A valid certificate_id is required.', null, 400);
}
if (empty($reason)) {
    sendResponse(false, 'A revocation reason is mandatory.', null, 400);
}

try {
    $res = CertificateHelper::revokeCertificate($pdo, $certId, (int)$user->user_id, $user->role, $reason);
    sendResponse(true, 'Certificate has been revoked successfully.', $res);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Throwable $e) {
    sendResponse(false, $e->getMessage(), null, 500);
}

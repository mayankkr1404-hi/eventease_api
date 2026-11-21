<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/certificate_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authenticateUser();

$certId = filter_var($_GET['certificate_id'] ?? null, FILTER_VALIDATE_INT);
if (!$certId || $certId < 1) {
    sendResponse(false, 'A valid certificate_id is required.', null, 400);
}

try {
    $cert = CertificateHelper::getCertificateDetails($pdo, $certId, (int)$user->user_id, $user->role);
    sendResponse(true, 'Certificate details retrieved successfully.', $cert);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Throwable $e) {
    sendResponse(false, $e->getMessage(), null, 500);
}

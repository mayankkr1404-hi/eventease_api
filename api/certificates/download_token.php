<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/certificate_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET or POST requests are allowed.', null, 405);
}

$user = authenticateUser();
if (!$user) {
    sendResponse(false, 'Authentication required.', null, 401);
}

$input = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? (json_decode(file_get_contents('php://input'), true) ?? $_POST)
    : $_GET;

$certId = filter_var($input['certificate_id'] ?? null, FILTER_VALIDATE_INT);
if (!$certId || $certId < 1) {
    sendResponse(false, 'A valid certificate_id is required.', null, 400);
}

try {
    // Verify user has access to view/download this certificate
    $cert = CertificateHelper::getCertificateDetails($pdo, $certId, (int)$user->user_id, $user->role);
    if (!$cert) {
        sendResponse(false, 'Certificate not found or access denied.', null, 404);
    }

    $downloadToken = CertificateHelper::generateDownloadToken($certId, (int)$user->user_id, $user->role);

    sendResponse(true, 'Download token generated successfully.', [
        'certificate_id' => $certId,
        'download_token' => $downloadToken,
        'expires_in_seconds' => 120,
    ], 200);
} catch (Throwable $e) {
    $code = $e->getCode() >= 400 && $e->getCode() <= 500 ? $e->getCode() : 500;
    sendResponse(false, $e->getMessage(), null, $code);
}

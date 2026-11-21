<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../utils/jwt.php';
require_once __DIR__ . '/../../utils/certificate_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Content-Type: application/json');
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Only GET requests are allowed.']);
    exit;
}

$certId = filter_var($_GET['certificate_id'] ?? null, FILTER_VALIDATE_INT);
if (!$certId || $certId < 1) {
    header('Content-Type: application/json');
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'A valid certificate_id is required.']);
    exit;
}

// Support Authorization Header, scoped short-lived download_token, and auth_token query parameter
$headers = function_exists('getallheaders') ? getallheaders() : [];
$authHeader = $_SERVER['HTTP_AUTHORIZATION']
    ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
    ?? $headers['Authorization']
    ?? $headers['authorization']
    ?? '';

$user = null;

if (preg_match('/^Bearer\s+(\S+)$/i', $authHeader, $matches)) {
    // 1. Primary: Authorization header (no token leakage in URL)
    $user = verifyToken($matches[1]);
} elseif (!empty($_GET['download_token'])) {
    // 2. High-security scoped short-lived download token (120s expiry, scoped to this cert)
    $user = CertificateHelper::verifyDownloadToken($_GET['download_token'], $certId);
} elseif (!empty($_GET['auth_token'])) {
    // 3. Backward compatibility: auth_token query parameter
    $user = verifyToken($_GET['auth_token']);
}

if (!$user) {
    header('Content-Type: application/json');
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Valid authorization header or download token is required to download certificates.']);
    exit;
}

try {
    $pdfContent = CertificateHelper::generateCertificatePdf($pdo, $certId, (int)$user->user_id, $user->role);
    $cert = CertificateHelper::getCertificateDetails($pdo, $certId, (int)$user->user_id, $user->role);

    $filename = "EventEase_Certificate_" . preg_replace('/[^A-Za-z0-9_-]/', '_', $cert['certificate_number']) . ".pdf";

    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($pdfContent));
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('Pragma: public');

    echo $pdfContent;
    exit;
} catch (RuntimeException $e) {
    header('Content-Type: application/json');
    http_response_code($e->getCode() ?: 400);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    exit;
} catch (Throwable $e) {
    header('Content-Type: application/json');
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to generate PDF: ' . $e->getMessage()]);
    exit;
}

<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../utils/certificate_helper.php';

// Public endpoint - NO login or JWT required
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$token = trim($_GET['token'] ?? '');
if (empty($token)) {
    sendResponse(false, 'A verification token is required.', null, 400);
}

try {
    $result = CertificateHelper::verifyCertificateToken($pdo, $token);

    if (!$result['valid']) {
        if ($result['status'] === 'revoked') {
            sendResponse(true, 'Certificate is officially revoked.', $result, 200);
        } else {
            sendResponse(false, $result['message'], $result, 404);
        }
    }

    sendResponse(true, 'Certificate verified successfully.', $result, 200);
} catch (Throwable $e) {
    sendResponse(false, 'Failed to verify certificate: ' . $e->getMessage(), null, 500);
}

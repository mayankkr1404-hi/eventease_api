<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/certificate_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authorizeRoles(['student']);

try {
    $result = CertificateHelper::getStudentCertificates($pdo, (int)$user->user_id);
    sendResponse(true, 'Student certificates retrieved successfully.', $result);
} catch (Throwable $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 500);
}

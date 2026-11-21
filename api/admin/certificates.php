<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/certificate_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authorizeRoles(['admin']);

try {
    // 1. Overview counts
    $statsStmt = $pdo->query("
        SELECT 
            COUNT(*) AS total_certificates,
            SUM(CASE WHEN status = 'issued' THEN 1 ELSE 0 END) AS active_certificates,
            SUM(CASE WHEN status = 'revoked' THEN 1 ELSE 0 END) AS revoked_certificates,
            COUNT(DISTINCT event_id) AS events_with_certificates,
            COUNT(DISTINCT user_id) AS certified_students
        FROM event_certificates
    ");
    $stats = $statsStmt->fetch(PDO::FETCH_ASSOC);

    // 2. Recent certificates
    $listStmt = $pdo->query("
        SELECT 
            c.certificate_id,
            c.certificate_number,
            c.certificate_type,
            c.recipient_name_snapshot,
            c.event_name_snapshot,
            c.issue_date,
            c.status,
            c.revocation_reason,
            c.revoked_at,
            c.created_at,
            e.event_id,
            u.name AS issued_by_name
        FROM event_certificates c
        JOIN events e ON c.event_id = e.event_id
        JOIN users u ON c.issued_by = u.user_id
        ORDER BY c.created_at DESC
        LIMIT 50
    ");
    $recent = $listStmt->fetchAll(PDO::FETCH_ASSOC);

    sendResponse(true, 'Admin certificate statistics retrieved successfully.', [
        'statistics' => [
            'total_certificates' => (int)($stats['total_certificates'] ?? 0),
            'active_certificates' => (int)($stats['active_certificates'] ?? 0),
            'revoked_certificates' => (int)($stats['revoked_certificates'] ?? 0),
            'events_with_certificates' => (int)($stats['events_with_certificates'] ?? 0),
            'certified_students' => (int)($stats['certified_students'] ?? 0),
        ],
        'recent_certificates' => $recent,
    ]);
} catch (Throwable $e) {
    sendResponse(false, $e->getMessage(), null, 500);
}

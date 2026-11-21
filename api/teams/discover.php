<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/team_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

// Authentication optional or open to authenticated users
$user = authorizeRoles(['student', 'organizer', 'admin']);

$eventId = filter_var($_GET['event_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
$skill = trim((string)($_GET['skill'] ?? '')) ?: null;
$search = trim((string)($_GET['search'] ?? '')) ?: null;
$limit = filter_var($_GET['limit'] ?? 30, FILTER_VALIDATE_INT) ?: 30;

try {
    $teams = TeamHelper::discoverTeams($pdo, $eventId, $skill, $search, $limit);
    sendResponse(true, 'Teams retrieved successfully.', $teams);
} catch (RuntimeException $e) {
    sendResponse(false, $e->getMessage(), null, $e->getCode() ?: 400);
} catch (Throwable $e) {
    sendResponse(false, $e->getMessage(), null, 500);
}

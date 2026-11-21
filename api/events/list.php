
<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$search = trim($_GET['search'] ?? '');
$department = trim($_GET['department'] ?? '');
$categoryId = null;

if (isset($_GET['category_id']) && $_GET['category_id'] !== '') {
    $categoryId = filter_var($_GET['category_id'], FILTER_VALIDATE_INT);

    if ($categoryId === false || $categoryId < 1) {
        sendResponse(false, 'Invalid category ID.', null, 400);
    }
}

$limit = isset($_GET['limit'])
    ? filter_var($_GET['limit'], FILTER_VALIDATE_INT)
    : 20;

$offset = isset($_GET['offset'])
    ? filter_var($_GET['offset'], FILTER_VALIDATE_INT)
    : 0;

if ($limit === false || $limit < 1 || $limit > 100 ||
    $offset === false || $offset < 0) {
    sendResponse(false, 'Invalid pagination values.', null, 400);
}

try {
    $conditions = [
        "e.status = 'published'",
        "e.start_time > NOW()"
    ];

    $params = [];

    if ($search !== '') {
        $conditions[] = "(e.title LIKE ? OR e.description LIKE ?)";
        $term = '%' . $search . '%';
        $params[] = $term;
        $params[] = $term;
    }

    if ($department !== '') {
        $conditions[] = "e.department = ?";
        $params[] = $department;
    }

    if ($categoryId !== null) {
        $conditions[] = "e.category_id = ?";
        $params[] = $categoryId;
    }

    $where = implode(' AND ', $conditions);

    $countStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM events e WHERE $where"
    );
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $sql = "
        SELECT
            e.event_id,
            e.title,
            e.description,
            e.department,
            e.venue,
            e.start_time,
            e.end_time,
            e.registration_deadline,
            e.capacity,
            c.category_id,
            c.category_name,
            u.name AS organizer_name,
            (
                SELECT COUNT(*)
                FROM registrations r
                WHERE r.event_id = e.event_id
                  AND r.status = 'registered'
            ) AS registered_count
        FROM events e
        INNER JOIN categories c
            ON e.category_id = c.category_id
        INNER JOIN users u
            ON e.organizer_id = u.user_id
        WHERE $where
        ORDER BY e.start_time ASC
        LIMIT $limit OFFSET $offset
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $events = $stmt->fetchAll();

    sendResponse(
        true,
        'Events retrieved successfully.',
        [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'events' => $events
        ]
    );

} catch (PDOException $e) {
    error_log('Event listing error: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve events.', null, 500);
}

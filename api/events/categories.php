
<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

try {
    $stmt = $pdo->query(
        "SELECT category_id, category_name, description
         FROM categories
         ORDER BY category_name ASC"
    );

    $categories = $stmt->fetchAll();

    sendResponse(
        true,
        'Event categories retrieved successfully.',
        [
            'total' => count($categories),
            'categories' => $categories
        ]
    );

} catch (PDOException $e) {
    error_log('Category retrieval error: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve categories.', null, 500);
}


<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

$user = authorizeRoles(['admin']);

$role = strtolower(trim($_GET['role'] ?? ''));
$search = trim($_GET['search'] ?? '');

if ($role !== '' && !in_array($role, ['student', 'organizer', 'admin'], true)) {
    sendResponse(false, 'Invalid user role.', null, 400);
}

try {
    $conditions = [];
    $params = [];

    if ($role !== '') {
        $conditions[] = 'role = ?';
        $params[] = $role;
    }

    if ($search !== '') {
        $conditions[] = '(name LIKE ? OR email LIKE ?)';
        $term = '%' . $search . '%';
        $params[] = $term;
        $params[] = $term;
    }

    $where = count($conditions) > 0
        ? 'WHERE ' . implode(' AND ', $conditions)
        : '';

    $stmt = $pdo->prepare(
        "SELECT user_id, name, email, role, department,
                account_status, created_at
         FROM users
         $where
         ORDER BY created_at DESC"
    );

    $stmt->execute($params);
    $users = $stmt->fetchAll();

    sendResponse(
        true,
        'Users retrieved successfully.',
        [
            'total' => count($users),
            'users' => $users
        ]
    );

} catch (PDOException $e) {
    error_log('Admin user listing error: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve users.', null, 500);
}

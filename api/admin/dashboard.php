<?php

require_once __DIR__ . '/../../utils/cors.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../middleware/auth.php';

$user =  authorizeRoles(['admin']);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Only GET requests are allowed.', null, 405);
}

try {
    // User metrics
    $userStats = $pdo->query(
        "SELECT
            COUNT(*) AS total_users,
            SUM(CASE WHEN role = 'student' THEN 1 ELSE 0 END) AS total_students,
            SUM(CASE WHEN role = 'organizer' THEN 1 ELSE 0 END) AS total_organizers,
            SUM(CASE WHEN role = 'admin' THEN 1 ELSE 0 END) AS total_admins,
            SUM(CASE WHEN account_status = 'active' THEN 1 ELSE 0 END) AS active_users,
            SUM(CASE WHEN account_status = 'suspended' THEN 1 ELSE 0 END) AS suspended_users
         FROM users"
    )->fetch();

    // Event metrics
    $eventStats = $pdo->query(
        "SELECT
            COUNT(*) AS total_events,
            SUM(CASE WHEN status = 'published' THEN 1 ELSE 0 END) AS published_events,
            SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_events,
            SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) AS rejected_events,
            SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed_events,
            SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_events
         FROM events"
    )->fetch();

    // Registration and Attendance metrics
    $totalRegistrations = (int) $pdo->query("SELECT COUNT(*) FROM registrations WHERE status = 'registered'")->fetchColumn();
    $totalAttendance = (int) $pdo->query("SELECT COUNT(*) FROM attendance WHERE attendance_status = 'present'")->fetchColumn();
    $totalFeedback = (int) $pdo->query("SELECT COUNT(*) FROM feedback")->fetchColumn();

    // Category distribution
    $categoryDist = $pdo->query(
        "SELECT c.category_name, COUNT(e.event_id) AS event_count
         FROM categories c
         LEFT JOIN events e ON c.category_id = e.category_id
         GROUP BY c.category_id, c.category_name
         ORDER BY event_count DESC"
    )->fetchAll();

    // Recent pending events
    $pendingEvents = $pdo->query(
        "SELECT e.event_id, e.title, e.department, e.venue, e.start_time, e.capacity, e.created_at,
                c.category_name, u.name AS organizer_name, u.email AS organizer_email
         FROM events e
         INNER JOIN categories c ON e.category_id = c.category_id
         INNER JOIN users u ON e.organizer_id = u.user_id
         WHERE e.status = 'pending'
         ORDER BY e.created_at ASC
         LIMIT 5"
    )->fetchAll();

    sendResponse(
        true,
        'Admin dashboard statistics retrieved successfully.',
        [
            'users' => [
                'total' => (int) ($userStats['total_users'] ?? 0),
                'students' => (int) ($userStats['total_students'] ?? 0),
                'organizers' => (int) ($userStats['total_organizers'] ?? 0),
                'admins' => (int) ($userStats['total_admins'] ?? 0),
                'active' => (int) ($userStats['active_users'] ?? 0),
                'suspended' => (int) ($userStats['suspended_users'] ?? 0)
            ],
            'events' => [
                'total' => (int) ($eventStats['total_events'] ?? 0),
                'published' => (int) ($eventStats['published_events'] ?? 0),
                'pending' => (int) ($eventStats['pending_events'] ?? 0),
                'rejected' => (int) ($eventStats['rejected_events'] ?? 0),
                'completed' => (int) ($eventStats['completed_events'] ?? 0),
                'cancelled' => (int) ($eventStats['cancelled_events'] ?? 0)
            ],
            'engagement' => [
                'total_registrations' => $totalRegistrations,
                'total_attendance' => $totalAttendance,
                'total_feedback' => $totalFeedback
            ],
            'category_distribution' => $categoryDist,
            'recent_pending_events' => $pendingEvents
        ]
    );

} catch (PDOException $e) {
    error_log('Admin dashboard error: ' . $e->getMessage());
    sendResponse(false, 'Unable to retrieve admin dashboard statistics.', null, 500);
}

<?php

require_once __DIR__ . '/../utils/env_loader.php';

// Align PHP timezone with MySQL system timezone (India Standard Time)
date_default_timezone_set(env('APP_TIMEZONE', 'Asia/Kolkata'));

$host = env('DB_HOST', 'localhost');
$port = (int) env('DB_PORT', 3306);
$dbname = env('DB_NAME', 'eventease');
$username = env('DB_USER', 'root');
$password = env('DB_PASS', '');

try {
    $pdo = new PDO(
        "mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );
} catch (PDOException $e) {
    error_log("Database connection failed: " . $e->getMessage());
    http_response_code(500);
    exit("Database connection failed.");
}

<?php
require_once __DIR__ . '/../config/db.php';

echo "Running Phase 6 Database Migration (008_create_phase6_recommendation_tables.sql)...\n";

$sqlFile = __DIR__ . '/008_create_phase6_recommendation_tables.sql';
if (!file_exists($sqlFile)) {
    die("Error: SQL file not found at $sqlFile\n");
}

$sql = file_get_contents($sqlFile);

try {
    $pdo->exec($sql);
    echo "Phase 6 table (student_event_preferences) created successfully!\n";
} catch (PDOException $e) {
    die("Migration failed: " . $e->getMessage() . "\n");
}

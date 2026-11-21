<?php
require_once __DIR__ . '/../config/db.php';

echo "Running Phase 7 Database Migration (009_create_phase7_team_finder_tables.sql)...\n";

$sqlFile = __DIR__ . '/009_create_phase7_team_finder_tables.sql';
if (!file_exists($sqlFile)) {
    die("Error: SQL file not found at $sqlFile\n");
}

$sql = file_get_contents($sqlFile);

try {
    $pdo->exec($sql);
    echo "Phase 7 tables (student_skill_profiles, event_teams, event_team_members, event_team_requests) created successfully!\n";
} catch (PDOException $e) {
    die("Migration failed: " . $e->getMessage() . "\n");
}

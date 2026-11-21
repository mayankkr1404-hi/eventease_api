<?php
require_once __DIR__ . '/../config/db.php';

echo "Running Phase 5 Database Migration (007_create_phase5_certificate_tables.sql)...\n";

$sqlFile = __DIR__ . '/007_create_phase5_certificate_tables.sql';
if (!file_exists($sqlFile)) {
    die("Error: SQL file not found at $sqlFile\n");
}

$sql = file_get_contents($sqlFile);

try {
    $pdo->exec($sql);
    echo "Phase 5 tables (event_certificates, certificate_templates) created successfully!\n";
} catch (PDOException $e) {
    die("Migration failed: " . $e->getMessage() . "\n");
}

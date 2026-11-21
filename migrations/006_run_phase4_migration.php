<?php

require_once __DIR__ . '/../config/db.php';

echo "=== EventEase Migration 006: Phase 4 Live Event Mode Tables ===\n";

try {
    $sqlFile = __DIR__ . '/006_create_phase4_live_mode_tables.sql';
    if (!file_exists($sqlFile)) {
        throw new RuntimeException("Migration SQL file not found: $sqlFile");
    }

    $sql = file_get_contents($sqlFile);
    $pdo->exec($sql);
    echo "1. Phase 4 Live Event Mode tables created successfully.\n";

    echo "=== Migration 006 completed successfully! ===\n";

    // Verification
    $tables = ['event_live_sessions', 'event_announcements', 'event_schedule_items'];
    foreach ($tables as $table) {
        $check = $pdo->query("SHOW TABLES LIKE '$table'")->fetch();
        echo " - Table '$table': " . ($check ? "EXISTS" : "MISSING") . "\n";
    }

} catch (Exception $e) {
    echo "Migration 006 failed: " . $e->getMessage() . "\n";
    exit(1);
}

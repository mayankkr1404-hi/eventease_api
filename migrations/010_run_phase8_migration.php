<?php

require_once __DIR__ . '/../config/db.php';

echo "Running Migration 010: Phase 8 Campus Treasure Hunt Tables...\n";

try {
    $sql = file_get_contents(__DIR__ . '/010_create_phase8_treasure_hunt_tables.sql');
    $pdo->exec($sql);
    echo "Migration 010 executed successfully!\n";

    // Verify tables
    $tables = ['treasure_hunts', 'treasure_hunt_clues', 'treasure_hunt_participants', 'treasure_hunt_submissions'];
    foreach ($tables as $t) {
        $st = $pdo->query("SHOW TABLES LIKE '$t'");
        if ($st->rowCount() > 0) {
            echo " - Table '$t': OK\n";
        } else {
            echo " - Table '$t': MISSING!\n";
        }
    }
} catch (Exception $e) {
    echo "Migration failed: " . $e->getMessage() . "\n";
    exit(1);
}

<?php

require_once __DIR__ . '/../config/db.php';

echo "=========================================================\n";
echo "    EVENTEASE MIGRATION 011: TEAM ACTIVE MEMBERSHIP UNIQUE \n";
echo "=========================================================\n\n";

try {
    $check = $pdo->query("SHOW COLUMNS FROM event_team_members LIKE 'active_user_event'")->fetch();
    if ($check) {
        echo "[INFO] Migration 011 already applied: active_user_event column exists.\n";
        exit(0);
    }

    $sql = file_get_contents(__DIR__ . '/011_enforce_team_active_membership_unique.sql');
    $pdo->exec($sql);
    echo "[SUCCESS] Migration 011 executed successfully.\n";

    // Verify
    $verify = $pdo->query("SHOW COLUMNS FROM event_team_members LIKE 'active_user_event'")->fetch();
    if ($verify) {
        echo "[VERIFIED] Column active_user_event is present on event_team_members.\n";
    } else {
        echo "[ERROR] Verification failed: column active_user_event not found.\n";
        exit(1);
    }
} catch (PDOException $e) {
    echo "[ERROR] Migration failed: " . $e->getMessage() . "\n";
    exit(1);
}

<?php

require_once __DIR__ . '/../config/db.php';

echo "=== EventEase Migration 004: Phase 2 Tables & Enhancements ===\n";

try {
    $sqlFile = __DIR__ . '/004_create_phase2_tables.sql';
    if (!file_exists($sqlFile)) {
        throw new RuntimeException("Migration SQL file not found: $sqlFile");
    }

    $sql = file_get_contents($sqlFile);
    $pdo->exec($sql);
    echo "1. Core Phase 2 tables and seed achievements created.\n";

    // 2. Safely alter waitlist status enum
    $pdo->exec("ALTER TABLE waitlist MODIFY COLUMN status ENUM('waiting', 'offered', 'accepted', 'expired', 'declined', 'promoted', 'cancelled') NOT NULL DEFAULT 'waiting'");
    echo "2. waitlist.status ENUM updated with state machine values.\n";

    // 3. Add columns to waitlist with existence checks
    $columnsToAdd = [
        'offered_at' => "ALTER TABLE waitlist ADD COLUMN offered_at DATETIME NULL AFTER status",
        'offer_expires_at' => "ALTER TABLE waitlist ADD COLUMN offer_expires_at DATETIME NULL AFTER offered_at",
        'response_at' => "ALTER TABLE waitlist ADD COLUMN response_at DATETIME NULL AFTER offer_expires_at",
        'offer_token_hash' => "ALTER TABLE waitlist ADD COLUMN offer_token_hash VARCHAR(64) NULL AFTER response_at",
    ];

    foreach ($columnsToAdd as $col => $alterSql) {
        $check = $pdo->query("SHOW COLUMNS FROM waitlist LIKE '$col'")->fetch();
        if (!$check) {
            $pdo->exec($alterSql);
            echo " - Added column waitlist.$col\n";
        } else {
            echo " - Column waitlist.$col already exists\n";
        }
    }

    // 4. Index on waitlist offer expiration
    $idxCheck = $pdo->query("SHOW INDEX FROM waitlist WHERE Key_name = 'idx_waitlist_offer_exp'")->fetch();
    if (!$idxCheck) {
        $pdo->exec("CREATE INDEX idx_waitlist_offer_exp ON waitlist(status, offer_expires_at)");
        echo "3. Index idx_waitlist_offer_exp created.\n";
    }

    echo "=== Migration 004 completed successfully! ===\n";

    // Verification
    $tables = ['xp_transactions', 'achievements', 'user_achievements', 'in_app_notifications'];
    foreach ($tables as $table) {
        $check = $pdo->query("SHOW TABLES LIKE '$table'")->fetch();
        echo " - Table '$table': " . ($check ? "EXISTS" : "MISSING") . "\n";
    }

    $achCount = $pdo->query("SELECT COUNT(*) FROM achievements")->fetchColumn();
    echo " - Seeded achievements count: $achCount\n";

} catch (Exception $e) {
    echo "Migration 004 failed: " . $e->getMessage() . "\n";
    exit(1);
}

<?php

require_once __DIR__ . '/../config/db.php';

echo "=== EventEase Migration 005: Phase 3 Digital Campus Passport ===\n";

try {
    $sqlFile = __DIR__ . '/005_create_phase3_tables.sql';
    if (!file_exists($sqlFile)) {
        throw new RuntimeException("Migration SQL file not found: $sqlFile");
    }

    $sql = file_get_contents($sqlFile);
    $pdo->exec($sql);
    echo "1. Core Phase 3 tables and seed categories/milestones executed.\n";

    // 2. Backfill passports for existing active students
    echo "2. Backfilling digital passports for existing active students...\n";
    $studentsStmt = $pdo->query("SELECT user_id, name, created_at FROM users WHERE role = 'student' AND account_status = 'active'");
    $students = $studentsStmt->fetchAll(PDO::FETCH_ASSOC);

    $passportsCreated = 0;
    foreach ($students as $stu) {
        $uId = (int) $stu['user_id'];
        $year = date('Y', strtotime($stu['created_at'] ?? 'now'));
        $passportNum = "EP-" . $year . "-" . strtoupper(substr(hash('sha256', "passport_" . $uId), 0, 8));

        $stmt = $pdo->prepare("
            INSERT IGNORE INTO campus_passports (user_id, passport_number, is_active, created_at)
            VALUES (?, ?, 1, NOW())
        ");
        $stmt->execute([$uId, $passportNum]);
        if ($stmt->rowCount() > 0) {
            $passportsCreated++;
        }
    }
    echo " - Passports backfilled: $passportsCreated\n";

    // 3. Backfill passport stamps for existing verified attendance records
    echo "3. Backfilling digital stamps for verified attendance records...\n";
    $attStmt = $pdo->query("
        SELECT a.attendance_id, a.event_id, a.user_id, a.check_in_time,
               e.title AS event_title, e.department, c.category_name
        FROM attendance a
        JOIN events e ON a.event_id = e.event_id
        LEFT JOIN categories c ON e.category_id = c.category_id
        JOIN campus_passports cp ON a.user_id = cp.user_id
        WHERE a.attendance_status = 'present'
    ");
    $attendances = $attStmt->fetchAll(PDO::FETCH_ASSOC);

    $stampsCreated = 0;
    foreach ($attendances as $att) {
        $uId = (int) $att['user_id'];
        $pId = (int) $pdo->query("SELECT passport_id FROM campus_passports WHERE user_id = $uId")->fetchColumn();
        if (!$pId) continue;

        $catName = strtolower($att['category_name'] ?? 'general');
        $stampType = match (true) {
            str_contains($catName, 'tech') => 'technical',
            str_contains($catName, 'work') => 'workshop',
            str_contains($catName, 'cult') => 'cultural',
            str_contains($catName, 'sport') => 'sports',
            str_contains($catName, 'seminar') => 'seminar',
            str_contains($catName, 'comp') => 'competition',
            str_contains($catName, 'club') => 'club',
            default => 'standard',
        };

        $earnedAt = !empty($att['check_in_time']) ? $att['check_in_time'] : date('Y-m-d H:i:s');
        $title = $att['event_title'];
        $desc = "Verified participation in $title (" . ($att['category_name'] ?? 'General') . ")";

        $stampStmt = $pdo->prepare("
            INSERT IGNORE INTO passport_stamps
            (passport_id, event_id, attendance_id, stamp_type, stamp_title, stamp_description, earned_at, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $stampStmt->execute([$pId, (int) $att['event_id'], (int) $att['attendance_id'], $stampType, $title, $desc, $earnedAt]);
        if ($stampStmt->rowCount() > 0) {
            $stampsCreated++;
        }
    }
    echo " - Stamps backfilled: $stampsCreated\n";

    echo "=== Migration 005 completed successfully! ===\n";

    // Verification
    $tables = ['campus_passports', 'passport_stamps', 'passport_shares'];
    foreach ($tables as $table) {
        $check = $pdo->query("SHOW TABLES LIKE '$table'")->fetch();
        echo " - Table '$table': " . ($check ? "EXISTS" : "MISSING") . "\n";
    }

} catch (Exception $e) {
    echo "Migration 005 failed: " . $e->getMessage() . "\n";
    exit(1);
}

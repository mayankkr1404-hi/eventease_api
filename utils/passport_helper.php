<?php

require_once __DIR__ . '/notification_helper.php';
require_once __DIR__ . '/xp_helper.php';

/**
 * EventEase Digital Campus Passport Helper
 * 
 * Manages student digital passports, verified participation stamps,
 * timeline generation, milestone progress, and secure public sharing.
 */
class PassportHelper
{
    /**
     * Resolves stamp type category mapping.
     */
    public static function resolveStampType(?string $categoryName): string
    {
        $cat = strtolower(trim($categoryName ?? 'general'));
        return match (true) {
            str_contains($cat, 'tech') => 'technical',
            str_contains($cat, 'work') => 'workshop',
            str_contains($cat, 'cult') => 'cultural',
            str_contains($cat, 'sport') => 'sports',
            str_contains($cat, 'seminar') => 'seminar',
            str_contains($cat, 'comp') => 'competition',
            str_contains($cat, 'club') => 'club',
            default => 'standard',
        };
    }

    /**
     * Retrieves or creates a student's digital campus passport idempotently.
     */
    public static function getOrCreatePassport(PDO $pdo, int $userId): array
    {
        // 1. Verify user role
        $userStmt = $pdo->prepare("SELECT user_id, name, email, department, role, created_at, account_status FROM users WHERE user_id = ?");
        $userStmt->execute([$userId]);
        $user = $userStmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            throw new RuntimeException("User #$userId not found.");
        }

        if ($user['role'] !== 'student') {
            throw new RuntimeException("Digital Campus Passport is only available for students.");
        }

        // 2. Query existing passport
        $stmt = $pdo->prepare("SELECT * FROM campus_passports WHERE user_id = ?");
        $stmt->execute([$userId]);
        $passport = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$passport) {
            $year = date('Y', strtotime($user['created_at'] ?? 'now'));
            $passportNum = "EP-" . $year . "-" . strtoupper(substr(hash('sha256', "passport_" . $userId), 0, 8));

            $insertStmt = $pdo->prepare("
                INSERT INTO campus_passports (user_id, passport_number, is_active, created_at)
                VALUES (?, ?, 1, NOW())
            ");
            $insertStmt->execute([$userId, $passportNum]);
            $passportId = (int) $pdo->lastInsertId();

            $passport = [
                'passport_id' => $passportId,
                'user_id' => $userId,
                'passport_number' => $passportNum,
                'is_active' => 1,
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ];
        }

        // 3. Opportunistically backfill stamps for any verified attendance records
        self::backfillStampsForUser($pdo, (int) $passport['passport_id'], $userId);

        $passport['student_name'] = $user['name'];
        $passport['department'] = $user['department'] ?? 'General';
        $passport['email'] = $user['email'];
        return $passport;
    }

    /**
     * Backfills verified attendance into passport stamps.
     */
    public static function backfillStampsForUser(PDO $pdo, int $passportId, int $userId): int
    {
        $sql = "
            SELECT a.attendance_id, a.event_id, a.check_in_time,
                   e.title AS event_title, c.category_name
            FROM attendance a
            JOIN events e ON a.event_id = e.event_id
            LEFT JOIN categories c ON e.category_id = c.category_id
            LEFT JOIN passport_stamps ps ON a.attendance_id = ps.attendance_id
            WHERE a.user_id = ? AND a.attendance_status = 'present' AND ps.stamp_id IS NULL
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$userId]);
        $unclaimed = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $inserted = 0;
        foreach ($unclaimed as $row) {
            $stampType = self::resolveStampType($row['category_name'] ?? 'general');
            $earnedAt = !empty($row['check_in_time']) ? $row['check_in_time'] : date('Y-m-d H:i:s');
            $title = $row['event_title'];
            $desc = "Verified participation in $title (" . ($row['category_name'] ?? 'General') . ")";

            $ins = $pdo->prepare("
                INSERT IGNORE INTO passport_stamps
                (passport_id, event_id, attendance_id, stamp_type, stamp_title, stamp_description, earned_at, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $ins->execute([$passportId, (int) $row['event_id'], (int) $row['attendance_id'], $stampType, $title, $desc, $earnedAt]);
            if ($ins->rowCount() > 0) {
                $inserted++;
            }
        }
        return $inserted;
    }

    /**
     * Awards a digital event stamp upon verified attendance.
     * Guaranteed idempotent by unique constraint on attendance_id and (passport_id, event_id).
     */
    public static function awardEventStamp(PDO $pdo, int $userId, int $eventId, int $attendanceId): ?array
    {
        try {
            $passport = self::getOrCreatePassport($pdo, $userId);
            $passportId = (int) $passport['passport_id'];

            // Fetch event details
            $stmt = $pdo->prepare("
                SELECT e.title, e.department, e.venue, e.start_time, c.category_name
                FROM events e
                LEFT JOIN categories c ON e.category_id = c.category_id
                WHERE e.event_id = ?
            ");
            $stmt->execute([$eventId]);
            $event = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$event) {
                return null;
            }

            $stampType = self::resolveStampType($event['category_name'] ?? 'general');
            $stampTitle = $event['title'];
            $stampDesc = "Verified participation in {$event['title']} (" . ($event['category_name'] ?? 'General') . ")";
            $earnedAt = date('Y-m-d H:i:s');

            $insertStmt = $pdo->prepare("
                INSERT IGNORE INTO passport_stamps
                (passport_id, event_id, attendance_id, stamp_type, stamp_title, stamp_description, earned_at, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $insertStmt->execute([$passportId, $eventId, $attendanceId, $stampType, $stampTitle, $stampDesc, $earnedAt]);

            if ($insertStmt->rowCount() > 0) {
                $stampId = (int) $pdo->lastInsertId();

                // Send in-app notification
                NotificationHelper::createNotification(
                    $pdo,
                    $userId,
                    "New Passport Stamp! 🛂",
                    "You collected the '{$event['title']}' digital stamp in your Campus Passport!",
                    'passport_stamp',
                    $eventId
                );

                return [
                    'stamp_id' => $stampId,
                    'passport_id' => $passportId,
                    'event_id' => $eventId,
                    'stamp_type' => $stampType,
                    'stamp_title' => $stampTitle,
                    'stamp_description' => $stampDesc,
                    'earned_at' => $earnedAt,
                    'is_new' => true,
                ];
            }

            // Already existed
            $existing = $pdo->prepare("SELECT * FROM passport_stamps WHERE attendance_id = ?");
            $existing->execute([$attendanceId]);
            $stamp = $existing->fetch(PDO::FETCH_ASSOC);
            if ($stamp) {
                $stamp['is_new'] = false;
            }
            return $stamp ?: null;
        } catch (Exception $e) {
            error_log("Error awarding passport stamp: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Fetches comprehensive passport summary statistics.
     */
    public static function getPassportSummary(PDO $pdo, int $userId): array
    {
        $passport = self::getOrCreatePassport($pdo, $userId);
        $passportId = (int) $passport['passport_id'];

        // Events attended
        $attStmt = $pdo->prepare("SELECT COUNT(DISTINCT event_id) FROM attendance WHERE user_id = ? AND attendance_status = 'present'");
        $attStmt->execute([$userId]);
        $eventsAttended = (int) $attStmt->fetchColumn();

        // Stamps collected
        $stampStmt = $pdo->prepare("SELECT COUNT(*) FROM passport_stamps WHERE passport_id = ?");
        $stampStmt->execute([$passportId]);
        $stampsCollected = (int) $stampStmt->fetchColumn();

        // Categories explored
        $catStmt = $pdo->prepare("
            SELECT COUNT(DISTINCT e.category_id)
            FROM attendance a
            JOIN events e ON a.event_id = e.event_id
            WHERE a.user_id = ? AND a.attendance_status = 'present' AND e.category_id IS NOT NULL
        ");
        $catStmt->execute([$userId]);
        $categoriesExplored = (int) $catStmt->fetchColumn();

        // Departments explored
        $deptStmt = $pdo->prepare("
            SELECT COUNT(DISTINCT NULLIF(TRIM(e.department), ''))
            FROM attendance a
            JOIN events e ON a.event_id = e.event_id
            WHERE a.user_id = ? AND a.attendance_status = 'present'
        ");
        $deptStmt->execute([$userId]);
        $departmentsExplored = (int) $deptStmt->fetchColumn();

        // Total XP balance
        $totalXp = XpHelper::getUserXpBalance($pdo, $userId);

        // Achievements unlocked
        $achStmt = $pdo->prepare("SELECT COUNT(*) FROM user_achievements WHERE user_id = ?");
        $achStmt->execute([$userId]);
        $achievementsUnlocked = (int) $achStmt->fetchColumn();

        // Active share check
        $shareStmt = $pdo->prepare("
            SELECT share_token_hash, created_at, expires_at 
            FROM passport_shares 
            WHERE passport_id = ? AND is_active = 1 AND (expires_at IS NULL OR expires_at > NOW()) AND revoked_at IS NULL
            ORDER BY created_at DESC LIMIT 1
        ");
        $shareStmt->execute([$passportId]);
        $activeShare = $shareStmt->fetch(PDO::FETCH_ASSOC);

        // Recent stamps
        $recentStmt = $pdo->prepare("
            SELECT ps.stamp_id, ps.event_id, ps.stamp_type, ps.stamp_title, ps.stamp_description, ps.earned_at,
                   e.venue, e.department, c.category_name
            FROM passport_stamps ps
            JOIN events e ON ps.event_id = e.event_id
            LEFT JOIN categories c ON e.category_id = c.category_id
            WHERE ps.passport_id = ?
            ORDER BY ps.earned_at DESC
            LIMIT 4
        ");
        $recentStmt->execute([$passportId]);
        $recentStamps = $recentStmt->fetchAll(PDO::FETCH_ASSOC);

        // Milestone summary
        $milestones = self::getPassportMilestones($pdo, $userId);

        return [
            'passport' => [
                'passport_id' => $passportId,
                'user_id' => $userId,
                'passport_number' => $passport['passport_number'],
                'student_name' => $passport['student_name'],
                'department' => $passport['department'],
                'email' => $passport['email'],
                'created_at' => $passport['created_at'],
                'is_active' => (bool) $passport['is_active'],
            ],
            'statistics' => [
                'events_attended' => $eventsAttended,
                'stamps_collected' => $stampsCollected,
                'categories_explored' => $categoriesExplored,
                'departments_explored' => $departmentsExplored,
                'total_xp' => $totalXp,
                'achievements_unlocked' => $achievementsUnlocked,
                'completion_percentage' => $milestones['completion_percentage'],
            ],
            'recent_stamps' => $recentStamps,
            'has_active_share' => !empty($activeShare),
            'milestone_summary' => [
                'completed' => $milestones['completed_count'],
                'total' => $milestones['total_count'],
                'completion_percentage' => $milestones['completion_percentage'],
            ],
        ];
    }

    /**
     * Returns paginated list of passport stamps with filtering and sorting.
     */
    public static function getPassportStamps(
        PDO $pdo,
        int $passportId,
        ?string $category = null,
        ?string $search = null,
        string $sort = 'newest',
        int $page = 1,
        int $limit = 20
    ): array {
        $offset = max(0, ($page - 1) * $limit);
        $params = [$passportId];

        $where = "WHERE ps.passport_id = ?";

        if (!empty($category) && strtolower($category) !== 'all') {
            $where .= " AND (c.category_name = ? OR ps.stamp_type = ?)";
            $params[] = $category;
            $params[] = strtolower($category);
        }

        if (!empty($search)) {
            $where .= " AND (ps.stamp_title LIKE ? OR e.title LIKE ? OR ps.stamp_description LIKE ?)";
            $like = "%$search%";
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $order = ($sort === 'oldest') ? "ASC" : "DESC";

        // Count query
        $countSql = "
            SELECT COUNT(*)
            FROM passport_stamps ps
            JOIN events e ON ps.event_id = e.event_id
            LEFT JOIN categories c ON e.category_id = c.category_id
            $where
        ";
        $cStmt = $pdo->prepare($countSql);
        $cStmt->execute($params);
        $totalStamps = (int) $cStmt->fetchColumn();

        // Data query
        $dataSql = "
            SELECT ps.stamp_id, ps.passport_id, ps.event_id, ps.attendance_id,
                   ps.stamp_type, ps.stamp_title, ps.stamp_description, ps.earned_at, ps.created_at,
                   e.venue, e.department, e.start_time, e.end_time,
                   c.category_name
            FROM passport_stamps ps
            JOIN events e ON ps.event_id = e.event_id
            LEFT JOIN categories c ON e.category_id = c.category_id
            $where
            ORDER BY ps.earned_at $order
            LIMIT $limit OFFSET $offset
        ";
        $dStmt = $pdo->prepare($dataSql);
        $dStmt->execute($params);
        $stamps = $dStmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'total_stamps' => $totalStamps,
            'page' => $page,
            'limit' => $limit,
            'total_pages' => ceil($totalStamps / max(1, $limit)),
            'stamps' => $stamps,
        ];
    }

    /**
     * Returns chronological attendance timeline for a student.
     */
    public static function getPassportTimeline(PDO $pdo, int $userId, int $page = 1, int $limit = 20): array
    {
        $offset = max(0, ($page - 1) * $limit);

        $countSql = "SELECT COUNT(*) FROM attendance WHERE user_id = ? AND attendance_status = 'present'";
        $cStmt = $pdo->prepare($countSql);
        $cStmt->execute([$userId]);
        $totalEntries = (int) $cStmt->fetchColumn();

        $dataSql = "
            SELECT a.attendance_id, a.event_id, a.user_id, a.check_in_time,
                   e.title AS event_title, e.venue, e.department, e.start_time, e.end_time,
                   c.category_name,
                   ps.stamp_id, ps.stamp_type, ps.stamp_title, ps.earned_at AS stamp_earned_at,
                   COALESCE(xt.xp_amount, 50) AS xp_earned
            FROM attendance a
            JOIN events e ON a.event_id = e.event_id
            LEFT JOIN categories c ON e.category_id = c.category_id
            LEFT JOIN campus_passports cp ON a.user_id = cp.user_id
            LEFT JOIN passport_stamps ps ON a.attendance_id = ps.attendance_id
            LEFT JOIN xp_transactions xt ON xt.user_id = a.user_id AND xt.event_id = a.event_id AND xt.activity_type = 'event_attendance'
            WHERE a.user_id = ? AND a.attendance_status = 'present'
            ORDER BY a.check_in_time DESC
            LIMIT $limit OFFSET $offset
        ";
        $dStmt = $pdo->prepare($dataSql);
        $dStmt->execute([$userId]);
        $timeline = $dStmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'total_entries' => $totalEntries,
            'page' => $page,
            'limit' => $limit,
            'total_pages' => ceil($totalEntries / max(1, $limit)),
            'timeline' => $timeline,
        ];
    }

    /**
     * Evaluates passport milestones based on actual participation data and Phase 2 achievements.
     */
    public static function getPassportMilestones(PDO $pdo, int $userId): array
    {
        // Actual participation numbers
        $eventsAttended = (int) $pdo->query("SELECT COUNT(DISTINCT event_id) FROM attendance WHERE user_id = $userId AND attendance_status = 'present'")->fetchColumn();
        $categoriesExplored = (int) $pdo->query("
            SELECT COUNT(DISTINCT e.category_id)
            FROM attendance a
            JOIN events e ON a.event_id = e.event_id
            WHERE a.user_id = $userId AND a.attendance_status = 'present' AND e.category_id IS NOT NULL
        ")->fetchColumn();
        $departmentsExplored = (int) $pdo->query("
            SELECT COUNT(DISTINCT NULLIF(TRIM(e.department), ''))
            FROM attendance a
            JOIN events e ON a.event_id = e.event_id
            WHERE a.user_id = $userId AND a.attendance_status = 'present'
        ")->fetchColumn();
        $feedbackSubmitted = (int) $pdo->query("SELECT COUNT(*) FROM feedback WHERE user_id = $userId")->fetchColumn();

        // Query unlocked achievements for user
        $unlockedStmt = $pdo->prepare("
            SELECT a.achievement_code, ua.unlocked_at, ua.xp_awarded
            FROM user_achievements ua
            JOIN achievements a ON ua.achievement_id = a.achievement_id
            WHERE ua.user_id = ?
        ");
        $unlockedStmt->execute([$userId]);
        $unlockedMap = [];
        while ($row = $unlockedStmt->fetch(PDO::FETCH_ASSOC)) {
            $unlockedMap[$row['achievement_code']] = $row;
        }

        // Fetch all active achievement definitions
        $achDefs = $pdo->query("SELECT * FROM achievements WHERE is_active = 1 ORDER BY criteria_value ASC")->fetchAll(PDO::FETCH_ASSOC);

        $milestones = [];
        $completedCount = 0;

        foreach ($achDefs as $def) {
            $code = $def['achievement_code'];
            $target = (int) $def['criteria_value'];
            $type = $def['criteria_type'];

            $current = match ($type) {
                'events_attended' => $eventsAttended,
                'categories_explored' => $categoriesExplored,
                'departments_explored' => $departmentsExplored,
                'feedback_submitted' => $feedbackSubmitted,
                default => 0,
            };

            $isUnlocked = isset($unlockedMap[$code]) || ($current >= $target);
            if ($isUnlocked) {
                $completedCount++;
            }

            $milestones[] = [
                'achievement_id' => (int) $def['achievement_id'],
                'code' => $code,
                'title' => $def['title'],
                'description' => $def['description'],
                'icon' => $def['icon'],
                'xp_reward' => (int) $def['xp_reward'],
                'criteria_type' => $type,
                'target_value' => $target,
                'current_value' => min($current, $target),
                'progress_ratio' => ($target > 0) ? min(1.0, round($current / $target, 2)) : 1.0,
                'is_unlocked' => $isUnlocked,
                'unlocked_at' => $unlockedMap[$code]['unlocked_at'] ?? null,
            ];
        }

        $totalCount = count($milestones);
        $completionPct = ($totalCount > 0) ? (int) round(($completedCount / $totalCount) * 100) : 0;

        return [
            'total_count' => $totalCount,
            'completed_count' => $completedCount,
            'completion_percentage' => $completionPct,
            'milestones' => $milestones,
        ];
    }

    /**
     * Creates a secure public share token for a passport.
     */
    public static function createShareToken(PDO $pdo, int $passportId, int $expiryDays = 30): array
    {
        // Generate secure 32-byte hex token
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);

        // Deactivate previous active shares
        $deact = $pdo->prepare("UPDATE passport_shares SET is_active = 0 WHERE passport_id = ?");
        $deact->execute([$passportId]);

        // Insert new active share
        $expiresAt = date('Y-m-d H:i:s', time() + ($expiryDays * 86400));
        $ins = $pdo->prepare("
            INSERT INTO passport_shares (passport_id, share_token_hash, is_active, expires_at, created_at)
            VALUES (?, ?, 1, ?, NOW())
        ");
        $ins->execute([$passportId, $tokenHash, $expiresAt]);

        return [
            'token' => $rawToken,
            'share_url' => "http://localhost/eventease_app/#/passport/shared/$rawToken",
            'expires_at' => $expiresAt,
            'is_active' => true,
        ];
    }

    /**
     * Resolves a public shared passport from a share token.
     * Sanitizes all output to ensure zero private leaks.
     */
    public static function getSharedPassport(PDO $pdo, string $token): ?array
    {
        $token = trim($token);
        if (strlen($token) < 32) {
            return null;
        }

        $tokenHash = hash('sha256', $token);

        $stmt = $pdo->prepare("
            SELECT ps.share_id, ps.passport_id, ps.is_active, ps.expires_at, ps.revoked_at,
                   cp.passport_number, cp.created_at AS passport_created_at,
                   u.user_id, u.name AS student_name, u.department
            FROM passport_shares ps
            JOIN campus_passports cp ON ps.passport_id = cp.passport_id
            JOIN users u ON cp.user_id = u.user_id
            WHERE ps.share_token_hash = ? AND ps.is_active = 1
        ");
        $stmt->execute([$tokenHash]);
        $share = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$share) {
            return null;
        }

        // Validate expiry and revocation
        if (!empty($share['revoked_at'])) {
            return null;
        }
        if (!empty($share['expires_at']) && strtotime($share['expires_at']) < time()) {
            return null;
        }

        $passportId = (int) $share['passport_id'];
        $userId = (int) $share['user_id'];

        // Verified statistics
        $eventsAttended = (int) $pdo->query("SELECT COUNT(DISTINCT event_id) FROM attendance WHERE user_id = $userId AND attendance_status = 'present'")->fetchColumn();
        $stampsCollected = (int) $pdo->query("SELECT COUNT(*) FROM passport_stamps WHERE passport_id = $passportId")->fetchColumn();
        $categoriesExplored = (int) $pdo->query("
            SELECT COUNT(DISTINCT e.category_id)
            FROM attendance a
            JOIN events e ON a.event_id = e.event_id
            WHERE a.user_id = $userId AND a.attendance_status = 'present' AND e.category_id IS NOT NULL
        ")->fetchColumn();
        $departmentsExplored = (int) $pdo->query("
            SELECT COUNT(DISTINCT NULLIF(TRIM(e.department), ''))
            FROM attendance a
            JOIN events e ON a.event_id = e.event_id
            WHERE a.user_id = $userId AND a.attendance_status = 'present'
        ")->fetchColumn();
        $totalXp = XpHelper::getUserXpBalance($pdo, $userId);
        $achievementsUnlocked = (int) $pdo->query("SELECT COUNT(*) FROM user_achievements WHERE user_id = $userId")->fetchColumn();

        // Verified stamps (public fields only)
        $stampsStmt = $pdo->prepare("
            SELECT ps.stamp_type, ps.stamp_title, ps.stamp_description, ps.earned_at,
                   e.venue, e.department, c.category_name
            FROM passport_stamps ps
            JOIN events e ON ps.event_id = e.event_id
            LEFT JOIN categories c ON e.category_id = c.category_id
            WHERE ps.passport_id = ?
            ORDER BY ps.earned_at DESC
        ");
        $stampsStmt->execute([$passportId]);
        $stamps = $stampsStmt->fetchAll(PDO::FETCH_ASSOC);

        // Milestones
        $milestones = self::getPassportMilestones($pdo, $userId);

        return [
            'passport_number' => $share['passport_number'],
            'student_name' => $share['student_name'],
            'department' => $share['department'] ?? 'General',
            'member_since' => date('F Y', strtotime($share['passport_created_at'])),
            'statistics' => [
                'events_attended' => $eventsAttended,
                'stamps_collected' => $stampsCollected,
                'categories_explored' => $categoriesExplored,
                'departments_explored' => $departmentsExplored,
                'total_xp' => $totalXp,
                'achievements_unlocked' => $achievementsUnlocked,
                'completion_percentage' => $milestones['completion_percentage'],
            ],
            'stamps' => $stamps,
            'milestones' => array_filter($milestones['milestones'], fn($m) => $m['is_unlocked']),
        ];
    }

    /**
     * Revokes active share for a passport.
     */
    public static function revokeShareToken(PDO $pdo, int $passportId): bool
    {
        $stmt = $pdo->prepare("
            UPDATE passport_shares
            SET is_active = 0, revoked_at = NOW()
            WHERE passport_id = ? AND is_active = 1
        ");
        $stmt->execute([$passportId]);
        return $stmt->rowCount() > 0;
    }
}

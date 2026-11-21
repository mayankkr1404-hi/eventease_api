<?php

require_once __DIR__ . '/notification_helper.php';
require_once __DIR__ . '/achievement_helper.php';

/**
 * EventEase Campus XP Helper
 * 
 * Manages the immutable XP transaction ledger, balance calculations,
 * deterministic ranking, and activity-based XP awarding.
 */
class XpHelper
{
    // Configurable XP Rules
    public const ATTENDANCE_XP = 50;
    public const FEEDBACK_XP = 10;
    public const FIRST_EVENT_BONUS_XP = 25;

    /**
     * Appends an immutable XP transaction to the ledger.
     * Guaranteed idempotent by unique idempotency_key constraint.
     */
    public static function awardXp(
        PDO $pdo,
        int $userId,
        string $activityType,
        int $amount,
        string $idempotencyKey,
        string $description,
        ?int $eventId = null
    ): bool {
        if ($amount <= 0) {
            throw new InvalidArgumentException("XP amount must be a positive integer greater than zero.");
        }

        try {
            $stmt = $pdo->prepare(
                "INSERT IGNORE INTO xp_transactions 
                 (user_id, event_id, activity_type, xp_amount, idempotency_key, description, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, NOW())"
            );
            $stmt->execute([$userId, $eventId, $activityType, $amount, $idempotencyKey, $description]);
            return $stmt->rowCount() > 0;
        } catch (Exception $e) {
            error_log("XP Award Error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Calculates the student's total XP balance dynamically from the ledger.
     */
    public static function getUserXpBalance(PDO $pdo, int $userId): int
    {
        $stmt = $pdo->prepare(
            "SELECT COALESCE(SUM(xp_amount), 0) FROM xp_transactions WHERE user_id = ?"
        );
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Calculates the student's XP earned in the current calendar month.
     */
    public static function getUserMonthlyXp(PDO $pdo, int $userId): int
    {
        $stmt = $pdo->prepare(
            "SELECT COALESCE(SUM(xp_amount), 0) 
             FROM xp_transactions 
             WHERE user_id = ? 
               AND created_at >= DATE_FORMAT(NOW(), '%Y-%m-01 00:00:00')
               AND created_at < DATE_FORMAT(DATE_ADD(NOW(), INTERVAL 1 MONTH), '%Y-%m-01 00:00:00')"
        );
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Calculates deterministic student rank for all-time or monthly period.
     * Tie-breaking: Total XP DESC, Attended Events Count DESC, user_id ASC.
     */
    public static function getUserRank(PDO $pdo, int $userId, string $period = 'all_time'): ?int
    {
        $dateFilter = ($period === 'monthly')
            ? "AND xt.created_at >= DATE_FORMAT(NOW(), '%Y-%m-01 00:00:00') AND xt.created_at < DATE_FORMAT(DATE_ADD(NOW(), INTERVAL 1 MONTH), '%Y-%m-01 00:00:00')"
            : "";

        $sql = "
            SELECT u.user_id,
                   COALESCE(SUM(xt.xp_amount), 0) AS total_xp,
                   COUNT(DISTINCT a.event_id) AS events_attended,
                   COUNT(DISTINCT ua.achievement_id) AS achievements_unlocked
            FROM users u
            INNER JOIN xp_transactions xt ON u.user_id = xt.user_id $dateFilter
            LEFT JOIN attendance a ON u.user_id = a.user_id AND a.attendance_status = 'present'
            LEFT JOIN user_achievements ua ON u.user_id = ua.user_id
            WHERE u.role = 'student' AND u.account_status = 'active'
            GROUP BY u.user_id
            ORDER BY total_xp DESC, events_attended DESC, achievements_unlocked DESC, u.user_id ASC
        ";

        $stmt = $pdo->query($sql);
        $rank = 1;
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if ((int) $row['user_id'] === $userId) {
                return $rank;
            }
            $rank++;
        }

        return null;
    }

    /**
     * Awards attendance XP and evaluates first-event bonus and achievements.
     */
    public static function awardAttendanceXp(PDO $pdo, int $userId, int $eventId): array
    {
        $awarded = [];
        $totalXpGained = 0;

        // Fetch event title
        $titleStmt = $pdo->prepare("SELECT title FROM events WHERE event_id = ?");
        $titleStmt->execute([$eventId]);
        $eventTitle = $titleStmt->fetchColumn() ?: "Event #$eventId";

        // 1. Core Attendance XP (50 XP)
        $attKey = "att_{$eventId}_{$userId}";
        $attSuccess = self::awardXp(
            $pdo,
            $userId,
            'event_attendance',
            self::ATTENDANCE_XP,
            $attKey,
            "Attended event: $eventTitle",
            $eventId
        );

        if ($attSuccess) {
            $awarded[] = [
                'type' => 'event_attendance',
                'amount' => self::ATTENDANCE_XP,
                'description' => "Attended event: $eventTitle"
            ];
            $totalXpGained += self::ATTENDANCE_XP;
        }

        // 2. First-Event Bonus (25 XP)
        $attCountStmt = $pdo->prepare(
            "SELECT COUNT(DISTINCT event_id) FROM attendance WHERE user_id = ? AND attendance_status = 'present'"
        );
        $attCountStmt->execute([$userId]);
        $totalAttended = (int) $attCountStmt->fetchColumn();

        if ($totalAttended === 1) {
            $bonusKey = "first_event_{$userId}";
            $bonusSuccess = self::awardXp(
                $pdo,
                $userId,
                'first_event_bonus',
                self::FIRST_EVENT_BONUS_XP,
                $bonusKey,
                "First Event Welcome Bonus! 🎉",
                $eventId
            );

            if ($bonusSuccess) {
                $awarded[] = [
                    'type' => 'first_event_bonus',
                    'amount' => self::FIRST_EVENT_BONUS_XP,
                    'description' => "First Event Welcome Bonus! 🎉"
                ];
                $totalXpGained += self::FIRST_EVENT_BONUS_XP;

                NotificationHelper::createNotification(
                    $pdo,
                    $userId,
                    "First Event Bonus! 🌟",
                    "You earned +" . self::FIRST_EVENT_BONUS_XP . " bonus XP for attending your first campus event!",
                    'xp_earned',
                    $eventId
                );
            }
        }

        // 3. Evaluate Achievements
        $newAchievements = AchievementHelper::evaluateAchievements($pdo, $userId);

        if ($totalXpGained > 0 && $totalAttended > 1) {
            NotificationHelper::createNotification(
                $pdo,
                $userId,
                "XP Earned! ⚡",
                "You earned +$totalXpGained XP for attending '$eventTitle'.",
                'xp_earned',
                $eventId
            );
        }

        return [
            'xp_gained' => $totalXpGained,
            'transactions' => $awarded,
            'new_achievements' => $newAchievements,
            'new_balance' => self::getUserXpBalance($pdo, $userId)
        ];
    }

    /**
     * Awards feedback submission XP (10 XP) and evaluates feedback achievements.
     */
    public static function awardFeedbackXp(PDO $pdo, int $userId, int $eventId): array
    {
        $titleStmt = $pdo->prepare("SELECT title FROM events WHERE event_id = ?");
        $titleStmt->execute([$eventId]);
        $eventTitle = $titleStmt->fetchColumn() ?: "Event #$eventId";

        $fbKey = "fb_{$eventId}_{$userId}";
        $success = self::awardXp(
            $pdo,
            $userId,
            'feedback_submission',
            self::FEEDBACK_XP,
            $fbKey,
            "Submitted review for: $eventTitle",
            $eventId
        );

        $newAchievements = [];
        if ($success) {
            NotificationHelper::createNotification(
                $pdo,
                $userId,
                "Feedback Submitted! 💬",
                "You earned +" . self::FEEDBACK_XP . " XP for reviewing '$eventTitle'.",
                'xp_earned',
                $eventId
            );

            $newAchievements = AchievementHelper::evaluateAchievements($pdo, $userId);
        }

        return [
            'xp_gained' => $success ? self::FEEDBACK_XP : 0,
            'new_achievements' => $newAchievements,
            'new_balance' => self::getUserXpBalance($pdo, $userId)
        ];
    }
}

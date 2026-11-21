<?php

require_once __DIR__ . '/notification_helper.php';

/**
 * EventEase Achievement Engine
 * 
 * Automatically evaluates criteria against actual database counts,
 * prevents duplicate unlocks, and issues corresponding XP rewards.
 */
class AchievementHelper
{
    /**
     * Automatically evaluates all active achievement criteria for a student.
     * Returns an array of newly unlocked achievements.
     */
    public static function evaluateAchievements(PDO $pdo, int $userId): array
    {
        // 1. Fetch genuine database activity metrics
        $attCountStmt = $pdo->prepare(
            "SELECT COUNT(DISTINCT event_id) FROM attendance WHERE user_id = ? AND attendance_status = 'present'"
        );
        $attCountStmt->execute([$userId]);
        $eventsAttended = (int) $attCountStmt->fetchColumn();

        $fbCountStmt = $pdo->prepare(
            "SELECT COUNT(DISTINCT event_id) FROM feedback WHERE user_id = ?"
        );
        $fbCountStmt->execute([$userId]);
        $feedbackSubmitted = (int) $fbCountStmt->fetchColumn();

        // 2. Fetch all active achievements
        $achStmt = $pdo->query(
            "SELECT achievement_id, achievement_code, title, description, icon, xp_reward, criteria_type, criteria_value
             FROM achievements
             WHERE is_active = 1
             ORDER BY criteria_value ASC"
        );
        $achievements = $achStmt->fetchAll(PDO::FETCH_ASSOC);

        // 3. Fetch already unlocked achievements for user
        $unlockedStmt = $pdo->prepare(
            "SELECT achievement_id FROM user_achievements WHERE user_id = ?"
        );
        $unlockedStmt->execute([$userId]);
        $alreadyUnlocked = array_flip($unlockedStmt->fetchAll(PDO::FETCH_COLUMN));

        $newlyUnlocked = [];

        foreach ($achievements as $ach) {
            $achId = (int) $ach['achievement_id'];
            if (isset($alreadyUnlocked[$achId])) {
                continue; // Already unlocked
            }

            $satisfied = false;
            if ($ach['criteria_type'] === 'events_attended' && $eventsAttended >= (int) $ach['criteria_value']) {
                $satisfied = true;
            } elseif ($ach['criteria_type'] === 'feedback_submitted' && $feedbackSubmitted >= (int) $ach['criteria_value']) {
                $satisfied = true;
            }

            if ($satisfied) {
                // Unlock achievement atomically
                $insertStmt = $pdo->prepare(
                    "INSERT IGNORE INTO user_achievements (user_id, achievement_id, xp_awarded, unlocked_at)
                     VALUES (?, ?, ?, NOW())"
                );
                $insertStmt->execute([$userId, $achId, $ach['xp_reward']]);

                if ($insertStmt->rowCount() > 0) {
                    // Award XP for unlocking achievement
                    require_once __DIR__ . '/xp_helper.php';
                    $xpKey = "ach_{$achId}_{$userId}";
                    XpHelper::awardXp(
                        $pdo,
                        $userId,
                        'achievement_reward',
                        (int) $ach['xp_reward'],
                        $xpKey,
                        "Unlocked badge: {$ach['title']}",
                        null
                    );

                    // Notify student
                    NotificationHelper::createNotification(
                        $pdo,
                        $userId,
                        "Badge Unlocked! 🏆 {$ach['title']}",
                        "Congratulations! You unlocked '{$ach['title']}' and earned +{$ach['xp_reward']} XP!",
                        'achievement_unlocked',
                        null
                    );

                    $newlyUnlocked[] = [
                        'achievement_id' => $achId,
                        'code' => $ach['achievement_code'],
                        'title' => $ach['title'],
                        'description' => $ach['description'],
                        'icon' => $ach['icon'],
                        'xp_reward' => (int) $ach['xp_reward'],
                        'unlocked_at' => date('Y-m-d H:i:s'),
                    ];
                }
            }
        }

        return $newlyUnlocked;
    }

    /**
     * Returns full achievement list with unlock status and progress for a student.
     */
    public static function getStudentAchievements(PDO $pdo, int $userId): array
    {
        // Activity counts
        $attStmt = $pdo->prepare(
            "SELECT COUNT(DISTINCT event_id) FROM attendance WHERE user_id = ? AND attendance_status = 'present'"
        );
        $attStmt->execute([$userId]);
        $eventsAttended = (int) $attStmt->fetchColumn();

        $fbStmt = $pdo->prepare(
            "SELECT COUNT(DISTINCT event_id) FROM feedback WHERE user_id = ?"
        );
        $fbStmt->execute([$userId]);
        $feedbackSubmitted = (int) $fbStmt->fetchColumn();

        $sql = "
            SELECT a.achievement_id, a.achievement_code, a.title, a.description,
                   a.icon, a.xp_reward, a.criteria_type, a.criteria_value,
                   ua.unlocked_at,
                   (ua.id IS NOT NULL) AS is_unlocked
            FROM achievements a
            LEFT JOIN user_achievements ua 
                ON a.achievement_id = ua.achievement_id AND ua.user_id = ?
            WHERE a.is_active = 1
            ORDER BY a.criteria_value ASC, a.achievement_id ASC
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $results = [];
        $totalUnlocked = 0;

        foreach ($rows as $r) {
            $currentProgress = ($r['criteria_type'] === 'events_attended')
                ? $eventsAttended
                : $feedbackSubmitted;

            $target = (int) $r['criteria_value'];
            $isUnlocked = (bool) $r['is_unlocked'];
            if ($isUnlocked) {
                $totalUnlocked++;
            }

            $percent = $target > 0 ? min(1.0, round($currentProgress / $target, 2)) : 1.0;

            $results[] = [
                'achievement_id' => (int) $r['achievement_id'],
                'code' => $r['achievement_code'],
                'title' => $r['title'],
                'description' => $r['description'],
                'icon' => $r['icon'],
                'xp_reward' => (int) $r['xp_reward'],
                'criteria_type' => $r['criteria_type'],
                'criteria_value' => $target,
                'current_progress' => min($currentProgress, $target),
                'progress_percentage' => $isUnlocked ? 1.0 : $percent,
                'is_unlocked' => $isUnlocked,
                'unlocked_at' => $r['unlocked_at']
            ];
        }

        return [
            'total_achievements' => count($results),
            'unlocked_count' => $totalUnlocked,
            'locked_count' => count($results) - $totalUnlocked,
            'achievements' => $results
        ];
    }
}

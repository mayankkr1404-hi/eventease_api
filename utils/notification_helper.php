<?php

/**
 * EventEase In-App Notification Helper
 */
class NotificationHelper
{
    public static function createNotification(
        PDO $pdo,
        int $userId,
        string $title,
        string $message,
        string $type,
        ?int $eventId = null
    ): int {
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO in_app_notifications (user_id, title, message, type, related_event_id, is_read, created_at)
                 VALUES (?, ?, ?, ?, ?, 0, NOW())"
            );
            $stmt->execute([$userId, $title, $message, $type, $eventId]);
            return (int) $pdo->lastInsertId();
        } catch (Exception $e) {
            error_log("Failed to create notification: " . $e->getMessage());
            return 0;
        }
    }

    public static function getUserNotifications(PDO $pdo, int $userId, int $limit = 30): array
    {
        $stmt = $pdo->prepare(
            "SELECT n.notification_id, n.user_id, n.title, n.message, n.type,
                    n.related_event_id, n.is_read, n.created_at, e.title AS event_title
             FROM in_app_notifications n
             LEFT JOIN events e ON n.related_event_id = e.event_id
             WHERE n.user_id = ?
             ORDER BY n.created_at DESC
             LIMIT ?"
        );
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function getUnreadCount(PDO $pdo, int $userId): int
    {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM in_app_notifications WHERE user_id = ? AND is_read = 0"
        );
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }

    public static function markAllRead(PDO $pdo, int $userId): int
    {
        $stmt = $pdo->prepare(
            "UPDATE in_app_notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0"
        );
        $stmt->execute([$userId]);
        return $stmt->rowCount();
    }
}

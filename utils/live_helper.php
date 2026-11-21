<?php

require_once __DIR__ . '/notification_helper.php';

/**
 * EventEase Live Event Mode Helper
 * 
 * Manages live session states, validated transitions,
 * announcements, schedule sessions, and live attendance metrics.
 */
class LiveHelper
{
    public const VALID_ANNOUNCEMENT_TYPES = ['general', 'important', 'schedule_update', 'venue_change', 'emergency'];
    public const VALID_SCHEDULE_STATUSES = ['upcoming', 'ongoing', 'completed', 'cancelled'];

    /**
     * Verifies student/general event access. Event must be published unless user is admin or owner.
     */
    public static function checkEventAccess(PDO $pdo, int $eventId, ?object $user = null): array
    {
        $stmt = $pdo->prepare("
            SELECT e.event_id, e.title, e.description, e.department, e.venue,
                   e.start_time, e.end_time, e.capacity, e.status, e.organizer_id,
                   c.category_name, u.name AS organizer_name, u.email AS organizer_email
            FROM events e
            LEFT JOIN categories c ON e.category_id = c.category_id
            JOIN users u ON e.organizer_id = u.user_id
            WHERE e.event_id = ?
        ");
        $stmt->execute([$eventId]);
        $event = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$event) {
            throw new RuntimeException("Event #$eventId not found.", 404);
        }

        $isPrivileged = ($user && ($user->role === 'admin' || (int) $user->user_id === (int) $event['organizer_id']));

        if ($event['status'] !== 'published' && !$isPrivileged) {
            throw new RuntimeException("Live Event Mode is available only for published events.", 403);
        }

        return $event;
    }

    /**
     * Verifies organizer ownership or admin authority.
     */
    public static function checkOrganizerOwnership(PDO $pdo, int $eventId, object $user): array
    {
        if ($user->role !== 'admin' && $user->role !== 'organizer') {
            throw new RuntimeException("Only organizers and administrators can control live events.", 403);
        }

        $event = self::checkEventAccess($pdo, $eventId, $user);

        if ($user->role === 'organizer' && (int) $event['organizer_id'] !== (int) $user->user_id) {
            throw new RuntimeException("You do not have permission to manage this event.", 403);
        }

        if ($event['status'] !== 'published') {
            throw new RuntimeException("Only approved and published events can be launched into Live Mode.", 400);
        }

        return $event;
    }

    /**
     * Gets live session record for an event.
     */
    public static function getLiveStatus(PDO $pdo, int $eventId): array
    {
        $stmt = $pdo->prepare("
            SELECT ls.*, u.name AS started_by_name
            FROM event_live_sessions ls
            JOIN users u ON ls.started_by = u.user_id
            WHERE ls.event_id = ?
        ");
        $stmt->execute([$eventId]);
        $session = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$session) {
            return [
                'event_id' => $eventId,
                'status' => 'not_started',
                'is_live' => false,
                'started_at' => null,
                'paused_at' => null,
                'resumed_at' => null,
                'ended_at' => null,
                'started_by_name' => null,
            ];
        }

        $status = $session['status'];
        return [
            'id' => (int) $session['id'],
            'event_id' => $eventId,
            'status' => $status,
            'is_live' => ($status === 'live'),
            'started_at' => $session['started_at'],
            'paused_at' => $session['paused_at'],
            'resumed_at' => $session['resumed_at'],
            'ended_at' => $session['ended_at'],
            'started_by_name' => $session['started_by_name'],
            'updated_at' => $session['updated_at'],
        ];
    }

    /**
     * Starts Live Mode for an event (transitions to 'live').
     */
    public static function startLiveMode(PDO $pdo, int $eventId, int $userId): array
    {
        $stmt = $pdo->prepare("SELECT * FROM event_live_sessions WHERE event_id = ? FOR UPDATE");
        $stmt->execute([$eventId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            if ($existing['status'] === 'live') {
                throw new RuntimeException("Event is already live.", 400);
            }
            if ($existing['status'] === 'ended') {
                throw new RuntimeException("Cannot restart a live event that has already ended.", 400);
            }
            // Transition from paused to live via resume or not_started
            $update = $pdo->prepare("
                UPDATE event_live_sessions
                SET status = 'live', started_at = COALESCE(started_at, NOW()), resumed_at = NOW()
                WHERE event_id = ?
            ");
            $update->execute([$eventId]);
        } else {
            $insert = $pdo->prepare("
                INSERT INTO event_live_sessions (event_id, started_by, status, started_at)
                VALUES (?, ?, 'live', NOW())
            ");
            $insert->execute([$eventId, $userId]);
        }

        // Post system announcement
        self::createAnnouncement(
            $pdo,
            $eventId,
            $userId,
            "Event is Now Live! 🎉",
            "Welcome! Live Mode is active. Keep an eye here for schedule updates and announcements.",
            'important'
        );

        return self::getLiveStatus($pdo, $eventId);
    }

    /**
     * Pauses Live Mode (transitions from 'live' to 'paused').
     */
    public static function pauseLiveMode(PDO $pdo, int $eventId, int $userId): array
    {
        $stmt = $pdo->prepare("SELECT * FROM event_live_sessions WHERE event_id = ? FOR UPDATE");
        $stmt->execute([$eventId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$existing || $existing['status'] !== 'live') {
            throw new RuntimeException("Cannot pause an event that is not currently live.", 400);
        }

        $update = $pdo->prepare("
            UPDATE event_live_sessions
            SET status = 'paused', paused_at = NOW()
            WHERE event_id = ?
        ");
        $update->execute([$eventId]);

        self::createAnnouncement(
            $pdo,
            $eventId,
            $userId,
            "Event Temporarily Paused ⏸️",
            "This event has been temporarily paused by the organizers. Please stand by for updates.",
            'schedule_update'
        );

        return self::getLiveStatus($pdo, $eventId);
    }

    /**
     * Resumes paused Live Mode (transitions from 'paused' to 'live').
     */
    public static function resumeLiveMode(PDO $pdo, int $eventId, int $userId): array
    {
        $stmt = $pdo->prepare("SELECT * FROM event_live_sessions WHERE event_id = ? FOR UPDATE");
        $stmt->execute([$eventId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$existing || $existing['status'] !== 'paused') {
            throw new RuntimeException("Cannot resume an event that is not currently paused.", 400);
        }

        $update = $pdo->prepare("
            UPDATE event_live_sessions
            SET status = 'live', resumed_at = NOW()
            WHERE event_id = ?
        ");
        $update->execute([$eventId]);

        self::createAnnouncement(
            $pdo,
            $eventId,
            $userId,
            "Event Resumed! ⚡",
            "The event has resumed. Sessions are back in progress.",
            'important'
        );

        return self::getLiveStatus($pdo, $eventId);
    }

    /**
     * Concludes Live Mode (transitions to 'ended').
     */
    public static function endLiveMode(PDO $pdo, int $eventId, int $userId): array
    {
        $stmt = $pdo->prepare("SELECT * FROM event_live_sessions WHERE event_id = ? FOR UPDATE");
        $stmt->execute([$eventId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$existing || $existing['status'] === 'ended' || $existing['status'] === 'not_started') {
            throw new RuntimeException("Cannot end an event that has already ended or not started.", 400);
        }

        $update = $pdo->prepare("
            UPDATE event_live_sessions
            SET status = 'ended', ended_at = NOW()
            WHERE event_id = ?
        ");
        $update->execute([$eventId]);

        self::createAnnouncement(
            $pdo,
            $eventId,
            $userId,
            "Event Concluded 🙏",
            "Thank you for attending! Please share your feedback in the event feedback section.",
            'general'
        );

        return self::getLiveStatus($pdo, $eventId);
    }

    /**
     * Retrieves live announcements.
     */
    public static function getAnnouncements(PDO $pdo, int $eventId, bool $activeOnly = true): array
    {
        $where = "WHERE a.event_id = ?";
        if ($activeOnly) {
            $where .= " AND a.is_active = 1";
        }

        $sql = "
            SELECT a.id AS announcement_id, a.event_id, a.organizer_id, a.title, a.message,
                   a.announcement_type, a.is_active, a.published_at, a.updated_at,
                   u.name AS author_name, u.role AS author_role
            FROM event_announcements a
            JOIN users u ON a.organizer_id = u.user_id
            $where
            ORDER BY a.published_at DESC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$eventId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Publishes a live announcement.
     */
    public static function createAnnouncement(
        PDO $pdo,
        int $eventId,
        int $organizerId,
        string $title,
        string $message,
        string $type = 'general'
    ): array {
        $title = trim(strip_tags($title));
        $message = trim(strip_tags($message));
        $type = strtolower(trim($type));

        if (strlen($title) < 3 || strlen($title) > 200) {
            throw new RuntimeException("Announcement title must be between 3 and 200 characters.", 400);
        }
        if (empty($message) || strlen($message) > 2000) {
            throw new RuntimeException("Announcement message must be between 1 and 2000 characters.", 400);
        }
        if (!in_array($type, self::VALID_ANNOUNCEMENT_TYPES, true)) {
            $type = 'general';
        }

        $stmt = $pdo->prepare("
            INSERT INTO event_announcements (event_id, organizer_id, title, message, announcement_type, is_active, published_at)
            VALUES (?, ?, ?, ?, ?, 1, NOW())
        ");
        $stmt->execute([$eventId, $organizerId, $title, $message, $type]);
        $announcementId = (int) $pdo->lastInsertId();

        // Broadcast to registered students
        try {
            $regUsers = $pdo->prepare("SELECT user_id FROM registrations WHERE event_id = ? AND status = 'registered'");
            $regUsers->execute([$eventId]);
            $attendees = $regUsers->fetchAll(PDO::FETCH_COLUMN);
            foreach ($attendees as $attUserId) {
                NotificationHelper::createNotification(
                    $pdo,
                    (int) $attUserId,
                    "Live Update: $title",
                    $message,
                    'live_announcement',
                    $eventId
                );
            }
        } catch (Exception $e) {
            error_log("Failed to broadcast announcement notification: " . $e->getMessage());
        }

        return [
            'announcement_id' => $announcementId,
            'event_id' => $eventId,
            'title' => $title,
            'message' => $message,
            'announcement_type' => $type,
            'is_active' => true,
            'published_at' => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * Edits an announcement.
     */
    public static function updateAnnouncement(
        PDO $pdo,
        int $announcementId,
        int $userId,
        bool $isAdmin,
        string $title,
        string $message,
        string $type
    ): array {
        $stmt = $pdo->prepare("SELECT a.*, e.organizer_id AS event_organizer_id FROM event_announcements a JOIN events e ON a.event_id = e.event_id WHERE a.id = ?");
        $stmt->execute([$announcementId]);
        $announcement = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$announcement) {
            throw new RuntimeException("Announcement #$announcementId not found.", 404);
        }

        if (!$isAdmin && (int) $announcement['organizer_id'] !== $userId && (int) $announcement['event_organizer_id'] !== $userId) {
            throw new RuntimeException("You do not have permission to edit this announcement.", 403);
        }

        $title = trim(strip_tags($title));
        $message = trim(strip_tags($message));
        $type = strtolower(trim($type));

        if (strlen($title) < 3 || strlen($title) > 200) {
            throw new RuntimeException("Announcement title must be between 3 and 200 characters.", 400);
        }
        if (empty($message) || strlen($message) > 2000) {
            throw new RuntimeException("Announcement message must be between 1 and 2000 characters.", 400);
        }
        if (!in_array($type, self::VALID_ANNOUNCEMENT_TYPES, true)) {
            $type = 'general';
        }

        $update = $pdo->prepare("
            UPDATE event_announcements
            SET title = ?, message = ?, announcement_type = ?, updated_at = NOW()
            WHERE id = ?
        ");
        $update->execute([$title, $message, $type, $announcementId]);

        return [
            'announcement_id' => $announcementId,
            'event_id' => (int) $announcement['event_id'],
            'title' => $title,
            'message' => $message,
            'announcement_type' => $type,
            'updated_at' => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * Soft-deletes an announcement.
     */
    public static function deleteAnnouncement(PDO $pdo, int $announcementId, int $userId, bool $isAdmin): bool
    {
        $stmt = $pdo->prepare("SELECT a.*, e.organizer_id AS event_organizer_id FROM event_announcements a JOIN events e ON a.event_id = e.event_id WHERE a.id = ?");
        $stmt->execute([$announcementId]);
        $announcement = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$announcement) {
            throw new RuntimeException("Announcement not found.", 404);
        }

        if (!$isAdmin && (int) $announcement['organizer_id'] !== $userId && (int) $announcement['event_organizer_id'] !== $userId) {
            throw new RuntimeException("You do not have permission to delete this announcement.", 403);
        }

        $update = $pdo->prepare("UPDATE event_announcements SET is_active = 0, updated_at = NOW() WHERE id = ?");
        $update->execute([$announcementId]);
        return $update->rowCount() > 0;
    }

    /**
     * Retrieves event schedule items with ongoing session highlight.
     */
    public static function getSchedule(PDO $pdo, int $eventId): array
    {
        $stmt = $pdo->prepare("
            SELECT id AS item_id, event_id, title, description, venue,
                   start_at, end_at, display_order, status, created_at, updated_at
            FROM event_schedule_items
            WHERE event_id = ?
            ORDER BY display_order ASC, start_at ASC
        ");
        $stmt->execute([$eventId]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $now = date('Y-m-d H:i:s');
        $ongoingItem = null;
        $nextUpcomingItem = null;

        foreach ($items as &$item) {
            $isCurrent = ($item['status'] === 'ongoing') || ($item['status'] === 'upcoming' && $item['start_at'] <= $now && $item['end_at'] >= $now);
            $item['is_current'] = $isCurrent;

            if ($isCurrent && !$ongoingItem) {
                $ongoingItem = $item;
            } elseif ($item['status'] === 'upcoming' && $item['start_at'] > $now && !$nextUpcomingItem) {
                $nextUpcomingItem = $item;
            }
        }
        unset($item);

        return [
            'total_sessions' => count($items),
            'ongoing_session' => $ongoingItem,
            'next_session' => $nextUpcomingItem,
            'schedule' => $items,
        ];
    }

    /**
     * Adds a schedule item.
     */
    public static function createScheduleItem(
        PDO $pdo,
        int $eventId,
        string $title,
        ?string $description,
        ?string $venue,
        string $startAt,
        string $endAt,
        int $displayOrder = 0,
        string $status = 'upcoming'
    ): array {
        $title = trim(strip_tags($title));
        $description = $description ? trim(strip_tags($description)) : null;
        $venue = $venue ? trim(strip_tags($venue)) : null;
        $status = strtolower(trim($status));

        if (strlen($title) < 2 || strlen($title) > 200) {
            throw new RuntimeException("Session title must be between 2 and 200 characters.", 400);
        }

        $sTime = strtotime($startAt);
        $eTime = strtotime($endAt);

        if (!$sTime || !$eTime || $eTime <= $sTime) {
            throw new RuntimeException("End time must be strictly later than start time.", 400);
        }

        if (!in_array($status, self::VALID_SCHEDULE_STATUSES, true)) {
            $status = 'upcoming';
        }

        $stmt = $pdo->prepare("
            INSERT INTO event_schedule_items (event_id, title, description, venue, start_at, end_at, display_order, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$eventId, $title, $description, $venue, date('Y-m-d H:i:s', $sTime), date('Y-m-d H:i:s', $eTime), $displayOrder, $status]);
        $itemId = (int) $pdo->lastInsertId();

        return [
            'item_id' => $itemId,
            'event_id' => $eventId,
            'title' => $title,
            'description' => $description,
            'venue' => $venue,
            'start_at' => date('Y-m-d H:i:s', $sTime),
            'end_at' => date('Y-m-d H:i:s', $eTime),
            'display_order' => $displayOrder,
            'status' => $status,
        ];
    }

    /**
     * Updates a schedule item.
     */
    public static function updateScheduleItem(
        PDO $pdo,
        int $itemId,
        int $eventId,
        string $title,
        ?string $description,
        ?string $venue,
        string $startAt,
        string $endAt,
        int $displayOrder,
        string $status
    ): array {
        $stmt = $pdo->prepare("SELECT * FROM event_schedule_items WHERE id = ? AND event_id = ?");
        $stmt->execute([$itemId, $eventId]);
        $item = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$item) {
            throw new RuntimeException("Schedule item #$itemId not found.", 404);
        }

        $title = trim(strip_tags($title));
        $description = $description ? trim(strip_tags($description)) : null;
        $venue = $venue ? trim(strip_tags($venue)) : null;
        $status = strtolower(trim($status));

        if (strlen($title) < 2 || strlen($title) > 200) {
            throw new RuntimeException("Session title must be between 2 and 200 characters.", 400);
        }

        $sTime = strtotime($startAt);
        $eTime = strtotime($endAt);

        if (!$sTime || !$eTime || $eTime <= $sTime) {
            throw new RuntimeException("End time must be strictly later than start time.", 400);
        }

        if (!in_array($status, self::VALID_SCHEDULE_STATUSES, true)) {
            $status = $item['status'];
        }

        $update = $pdo->prepare("
            UPDATE event_schedule_items
            SET title = ?, description = ?, venue = ?, start_at = ?, end_at = ?, display_order = ?, status = ?, updated_at = NOW()
            WHERE id = ? AND event_id = ?
        ");
        $update->execute([$title, $description, $venue, date('Y-m-d H:i:s', $sTime), date('Y-m-d H:i:s', $eTime), $displayOrder, $status, $itemId, $eventId]);

        return [
            'item_id' => $itemId,
            'event_id' => $eventId,
            'title' => $title,
            'description' => $description,
            'venue' => $venue,
            'start_at' => date('Y-m-d H:i:s', $sTime),
            'end_at' => date('Y-m-d H:i:s', $eTime),
            'display_order' => $displayOrder,
            'status' => $status,
        ];
    }

    /**
     * Updates status of a schedule item.
     */
    public static function updateScheduleStatus(PDO $pdo, int $itemId, int $eventId, string $newStatus): bool
    {
        $newStatus = strtolower(trim($newStatus));
        if (!in_array($newStatus, self::VALID_SCHEDULE_STATUSES, true)) {
            throw new RuntimeException("Invalid schedule status: $newStatus", 400);
        }

        $stmt = $pdo->prepare("UPDATE event_schedule_items SET status = ?, updated_at = NOW() WHERE id = ? AND event_id = ?");
        $stmt->execute([$newStatus, $itemId, $eventId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Deletes a schedule item.
     */
    public static function deleteScheduleItem(PDO $pdo, int $itemId, int $eventId): bool
    {
        $stmt = $pdo->prepare("DELETE FROM event_schedule_items WHERE id = ? AND event_id = ?");
        $stmt->execute([$itemId, $eventId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Computes live statistics from existing registration & attendance records.
     */
    public static function getLiveStatistics(PDO $pdo, int $eventId): array
    {
        $capStmt = $pdo->prepare("SELECT capacity, status FROM events WHERE event_id = ?");
        $capStmt->execute([$eventId]);
        $ev = $capStmt->fetch(PDO::FETCH_ASSOC);

        $capacity = (int) ($ev['capacity'] ?? 0);

        // Registered count
        $regStmt = $pdo->prepare("SELECT COUNT(*) FROM registrations WHERE event_id = ? AND status = 'registered'");
        $regStmt->execute([$eventId]);
        $registeredCount = (int) $regStmt->fetchColumn();

        // Verified attendance count
        $attStmt = $pdo->prepare("SELECT COUNT(DISTINCT user_id) FROM attendance WHERE event_id = ? AND attendance_status = 'present'");
        $attStmt->execute([$eventId]);
        $attendanceCount = (int) $attStmt->fetchColumn();

        // Attendance rate
        $attendanceRate = $registeredCount > 0 ? round(($attendanceCount / $registeredCount) * 100, 1) : 0.0;
        $capacityFilledRate = $capacity > 0 ? round(($registeredCount / $capacity) * 100, 1) : 0.0;

        // Announcement count
        $annCount = (int) $pdo->query("SELECT COUNT(*) FROM event_announcements WHERE event_id = $eventId AND is_active = 1")->fetchColumn();

        // Schedule session count
        $schCount = (int) $pdo->query("SELECT COUNT(*) FROM event_schedule_items WHERE event_id = $eventId")->fetchColumn();

        return [
            'event_id' => $eventId,
            'capacity' => $capacity,
            'registered_count' => $registeredCount,
            'attendance_count' => $attendanceCount,
            'attendance_percentage' => $attendanceRate,
            'capacity_filled_percentage' => $capacityFilledRate,
            'active_announcements' => $annCount,
            'total_sessions' => $schCount,
            'server_time' => date('Y-m-d H:i:s'),
        ];
    }
}

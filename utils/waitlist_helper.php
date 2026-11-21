<?php

require_once __DIR__ . '/notification_helper.php';
require_once __DIR__ . '/ticket_helper.php';

/**
 * EventEase Intelligent Waitlist Helper
 * 
 * Manages explicit waitlist states (waiting, offered, accepted, expired, declined, promoted, cancelled),
 * time-limited seat offers, concurrency row-locks, and automatic cascaded promotions.
 */
class WaitlistHelper
{
    public const DEFAULT_OFFER_VALIDITY_MINUTES = 15;

    /**
     * Offers an available seat to the next eligible student in the queue.
     * Atomically locks the rows with FOR UPDATE.
     */
    public static function offerSeatToNextStudent(
        PDO $pdo,
        int $eventId,
        int $validityMinutes = self::DEFAULT_OFFER_VALIDITY_MINUTES
    ): ?array {
        // 1. First process any already expired offers for this event
        self::processExpiredOffers($pdo, $eventId);

        // 2. Re-check event capacity and active offers
        $eventStmt = $pdo->prepare(
            "SELECT event_id, title, capacity, status, end_time FROM events WHERE event_id = ? FOR UPDATE"
        );
        $eventStmt->execute([$eventId]);
        $event = $eventStmt->fetch(PDO::FETCH_ASSOC);

        if (!$event || $event['status'] !== 'published') {
            return null;
        }

        // Count confirmed registrations
        $regCountStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM registrations WHERE event_id = ? AND status = 'registered'"
        );
        $regCountStmt->execute([$eventId]);
        $registeredCount = (int) $regCountStmt->fetchColumn();

        // Count pending active offers
        $offerCountStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM waitlist WHERE event_id = ? AND status = 'offered' AND offer_expires_at > NOW()"
        );
        $offerCountStmt->execute([$eventId]);
        $activeOffersCount = (int) $offerCountStmt->fetchColumn();

        $availableSlots = (int) $event['capacity'] - ($registeredCount + $activeOffersCount);
        if ($availableSlots <= 0) {
            // No slots available to offer
            return null;
        }

        // 3. Find the next eligible waiting student
        $nextStmt = $pdo->prepare(
            "SELECT waitlist_id, user_id, queue_position
             FROM waitlist
             WHERE event_id = ? AND status = 'waiting'
             ORDER BY queue_position ASC, joined_at ASC, waitlist_id ASC
             LIMIT 1
             FOR UPDATE"
        );
        $nextStmt->execute([$eventId]);
        $nextStudent = $nextStmt->fetch(PDO::FETCH_ASSOC);

        if (!$nextStudent) {
            return null; // No one waiting
        }

        $waitlistId = (int) $nextStudent['waitlist_id'];
        $userId = (int) $nextStudent['user_id'];

        // 4. Generate secure offer token and expiration window
        $offerToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $offerToken);
        $expiresAt = date('Y-m-d H:i:s', time() + ($validityMinutes * 60));

        $updateOfferStmt = $pdo->prepare(
            "UPDATE waitlist
             SET status = 'offered',
                 offered_at = NOW(),
                 offer_expires_at = ?,
                 offer_token_hash = ?
             WHERE waitlist_id = ?"
        );
        $updateOfferStmt->execute([$expiresAt, $tokenHash, $waitlistId]);

        // 5. Send in-app notification
        NotificationHelper::createNotification(
            $pdo,
            $userId,
            "Seat Available! 🎟️ {$event['title']}",
            "A seat has opened up for you in '{$event['title']}'! You have {$validityMinutes} minutes to accept your offer.",
            'waitlist_offer',
            $eventId
        );

        return [
            'waitlist_id' => $waitlistId,
            'event_id' => $eventId,
            'user_id' => $userId,
            'status' => 'offered',
            'expires_at' => $expiresAt,
            'validity_minutes' => $validityMinutes,
            'offer_token' => $offerToken,
        ];
    }

    /**
     * Scans and processes expired seat offers.
     * Cascades the vacancy to the next waiting student immediately.
     */
    public static function processExpiredOffers(PDO $pdo, ?int $eventId = null): array
    {
        $sql = "
            SELECT w.waitlist_id, w.event_id, w.user_id, e.title AS event_title
            FROM waitlist w
            JOIN events e ON w.event_id = e.event_id
            WHERE w.status = 'offered' AND w.offer_expires_at < NOW()
        ";
        if ($eventId) {
            $sql .= " AND w.event_id = " . (int) $eventId;
        }
        $sql .= " FOR UPDATE";

        $stmt = $pdo->prepare($sql);
        $stmt->execute();
        $expiredList = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $processed = [];

        foreach ($expiredList as $exp) {
            $wId = (int) $exp['waitlist_id'];
            $uId = (int) $exp['user_id'];
            $eId = (int) $exp['event_id'];

            // Mark expired
            $expStmt = $pdo->prepare(
                "UPDATE waitlist 
                 SET status = 'expired', response_at = NOW() 
                 WHERE waitlist_id = ? AND status = 'offered'"
            );
            $expStmt->execute([$wId]);

            NotificationHelper::createNotification(
                $pdo,
                $uId,
                "Offer Expired ⏱️",
                "Your seat offer for '{$exp['event_title']}' has expired because it was not accepted within the time window.",
                'waitlist_expired',
                $eId
            );

            // Cascade seat to next waiting student
            $nextOffer = self::offerSeatToNextStudent($pdo, $eId);

            $processed[] = [
                'expired_waitlist_id' => $wId,
                'user_id' => $uId,
                'event_id' => $eId,
                'cascaded_offer' => $nextOffer
            ];
        }

        return $processed;
    }

    /**
     * Accepts an active seat offer, creates/updates registration,
     * and issues the Phase 1 QR ticket.
     */
    public static function acceptOffer(PDO $pdo, int $waitlistId, int $userId): array
    {
        // 1. Row-lock waitlist entry
        $wStmt = $pdo->prepare(
            "SELECT w.waitlist_id, w.event_id, w.user_id, w.status, w.offer_expires_at,
                    e.title AS event_title, e.capacity, e.status AS event_status, e.end_time
             FROM waitlist w
             JOIN events e ON w.event_id = e.event_id
             WHERE w.waitlist_id = ? AND w.user_id = ?
             FOR UPDATE"
        );
        $wStmt->execute([$waitlistId, $userId]);
        $offer = $wStmt->fetch(PDO::FETCH_ASSOC);

        if (!$offer) {
            throw new RuntimeException('Waitlist offer record not found.');
        }

        if ($offer['status'] !== 'offered') {
            throw new RuntimeException("Cannot accept offer with status '{$offer['status']}'.");
        }

        // Verify expiration
        if (strtotime($offer['offer_expires_at']) < time()) {
            // Mark expired and cascade
            $pdo->prepare("UPDATE waitlist SET status = 'expired', response_at = NOW() WHERE waitlist_id = ?")
                ->execute([$waitlistId]);
            self::offerSeatToNextStudent($pdo, (int) $offer['event_id']);
            throw new RuntimeException('This seat offer has expired.');
        }

        $eventId = (int) $offer['event_id'];

        // 2. Lock event row and check capacity
        $eventStmt = $pdo->prepare("SELECT capacity, status FROM events WHERE event_id = ? FOR UPDATE");
        $eventStmt->execute([$eventId]);
        $event = $eventStmt->fetch(PDO::FETCH_ASSOC);

        if (!$event || $event['status'] !== 'published') {
            throw new RuntimeException('This event is no longer accepting registrations.');
        }

        // Strict capacity verification under row lock
        $countStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM registrations WHERE event_id = ? AND status = 'registered'"
        );
        $countStmt->execute([$eventId]);
        $registeredCount = (int) $countStmt->fetchColumn();

        if ($registeredCount >= (int) $event['capacity']) {
            throw new RuntimeException('This event has reached full capacity. No vacant seat is available.');
        }

        // 3. Mark waitlist accepted
        $updateW = $pdo->prepare(
            "UPDATE waitlist SET status = 'accepted', response_at = NOW() WHERE waitlist_id = ?"
        );
        $updateW->execute([$waitlistId]);

        // 4. Create or activate registration
        $regStmt = $pdo->prepare(
            "SELECT registration_id FROM registrations WHERE event_id = ? AND user_id = ? FOR UPDATE"
        );
        $regStmt->execute([$eventId, $userId]);
        $existingReg = $regStmt->fetch(PDO::FETCH_ASSOC);

        $regId = null;
        if ($existingReg) {
            $regId = (int) $existingReg['registration_id'];
            $updateReg = $pdo->prepare(
                "UPDATE registrations SET status = 'registered', registered_at = NOW() WHERE registration_id = ?"
            );
            $updateReg->execute([$regId]);
        } else {
            $insertReg = $pdo->prepare(
                "INSERT INTO registrations (event_id, user_id, status, registered_at) VALUES (?, ?, 'registered', NOW())"
            );
            $insertReg->execute([$eventId, $userId]);
            $regId = (int) $pdo->lastInsertId();
        }

        // 5. Issue Phase 1 QR Ticket
        $ticket = TicketHelper::issueTicketForRegistration(
            $pdo,
            $regId,
            $eventId,
            $userId,
            $offer['end_time'] ?? null
        );

        // 6. Send in-app notification
        NotificationHelper::createNotification(
            $pdo,
            $userId,
            "Seat Confirmed! 🎉 {$offer['event_title']}",
            "Your registration has been confirmed and your QR ticket is ready!",
            'registration_confirmed',
            $eventId
        );

        return [
            'waitlist_id' => $waitlistId,
            'event_id' => $eventId,
            'event_title' => $offer['event_title'],
            'registration_id' => $regId,
            'ticket' => $ticket
        ];
    }

    /**
     * Declines a seat offer and immediately offers the seat to the next waiting student.
     */
    public static function declineOffer(PDO $pdo, int $waitlistId, int $userId): array
    {
        $wStmt = $pdo->prepare(
            "SELECT w.waitlist_id, w.event_id, w.user_id, w.status, e.title AS event_title
             FROM waitlist w
             JOIN events e ON w.event_id = e.event_id
             WHERE w.waitlist_id = ? AND w.user_id = ?
             FOR UPDATE"
        );
        $wStmt->execute([$waitlistId, $userId]);
        $offer = $wStmt->fetch(PDO::FETCH_ASSOC);

        if (!$offer) {
            throw new RuntimeException('Waitlist offer record not found.');
        }

        if ($offer['status'] !== 'offered') {
            throw new RuntimeException("Cannot decline offer with status '{$offer['status']}'.");
        }

        // Mark declined
        $updateW = $pdo->prepare(
            "UPDATE waitlist SET status = 'declined', response_at = NOW() WHERE waitlist_id = ?"
        );
        $updateW->execute([$waitlistId]);

        $eventId = (int) $offer['event_id'];

        // Offer seat to next student
        $nextOffer = self::offerSeatToNextStudent($pdo, $eventId);

        return [
            'waitlist_id' => $waitlistId,
            'event_id' => $eventId,
            'status' => 'declined',
            'next_offer' => $nextOffer
        ];
    }
}

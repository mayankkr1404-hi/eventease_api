<?php

class TicketHelper
{
    private static function getTicketConfig(): array
    {
        $configFile = __DIR__ . '/../config/ticket.php';
        if (!file_exists($configFile)) {
            throw new RuntimeException('Dedicated ticket configuration (config/ticket.php) is missing. Refusing fallback to JWT secret.');
        }

        $config = require $configFile;
        if (!is_array($config) || empty($config['secret']) || strlen(trim($config['secret'])) < 32) {
            throw new RuntimeException('EVENT_TICKET_SECRET is not configured or too short (minimum 32 characters). Refusing fallback to JWT secret.');
        }

        return $config;
    }

    public static function getTicketSecret(): string
    {
        $config = self::getTicketConfig();
        return (string) $config['secret'];
    }

    public static function generateManualCode(): string
    {
        $config = self::getTicketConfig();
        $prefix = $config['manual_code_prefix'] ?? 'EE';

        // Unambiguous characters excluding 0, O, 1, I, L
        $chars = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
        $code = '';
        $bytes = random_bytes(6);
        for ($i = 0; $i < 6; $i++) {
            $code .= $chars[ord($bytes[$i]) % strlen($chars)];
        }

        return $prefix . '-' . $code;
    }

    public static function generateTicketNumber(): string
    {
        $year = date('Y');
        $bytes = strtoupper(bin2hex(random_bytes(4)));
        return "TKT-{$year}-{$bytes}";
    }

    public static function buildQrToken(string $ticketNumber, int $registrationId, int $eventId, int $userId, string $nonce, string $secret): string
    {
        $payload = [
            'num' => $ticketNumber,
            'reg' => $registrationId,
            'evt' => $eventId,
            'uid' => $userId,
            'nonce' => $nonce,
            'iat' => time(),
        ];

        $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES);
        $signature = hash_hmac('sha256', $payloadJson, $secret);

        $tokenData = [
            'p' => $payload,
            's' => $signature,
        ];

        return base64_encode(json_encode($tokenData, JSON_UNESCAPED_SLASHES));
    }

    public static function decodeAndVerifyQrToken(string $tokenString): ?array
    {
        $secret = self::getTicketSecret();

        $rawJson = base64_decode($tokenString, true);
        if ($rawJson === false) {
            return null;
        }

        $tokenData = json_decode($rawJson, true);
        if (!is_array($tokenData) || empty($tokenData['p']) || empty($tokenData['s'])) {
            return null;
        }

        $payload = $tokenData['p'];
        $signature = $tokenData['s'];

        $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES);
        $expectedSignature = hash_hmac('sha256', $payloadJson, $secret);

        if (hash_equals($expectedSignature, $signature)) {
            return $payload;
        }

        // Rotation grace period fallback to previous ticket secret
        $prevSecret = env('EVENT_TICKET_SECRET_PREV');
        if (!empty($prevSecret) && strlen(trim($prevSecret)) >= 32) {
            $prevExpected = hash_hmac('sha256', $payloadJson, $prevSecret);
            if (hash_equals($prevExpected, $signature)) {
                return $payload;
            }
        }

        return null;
    }

    public static function computeTicketHash(string $tokenString): string
    {
        return hash('sha256', $tokenString);
    }

    public static function issueTicketForRegistration(PDO $pdo, int $registrationId, int $eventId, int $userId, ?string $eventEndTime = null): array
    {
        $secret = self::getTicketSecret();

        // Check if an active ticket already exists for this registration
        $existingStmt = $pdo->prepare(
            "SELECT ticket_id, registration_id, event_id, user_id, ticket_number, ticket_code, ticket_hash, qr_token, status, expires_at
             FROM event_tickets
             WHERE registration_id = ? AND status = 'active'
             LIMIT 1"
        );
        $existingStmt->execute([$registrationId]);
        $existingTicket = $existingStmt->fetch(PDO::FETCH_ASSOC);

        if ($existingTicket) {
            // Stable retrieval: If persistent qr_token already exists, return it without mutating database
            if (!empty($existingTicket['qr_token'])) {
                return [
                    'ticket_id' => (int) $existingTicket['ticket_id'],
                    'ticket_number' => $existingTicket['ticket_number'],
                    'ticket_code' => $existingTicket['ticket_code'],
                    'status' => $existingTicket['status'],
                    'expires_at' => $existingTicket['expires_at'],
                    'qr_token' => $existingTicket['qr_token'],
                ];
            }

            // Legacy row fallback: generate once and persist
            $nonce = bin2hex(random_bytes(16));
            $qrToken = self::buildQrToken($existingTicket['ticket_number'], $registrationId, $eventId, $userId, $nonce, $secret);
            $newHash = self::computeTicketHash($qrToken);

            $updateStmt = $pdo->prepare("UPDATE event_tickets SET ticket_hash = ?, qr_token = ? WHERE ticket_id = ?");
            $updateStmt->execute([$newHash, $qrToken, $existingTicket['ticket_id']]);

            return [
                'ticket_id' => (int) $existingTicket['ticket_id'],
                'ticket_number' => $existingTicket['ticket_number'],
                'ticket_code' => $existingTicket['ticket_code'],
                'status' => $existingTicket['status'],
                'expires_at' => $existingTicket['expires_at'],
                'qr_token' => $qrToken,
            ];
        }

        // Generate new ticket credentials
        $ticketNumber = self::generateTicketNumber();
        $ticketCode = self::generateManualCode();
        $nonce = bin2hex(random_bytes(16));

        $qrToken = self::buildQrToken($ticketNumber, $registrationId, $eventId, $userId, $nonce, $secret);
        $ticketHash = self::computeTicketHash($qrToken);

        // Expiry is 24 hours after event end_time, or 7 days from now if not specified
        if ($eventEndTime) {
            $expiresAt = date('Y-m-d H:i:s', strtotime($eventEndTime) + 86400);
        } else {
            $expiresAt = date('Y-m-d H:i:s', time() + (7 * 86400));
        }

        $insertStmt = $pdo->prepare(
            "INSERT INTO event_tickets
             (registration_id, event_id, user_id, ticket_number, ticket_hash, qr_token, ticket_code, status, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'active', ?)"
        );

        $insertStmt->execute([
            $registrationId,
            $eventId,
            $userId,
            $ticketNumber,
            $ticketHash,
            $qrToken,
            $ticketCode,
            $expiresAt,
        ]);

        $ticketId = (int) $pdo->lastInsertId();

        return [
            'ticket_id' => $ticketId,
            'ticket_number' => $ticketNumber,
            'ticket_code' => $ticketCode,
            'status' => 'active',
            'expires_at' => $expiresAt,
            'qr_token' => $qrToken,
        ];
    }

    public static function reissueTicket(PDO $pdo, int $ticketId, int $userId): array
    {
        $secret = self::getTicketSecret();

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "SELECT ticket_id, registration_id, event_id, user_id, ticket_number, ticket_code, status, expires_at
                 FROM event_tickets
                 WHERE ticket_id = ? AND user_id = ?
                 FOR UPDATE"
            );
            $stmt->execute([$ticketId, $userId]);
            $ticket = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$ticket || $ticket['status'] !== 'active') {
                $pdo->rollBack();
                throw new RuntimeException('Only active tickets can be reissued.');
            }

            // Explicit reissue: generate fresh nonce and token, invalidating prior token
            $nonce = bin2hex(random_bytes(16));
            $newQrToken = self::buildQrToken(
                $ticket['ticket_number'],
                (int) $ticket['registration_id'],
                (int) $ticket['event_id'],
                (int) $ticket['user_id'],
                $nonce,
                $secret
            );
            $newHash = self::computeTicketHash($newQrToken);

            $updateStmt = $pdo->prepare(
                "UPDATE event_tickets
                 SET ticket_hash = ?, qr_token = ?
                 WHERE ticket_id = ?"
            );
            $updateStmt->execute([$newHash, $newQrToken, $ticketId]);

            $pdo->commit();

            return [
                'ticket_id' => (int) $ticket['ticket_id'],
                'ticket_number' => $ticket['ticket_number'],
                'ticket_code' => $ticket['ticket_code'],
                'status' => 'active',
                'expires_at' => $ticket['expires_at'],
                'qr_token' => $newQrToken,
            ];
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function revokeTicketForRegistration(PDO $pdo, int $registrationId, string $reason = 'cancelled_by_user'): int
    {
        $stmt = $pdo->prepare(
            "UPDATE event_tickets
             SET status = 'revoked',
                 revoked_at = NOW(),
                 revoked_reason = ?
             WHERE registration_id = ? AND status IN ('active', 'checked_in')"
        );
        $stmt->execute([$reason, $registrationId]);
        return $stmt->rowCount();
    }
}

<?php

/**
 * Migration 002: Re-hash Existing Active Tickets
 * 
 * Safely updates active tickets with fresh cryptographic nonces and hashes
 * signed with the newly rotated EVENT_TICKET_SECRET.
 * Preserves ticket_number and ticket_code so user identifiers remain stable.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../utils/ticket_helper.php';

echo "=== EventEase Migration 002: Re-hash Active Tickets ===\n";

try {
    $secret = TicketHelper::getTicketSecret();
    echo "Using rotated EVENT_TICKET_SECRET (length: " . strlen($secret) . " chars)\n";

    $stmt = $pdo->query(
        "SELECT ticket_id, registration_id, event_id, user_id, ticket_number, ticket_code, status
         FROM event_tickets
         WHERE status = 'active'"
    );
    $activeTickets = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo "Found " . count($activeTickets) . " active ticket(s) to re-hash.\n";

    $updateStmt = $pdo->prepare(
        "UPDATE event_tickets
         SET ticket_hash = ?
         WHERE ticket_id = ?"
    );

    $updatedCount = 0;
    foreach ($activeTickets as $t) {
        $nonce = bin2hex(random_bytes(16));
        $qrToken = TicketHelper::buildQrToken(
            $t['ticket_number'],
            (int) $t['registration_id'],
            (int) $t['event_id'],
            (int) $t['user_id'],
            $nonce,
            $secret
        );
        $newHash = TicketHelper::computeTicketHash($qrToken);

        $updateStmt->execute([$newHash, $t['ticket_id']]);
        $updatedCount++;
        echo " - Re-hashed Ticket #{$t['ticket_id']} (Number: {$t['ticket_number']}, Code: {$t['ticket_code']})\n";
    }

    echo "Migration completed successfully: {$updatedCount} ticket(s) updated.\n";

} catch (Exception $e) {
    echo "Migration failed: " . $e->getMessage() . "\n";
    exit(1);
}

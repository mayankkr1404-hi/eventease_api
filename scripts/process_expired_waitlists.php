<?php

/**
 * EventEase Standalone Waitlist Worker (CLI / Scheduled Task)
 * 
 * Automatically detects and processes expired waitlist seat offers,
 * cascading available seats to the next eligible waiting students
 * without requiring any user to open the frontend.
 * 
 * Run via CLI: php scripts/process_expired_waitlists.php
 * Or schedule via Windows Task Scheduler.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("This worker can only be executed via the command line interface.\n");
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../utils/waitlist_helper.php';

$timestamp = date('Y-m-d H:i:s');
echo "[$timestamp] Starting EventEase Waitlist Expiration Worker...\n";

try {
    $pdo->beginTransaction();

    $processed = WaitlistHelper::processExpiredOffers($pdo);

    $pdo->commit();

    $count = count($processed);
    echo "[$timestamp] Worker completed successfully. Expired offers processed: $count\n";

    if ($count > 0) {
        foreach ($processed as $p) {
            echo " - Expired Waitlist #{$p['expired_waitlist_id']} (User #{$p['user_id']}, Event #{$p['event_id']})\n";
            if (!empty($p['cascaded_offer'])) {
                echo "   -> Cascaded offer to User #{$p['cascaded_offer']['user_id']} (Expires: {$p['cascaded_offer']['expires_at']})\n";
            }
        }
    }

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo "[$timestamp] Worker error: " . $e->getMessage() . "\n";
    exit(1);
}

<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/xp_helper.php';
require_once __DIR__ . '/notification_helper.php';

/**
 * EventEase Campus Treasure Hunt Helper
 */
class TreasureHuntHelper
{
    /**
     * Server-side secret pepper for HMAC-SHA256 answer hashing
     */
    private static function getPepper(): string
    {
        return env('TREASURE_HUNT_PEPPER', defined('JWT_SECRET') ? JWT_SECRET : 'EventEase_Treasure_Hunt_Pepper_2026');
    }

    /**
     * Compute normalized HMAC-SHA256 hash of an answer for safe storage and verification
     */
    public static function hashAnswer(string $answer): string
    {
        return hash_hmac('sha256', strtolower(trim($answer)), self::getPepper());
    }

    /**
     * Timing-safe answer verification supporting both HMAC-SHA256 and legacy plain SHA-256
     */
    public static function verifyAnswer(string $submitted, string $storedHash): bool
    {
        $norm = strtolower(trim($submitted));
        // Primary: HMAC-SHA256 with server pepper
        $hmac = hash_hmac('sha256', $norm, self::getPepper());
        if (hash_equals($storedHash, $hmac)) {
            return true;
        }
        // Backward compatibility: Legacy plain SHA-256 for historical clues
        $plain = hash('sha256', $norm);
        if (hash_equals($storedHash, $plain)) {
            return true;
        }
        return false;
    }

    // =========================================================================
    // ORGANIZER WORKFLOWS
    // =========================================================================

    /**
     * Create a new treasure hunt
     */
    public static function createHunt(PDO $pdo, int $organizerId, string $organizerRole, array $data): array
    {
        $role = strtolower($organizerRole);
        if ($role !== 'organizer' && $role !== 'admin') {
            throw new RuntimeException("Access denied: Only organizers can create treasure hunts.", 403);
        }

        $title = trim((string)($data['hunt_title'] ?? $data['title'] ?? ''));
        $description = trim((string)($data['description'] ?? ''));
        $instructions = trim((string)($data['instructions'] ?? ''));
        $startTime = trim((string)($data['start_time'] ?? ''));
        $endTime = trim((string)($data['end_time'] ?? ''));
        $eventId = filter_var($data['event_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
        $maxParticipants = filter_var($data['max_participants'] ?? 100, FILTER_VALIDATE_INT) ?: 100;
        $completionXp = filter_var($data['completion_xp'] ?? 50, FILTER_VALIDATE_INT) ?: 50;
        $status = strtolower(trim((string)($data['hunt_status'] ?? 'draft')));

        if (strlen($title) < 3 || strlen($title) > 150) {
            throw new RuntimeException("Hunt title must be between 3 and 150 characters.", 400);
        }
        if (empty($startTime) || empty($endTime)) {
            throw new RuntimeException("Start time and end time are required.", 400);
        }
        if (strtotime($endTime) <= strtotime($startTime)) {
            throw new RuntimeException("End time must be later than start time.", 400);
        }
        if ($maxParticipants < 1 || $maxParticipants > 5000) {
            throw new RuntimeException("Maximum participants must be between 1 and 5000.", 400);
        }
        if ($completionXp < 0 || $completionXp > 1000) {
            throw new RuntimeException("Completion XP reward must be between 0 and 1000.", 400);
        }

        // Event ownership check if associated with an event
        if ($eventId) {
            $evStmt = $pdo->prepare("SELECT organizer_id FROM events WHERE event_id = ?");
            $evStmt->execute([$eventId]);
            $eventOwner = $evStmt->fetchColumn();
            if ($eventOwner === false) {
                throw new RuntimeException("Associated event #$eventId not found.", 404);
            }
            if ($role !== 'admin' && (int)$eventOwner !== $organizerId) {
                throw new RuntimeException("You can only associate hunts with events you organize.", 403);
            }
        }

        $allowedStatuses = ['draft', 'published', 'active', 'paused', 'completed', 'cancelled'];
        if (!in_array($status, $allowedStatuses, true)) {
            $status = 'draft';
        }

        $stmt = $pdo->prepare("
            INSERT INTO treasure_hunts (
                event_id, organizer_id, hunt_title, description, instructions,
                start_time, end_time, max_participants, total_xp, completion_xp,
                hunt_status, created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
        ");
        $stmt->execute([
            $eventId,
            $organizerId,
            $title,
            $description,
            $instructions,
            $startTime,
            $endTime,
            $maxParticipants,
            $completionXp, // total_xp initial = completion_xp (clues will add to it)
            $completionXp,
            $status,
        ]);
        $huntId = (int)$pdo->lastInsertId();

        return self::getOrganizerHuntDetails($pdo, $huntId, $organizerId, $organizerRole);
    }

    /**
     * Update an existing treasure hunt
     */
    public static function updateHunt(PDO $pdo, int $huntId, int $organizerId, string $organizerRole, array $data): array
    {
        $hunt = self::verifyHuntOwnership($pdo, $huntId, $organizerId, $organizerRole);

        $title = isset($data['hunt_title']) ? trim((string)$data['hunt_title']) : (isset($data['title']) ? trim((string)$data['title']) : $hunt['hunt_title']);
        $description = isset($data['description']) ? trim((string)$data['description']) : $hunt['description'];
        $instructions = isset($data['instructions']) ? trim((string)$data['instructions']) : $hunt['instructions'];
        $startTime = isset($data['start_time']) ? trim((string)$data['start_time']) : $hunt['start_time'];
        $endTime = isset($data['end_time']) ? trim((string)$data['end_time']) : $hunt['end_time'];
        $maxParticipants = isset($data['max_participants']) ? (filter_var($data['max_participants'], FILTER_VALIDATE_INT) ?: $hunt['max_participants']) : $hunt['max_participants'];
        $completionXp = isset($data['completion_xp']) ? (filter_var($data['completion_xp'], FILTER_VALIDATE_INT) ?? $hunt['completion_xp']) : $hunt['completion_xp'];
        $eventId = array_key_exists('event_id', $data) ? (filter_var($data['event_id'], FILTER_VALIDATE_INT) ?: null) : $hunt['event_id'];

        if (strlen($title) < 3 || strlen($title) > 150) {
            throw new RuntimeException("Hunt title must be between 3 and 150 characters.", 400);
        }
        if (strtotime($endTime) <= strtotime($startTime)) {
            throw new RuntimeException("End time must be later than start time.", 400);
        }

        $stmt = $pdo->prepare("
            UPDATE treasure_hunts SET
                hunt_title = ?, description = ?, instructions = ?,
                start_time = ?, end_time = ?, max_participants = ?,
                completion_xp = ?, event_id = ?, updated_at = NOW()
            WHERE hunt_id = ?
        ");
        $stmt->execute([
            $title, $description, $instructions,
            $startTime, $endTime, $maxParticipants,
            $completionXp, $eventId, $huntId
        ]);

        self::recalculateHuntTotalXp($pdo, $huntId);

        return self::getOrganizerHuntDetails($pdo, $huntId, $organizerId, $organizerRole);
    }

    /**
     * Update hunt status (draft, published, active, paused, completed, cancelled)
     */
    public static function updateHuntStatus(PDO $pdo, int $huntId, int $organizerId, string $organizerRole, string $newStatus): array
    {
        $hunt = self::verifyHuntOwnership($pdo, $huntId, $organizerId, $organizerRole);
        $newStatus = strtolower(trim($newStatus));

        $allowed = ['draft', 'published', 'active', 'paused', 'completed', 'cancelled'];
        if (!in_array($newStatus, $allowed, true)) {
            throw new RuntimeException("Invalid hunt status: '$newStatus'.", 400);
        }

        // If publishing/activating, verify hunt has at least 1 clue
        if ($newStatus === 'published' || $newStatus === 'active') {
            $clueCnt = $pdo->prepare("SELECT COUNT(*) FROM treasure_hunt_clues WHERE hunt_id = ?");
            $clueCnt->execute([$huntId]);
            if ((int)$clueCnt->fetchColumn() === 0) {
                throw new RuntimeException("Cannot publish or activate a hunt with zero clues. Add at least one clue first.", 400);
            }
        }

        $stmt = $pdo->prepare("UPDATE treasure_hunts SET hunt_status = ?, updated_at = NOW() WHERE hunt_id = ?");
        $stmt->execute([$newStatus, $huntId]);

        return [
            'hunt_id' => $huntId,
            'hunt_status' => $newStatus,
            'message' => "Hunt status updated to '$newStatus'.",
        ];
    }

    /**
     * Add a clue to a hunt
     */
    public static function addClue(PDO $pdo, int $huntId, int $organizerId, string $organizerRole, array $data): array
    {
        self::verifyHuntOwnership($pdo, $huntId, $organizerId, $organizerRole);

        $title = trim((string)($data['clue_title'] ?? $data['title'] ?? ''));
        $description = trim((string)($data['clue_description'] ?? $data['description'] ?? ''));
        $locationName = trim((string)($data['location_name'] ?? ''));
        $locationInstructions = trim((string)($data['location_instructions'] ?? ''));
        $question = trim((string)($data['question'] ?? ''));
        $rawAnswer = trim((string)($data['answer'] ?? $data['correct_answer'] ?? ''));
        $answerType = strtolower(trim((string)($data['answer_type'] ?? 'text')));
        $options = isset($data['options']) && is_array($data['options']) ? json_encode(array_values($data['options'])) : null;
        $xpReward = filter_var($data['xp_reward'] ?? 15, FILTER_VALIDATE_INT) ?: 15;
        $isFinal = !empty($data['is_final_clue']) ? 1 : 0;

        if (strlen($title) < 2 || strlen($title) > 150) {
            throw new RuntimeException("Clue title must be between 2 and 150 characters.", 400);
        }
        if (empty($locationName)) {
            throw new RuntimeException("Location name is required.", 400);
        }
        if (empty($question)) {
            throw new RuntimeException("Question or riddle prompt is required.", 400);
        }
        if (empty($rawAnswer)) {
            throw new RuntimeException("Correct answer is required.", 400);
        }
        if (!in_array($answerType, ['text', 'numeric', 'multiple_choice'], true)) {
            $answerType = 'text';
        }
        if ($xpReward < 1 || $xpReward > 500) {
            throw new RuntimeException("XP reward must be between 1 and 500.", 400);
        }

        $answerHash = self::hashAnswer($rawAnswer);

        // Compute clue order
        $orderStmt = $pdo->prepare("SELECT COALESCE(MAX(clue_order), 0) + 1 FROM treasure_hunt_clues WHERE hunt_id = ?");
        $orderStmt->execute([$huntId]);
        $clueOrder = (int)$orderStmt->fetchColumn();

        $stmt = $pdo->prepare("
            INSERT INTO treasure_hunt_clues (
                hunt_id, clue_order, clue_title, clue_description,
                location_name, location_instructions, question,
                answer_hash, answer_type, options, xp_reward, is_final_clue,
                created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
        ");
        $stmt->execute([
            $huntId, $clueOrder, $title, $description,
            $locationName, $locationInstructions, $question,
            $answerHash, $answerType, $options, $xpReward, $isFinal
        ]);
        $clueId = (int)$pdo->lastInsertId();

        self::recalculateHuntTotalXp($pdo, $huntId);

        return [
            'clue_id' => $clueId,
            'hunt_id' => $huntId,
            'clue_order' => $clueOrder,
            'clue_title' => $title,
            'location_name' => $locationName,
            'xp_reward' => $xpReward,
            'is_final_clue' => (bool)$isFinal,
            'message' => 'Clue added successfully.',
        ];
    }

    /**
     * Update an existing clue
     */
    public static function updateClue(PDO $pdo, int $clueId, int $organizerId, string $organizerRole, array $data): array
    {
        $stmt = $pdo->prepare("
            SELECT c.*, h.organizer_id 
            FROM treasure_hunt_clues c
            JOIN treasure_hunts h ON c.hunt_id = h.hunt_id
            WHERE c.clue_id = ?
        ");
        $stmt->execute([$clueId]);
        $clue = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$clue) {
            throw new RuntimeException("Clue #$clueId not found.", 404);
        }
        if (strtolower($organizerRole) !== 'admin' && (int)$clue['organizer_id'] !== $organizerId) {
            throw new RuntimeException("Access denied: You do not own this clue's hunt.", 403);
        }

        $title = isset($data['clue_title']) ? trim((string)$data['clue_title']) : $clue['clue_title'];
        $description = isset($data['clue_description']) ? trim((string)$data['clue_description']) : $clue['clue_description'];
        $locationName = isset($data['location_name']) ? trim((string)$data['location_name']) : $clue['location_name'];
        $locationInstructions = isset($data['location_instructions']) ? trim((string)$data['location_instructions']) : $clue['location_instructions'];
        $question = isset($data['question']) ? trim((string)$data['question']) : $clue['question'];
        $answerType = isset($data['answer_type']) ? strtolower(trim((string)$data['answer_type'])) : $clue['answer_type'];
        $options = isset($data['options']) && is_array($data['options']) ? json_encode(array_values($data['options'])) : $clue['options'];
        $xpReward = isset($data['xp_reward']) ? (filter_var($data['xp_reward'], FILTER_VALIDATE_INT) ?: $clue['xp_reward']) : $clue['xp_reward'];
        $isFinal = array_key_exists('is_final_clue', $data) ? (!empty($data['is_final_clue']) ? 1 : 0) : (int)$clue['is_final_clue'];

        $answerHash = $clue['answer_hash'];
        if (!empty($data['answer']) || !empty($data['correct_answer'])) {
            $raw = trim((string)($data['answer'] ?? $data['correct_answer']));
            $answerHash = self::hashAnswer($raw);
        }

        $upStmt = $pdo->prepare("
            UPDATE treasure_hunt_clues SET
                clue_title = ?, clue_description = ?, location_name = ?,
                location_instructions = ?, question = ?, answer_hash = ?,
                answer_type = ?, options = ?, xp_reward = ?, is_final_clue = ?,
                updated_at = NOW()
            WHERE clue_id = ?
        ");
        $upStmt->execute([
            $title, $description, $locationName,
            $locationInstructions, $question, $answerHash,
            $answerType, $options, $xpReward, $isFinal, $clueId
        ]);

        self::recalculateHuntTotalXp($pdo, (int)$clue['hunt_id']);

        return [
            'clue_id' => $clueId,
            'hunt_id' => (int)$clue['hunt_id'],
            'clue_title' => $title,
            'location_name' => $locationName,
            'message' => 'Clue updated successfully.',
        ];
    }

    /**
     * Delete a clue and resequence remaining clues
     */
    public static function deleteClue(PDO $pdo, int $clueId, int $organizerId, string $organizerRole): array
    {
        $stmt = $pdo->prepare("
            SELECT c.*, h.organizer_id, h.hunt_status
            FROM treasure_hunt_clues c
            JOIN treasure_hunts h ON c.hunt_id = h.hunt_id
            WHERE c.clue_id = ?
        ");
        $stmt->execute([$clueId]);
        $clue = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$clue) {
            throw new RuntimeException("Clue #$clueId not found.", 404);
        }
        if (strtolower($organizerRole) !== 'admin' && (int)$clue['organizer_id'] !== $organizerId) {
            throw new RuntimeException("Access denied: You do not own this clue's hunt.", 403);
        }

        $huntId = (int)$clue['hunt_id'];

        // Prevent deletion if hunt has any registered participants (active or completed)
        $partCount = $pdo->prepare("SELECT COUNT(*) FROM treasure_hunt_participants WHERE hunt_id = ?");
        $partCount->execute([$huntId]);
        if ((int)$partCount->fetchColumn() > 0) {
            throw new RuntimeException("Cannot delete clues from a hunt that already has registered participants.", 400);
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare("DELETE FROM treasure_hunt_clues WHERE clue_id = ?")->execute([$clueId]);

            // Resequence remaining clues 1, 2, 3...
            $remStmt = $pdo->prepare("SELECT clue_id FROM treasure_hunt_clues WHERE hunt_id = ? ORDER BY clue_order ASC, clue_id ASC");
            $remStmt->execute([$huntId]);
            $remaining = $remStmt->fetchAll(PDO::FETCH_COLUMN);

            $order = 1;
            $upOrder = $pdo->prepare("UPDATE treasure_hunt_clues SET clue_order = ? WHERE clue_id = ?");
            foreach ($remaining as $rId) {
                $upOrder->execute([$order++, $rId]);
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        self::recalculateHuntTotalXp($pdo, $huntId);

        return [
            'clue_id' => $clueId,
            'hunt_id' => $huntId,
            'message' => 'Clue deleted and remaining clues resequenced successfully.',
        ];
    }

    /**
     * Retrieve all hunts managed by an organizer
     */
    public static function getOrganizerHunts(PDO $pdo, int $organizerId, string $organizerRole): array
    {
        $role = strtolower($organizerRole);
        $sql = "
            SELECT 
                h.*,
                e.title AS event_title,
                u.name AS organizer_name,
                (SELECT COUNT(*) FROM treasure_hunt_clues c WHERE c.hunt_id = h.hunt_id) AS total_clues,
                (SELECT COUNT(*) FROM treasure_hunt_participants p WHERE p.hunt_id = h.hunt_id) AS total_participants,
                (SELECT COUNT(*) FROM treasure_hunt_participants p WHERE p.hunt_id = h.hunt_id AND p.participant_status = 'completed') AS completed_participants
            FROM treasure_hunts h
            LEFT JOIN events e ON h.event_id = e.event_id
            JOIN users u ON h.organizer_id = u.user_id
        ";
        if ($role !== 'admin') {
            $sql .= " WHERE h.organizer_id = ?";
            $params = [$organizerId];
        } else {
            $params = [];
        }
        $sql .= " ORDER BY h.created_at DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $hunts = [];
        foreach ($rows as $r) {
            $hunts[] = self::formatHuntSummary($r);
        }

        return [
            'total_hunts' => count($hunts),
            'hunts' => $hunts,
        ];
    }

    /**
     * Full hunt configuration for organizers (includes clues with options, safe summary)
     */
    public static function getOrganizerHuntDetails(PDO $pdo, int $huntId, int $organizerId, string $organizerRole): array
    {
        $hunt = self::verifyHuntOwnership($pdo, $huntId, $organizerId, $organizerRole);

        // Fetch clues
        $clueStmt = $pdo->prepare("
            SELECT clue_id, clue_order, clue_title, clue_description,
                   location_name, location_instructions, question,
                   answer_type, options, xp_reward, is_final_clue, created_at
            FROM treasure_hunt_clues
            WHERE hunt_id = ?
            ORDER BY clue_order ASC
        ");
        $clueStmt->execute([$huntId]);
        $clues = $clueStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($clues as &$c) {
            $c['clue_id'] = (int)$c['clue_id'];
            $c['clue_order'] = (int)$c['clue_order'];
            $c['xp_reward'] = (int)$c['xp_reward'];
            $c['is_final_clue'] = (bool)$c['is_final_clue'];
            $c['options'] = !empty($c['options']) ? json_decode($c['options'], true) : [];
        }

        // Stats summary
        $statStmt = $pdo->prepare("
            SELECT 
                COUNT(*) AS total_participants,
                SUM(participant_status = 'active') AS active_participants,
                SUM(participant_status = 'completed') AS completed_participants,
                COALESCE(SUM(total_xp_earned), 0) AS total_xp_awarded
            FROM treasure_hunt_participants
            WHERE hunt_id = ?
        ");
        $statStmt->execute([$huntId]);
        $stats = $statStmt->fetch(PDO::FETCH_ASSOC);

        $result = self::formatHuntSummary($hunt);
        $result['clues'] = $clues;
        $result['statistics'] = [
            'total_participants' => (int)($stats['total_participants'] ?? 0),
            'active_participants' => (int)($stats['active_participants'] ?? 0),
            'completed_participants' => (int)($stats['completed_participants'] ?? 0),
            'total_xp_awarded' => (int)($stats['total_xp_awarded'] ?? 0),
        ];

        return $result;
    }

    /**
     * Organizer Hunt Statistics & Participant Monitoring
     */
    public static function getHuntStatistics(PDO $pdo, int $huntId, int $organizerId, string $organizerRole): array
    {
        $hunt = self::verifyHuntOwnership($pdo, $huntId, $organizerId, $organizerRole);

        // Clue statistics
        $clueStatsStmt = $pdo->prepare("
            SELECT 
                c.clue_id,
                c.clue_order,
                c.clue_title,
                c.location_name,
                c.xp_reward,
                COUNT(DISTINCT s.participant_id) AS total_attempts_participants,
                SUM(s.is_correct = 1) AS correct_solutions,
                AVG(s.attempt_number) AS avg_attempts_to_solve
            FROM treasure_hunt_clues c
            LEFT JOIN treasure_hunt_submissions s ON c.clue_id = s.clue_id
            WHERE c.hunt_id = ?
            GROUP BY c.clue_id, c.clue_order, c.clue_title, c.location_name, c.xp_reward
            ORDER BY c.clue_order ASC
        ");
        $clueStatsStmt->execute([$huntId]);
        $clueStats = $clueStatsStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($clueStats as &$cs) {
            $cs['clue_id'] = (int)$cs['clue_id'];
            $cs['clue_order'] = (int)$cs['clue_order'];
            $cs['xp_reward'] = (int)$cs['xp_reward'];
            $cs['total_attempts_participants'] = (int)$cs['total_attempts_participants'];
            $cs['correct_solutions'] = (int)($cs['correct_solutions'] ?? 0);
            $cs['avg_attempts_to_solve'] = round((float)($cs['avg_attempts_to_solve'] ?? 1.0), 1);
        }

        // Participants roster (privacy-safe: name, department, status, clue progress, XP)
        $partStmt = $pdo->prepare("
            SELECT 
                p.participant_id,
                p.user_id,
                u.name AS student_name,
                u.department AS student_department,
                p.current_clue_order,
                p.participant_status,
                p.started_at,
                p.completed_at,
                p.total_xp_earned,
                TIMESTAMPDIFF(MINUTE, p.started_at, COALESCE(p.completed_at, NOW())) AS duration_minutes
            FROM treasure_hunt_participants p
            JOIN users u ON p.user_id = u.user_id
            WHERE p.hunt_id = ?
            ORDER BY (p.participant_status = 'completed') DESC, p.total_xp_earned DESC, p.started_at ASC
        ");
        $partStmt->execute([$huntId]);
        $participants = $partStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($participants as &$p) {
            $p['participant_id'] = (int)$p['participant_id'];
            $p['user_id'] = (int)$p['user_id'];
            $p['current_clue_order'] = (int)$p['current_clue_order'];
            $p['total_xp_earned'] = (int)$p['total_xp_earned'];
            $p['duration_minutes'] = (int)($p['duration_minutes'] ?? 0);
        }

        $totalP = count($participants);
        $completedP = count(array_filter($participants, fn($p) => $p['participant_status'] === 'completed'));
        $activeP = count(array_filter($participants, fn($p) => $p['participant_status'] === 'active'));

        return [
            'hunt_id' => $huntId,
            'hunt_title' => $hunt['hunt_title'],
            'hunt_status' => $hunt['hunt_status'],
            'total_participants' => $totalP,
            'completed_participants' => $completedP,
            'active_participants' => $activeP,
            'total_clues' => count($clueStats),
            'clue_statistics' => $clueStats,
            'participants' => $participants,
        ];
    }

    // =========================================================================
    // STUDENT WORKFLOWS
    // =========================================================================

    /**
     * Discover published & active treasure hunts for students
     */
    public static function discoverHunts(
        PDO $pdo,
        ?string $statusFilter = null,
        ?int $eventId = null,
        ?string $search = null,
        int $limit = 30
    ): array {
        $sql = "
            SELECT 
                h.*,
                e.title AS event_title,
                u.name AS organizer_name,
                (SELECT COUNT(*) FROM treasure_hunt_clues c WHERE c.hunt_id = h.hunt_id) AS total_clues,
                (SELECT COUNT(*) FROM treasure_hunt_participants p WHERE p.hunt_id = h.hunt_id) AS current_participants
            FROM treasure_hunts h
            LEFT JOIN events e ON h.event_id = e.event_id
            JOIN users u ON h.organizer_id = u.user_id
            WHERE h.hunt_status IN ('published', 'active', 'completed')
        ";

        $params = [];
        if (!empty($statusFilter)) {
            $sql .= " AND h.hunt_status = ?";
            $params[] = strtolower(trim($statusFilter));
        }
        if ($eventId && $eventId > 0) {
            $sql .= " AND h.event_id = ?";
            $params[] = $eventId;
        }
        if (!empty($search)) {
            $sql .= " AND (h.hunt_title LIKE ? OR h.description LIKE ? OR e.title LIKE ?)";
            $searchTerm = '%' . trim($search) . '%';
            $params[] = $searchTerm;
            $params[] = $searchTerm;
            $params[] = $searchTerm;
        }

        $sql .= " ORDER BY (h.hunt_status = 'active') DESC, (h.hunt_status = 'published') DESC, h.start_time ASC LIMIT ?";
        $params[] = $limit;

        $stmt = $pdo->prepare($sql);
        foreach ($params as $idx => $val) {
            $type = is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR;
            $stmt->bindValue($idx + 1, $val, $type);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $hunts = [];
        foreach ($rows as $r) {
            $hunts[] = self::formatHuntSummary($r);
        }

        return [
            'total_hunts' => count($hunts),
            'hunts' => $hunts,
        ];
    }

    /**
     * Public details of a hunt with student participation status
     */
    public static function getHuntDetails(PDO $pdo, int $huntId, ?int $userId = null): array
    {
        $stmt = $pdo->prepare("
            SELECT 
                h.*,
                e.title AS event_title,
                u.name AS organizer_name,
                (SELECT COUNT(*) FROM treasure_hunt_clues c WHERE c.hunt_id = h.hunt_id) AS total_clues,
                (SELECT COUNT(*) FROM treasure_hunt_participants p WHERE p.hunt_id = h.hunt_id) AS current_participants
            FROM treasure_hunts h
            LEFT JOIN events e ON h.event_id = e.event_id
            JOIN users u ON h.organizer_id = u.user_id
            WHERE h.hunt_id = ?
        ");
        $stmt->execute([$huntId]);
        $hunt = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$hunt) {
            throw new RuntimeException("Treasure Hunt #$huntId not found.", 404);
        }

        $res = self::formatHuntSummary($hunt);
        $res['instructions'] = $hunt['instructions'] ?? '';

        // Check student's participation
        if ($userId) {
            $pStmt = $pdo->prepare("
                SELECT participant_id, current_clue_order, participant_status, started_at, completed_at, total_xp_earned
                FROM treasure_hunt_participants
                WHERE hunt_id = ? AND user_id = ?
            ");
            $pStmt->execute([$huntId, $userId]);
            $part = $pStmt->fetch(PDO::FETCH_ASSOC);

            if ($part) {
                $res['is_participating'] = true;
                $res['participant'] = [
                    'participant_id' => (int)$part['participant_id'],
                    'current_clue_order' => (int)$part['current_clue_order'],
                    'participant_status' => $part['participant_status'],
                    'started_at' => $part['started_at'],
                    'completed_at' => $part['completed_at'],
                    'total_xp_earned' => (int)$part['total_xp_earned'],
                ];
            } else {
                $res['is_participating'] = false;
                $res['participant'] = null;
            }
        }

        return $res;
    }

    /**
     * Student starts a treasure hunt
     */
    public static function startHunt(PDO $pdo, int $huntId, int $userId): array
    {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT * FROM treasure_hunts WHERE hunt_id = ? FOR UPDATE");
            $stmt->execute([$huntId]);
            $hunt = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$hunt) {
                throw new RuntimeException("Treasure Hunt #$huntId not found.", 404);
            }

            if (!in_array($hunt['hunt_status'], ['published', 'active'], true)) {
                throw new RuntimeException("This treasure hunt is currently not open for participation (Status: {$hunt['hunt_status']}).", 400);
            }

            if (strtotime($hunt['end_time']) < time()) {
                throw new RuntimeException("This treasure hunt has already ended.", 400);
            }

            // Check duplicate participation
            $dupStmt = $pdo->prepare("SELECT participant_id FROM treasure_hunt_participants WHERE hunt_id = ? AND user_id = ? FOR UPDATE");
            $dupStmt->execute([$huntId, $userId]);
            if ($dupStmt->fetch()) {
                throw new RuntimeException("You have already started this treasure hunt.", 409);
            }

            // Check capacity limit
            $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM treasure_hunt_participants WHERE hunt_id = ? FOR UPDATE");
            $cntStmt->execute([$huntId]);
            $curParticipants = (int)$cntStmt->fetchColumn();
            if ($curParticipants >= (int)$hunt['max_participants']) {
                throw new RuntimeException("Maximum participant capacity ({$hunt['max_participants']}) has been reached.", 400);
            }

            // Auto-transition to active if published and start_time reached
            if ($hunt['hunt_status'] === 'published' && strtotime($hunt['start_time']) <= time()) {
                $pdo->prepare("UPDATE treasure_hunts SET hunt_status = 'active' WHERE hunt_id = ?")->execute([$huntId]);
            }

            $insStmt = $pdo->prepare("
                INSERT INTO treasure_hunt_participants (hunt_id, user_id, current_clue_order, participant_status, started_at, total_xp_earned, created_at, updated_at)
                VALUES (?, ?, 1, 'active', NOW(), 0, NOW(), NOW())
            ");
            $insStmt->execute([$huntId, $userId]);
            $participantId = (int)$pdo->lastInsertId();

            $pdo->commit();

            // Return first clue
            $firstClue = self::getCurrentClue($pdo, $huntId, $userId);

            return [
                'participant_id' => $participantId,
                'hunt_id' => $huntId,
                'hunt_title' => $hunt['hunt_title'],
                'started_at' => date('Y-m-d H:i:s'),
                'current_clue' => $firstClue,
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Get the student's currently unlocked clue (strictly sanitized, no answer leaks)
     */
    public static function getCurrentClue(PDO $pdo, int $huntId, int $userId): array
    {
        $partStmt = $pdo->prepare("
            SELECT p.*, h.hunt_title, h.hunt_status, h.end_time,
                   (SELECT COUNT(*) FROM treasure_hunt_clues c WHERE c.hunt_id = p.hunt_id) AS total_clues
            FROM treasure_hunt_participants p
            JOIN treasure_hunts h ON p.hunt_id = h.hunt_id
            WHERE p.hunt_id = ? AND p.user_id = ?
        ");
        $partStmt->execute([$huntId, $userId]);
        $part = $partStmt->fetch(PDO::FETCH_ASSOC);

        if (!$part) {
            throw new RuntimeException("You have not started this treasure hunt.", 404);
        }

        if ($part['participant_status'] === 'completed') {
            return [
                'hunt_completed' => true,
                'message' => 'Congratulations! You have completed all clues in this treasure hunt.',
                'total_xp_earned' => (int)$part['total_xp_earned'],
                'completed_at' => $part['completed_at'],
            ];
        }

        $order = (int)$part['current_clue_order'];
        $clueStmt = $pdo->prepare("
            SELECT clue_id, hunt_id, clue_order, clue_title, clue_description,
                   location_name, location_instructions, question,
                   answer_type, options, xp_reward, is_final_clue
            FROM treasure_hunt_clues
            WHERE hunt_id = ? AND clue_order = ?
        ");
        $clueStmt->execute([$huntId, $order]);
        $clue = $clueStmt->fetch(PDO::FETCH_ASSOC);

        if (!$clue) {
            throw new RuntimeException("Clue #$order could not be loaded for hunt #$huntId.", 404);
        }

        return [
            'hunt_completed' => false,
            'hunt_id' => $huntId,
            'hunt_title' => $part['hunt_title'],
            'hunt_status' => $part['hunt_status'],
            'clue_id' => (int)$clue['clue_id'],
            'clue_order' => (int)$clue['clue_order'],
            'total_clues' => (int)$part['total_clues'],
            'clue_title' => $clue['clue_title'],
            'clue_description' => $clue['clue_description'] ?? '',
            'location_name' => $clue['location_name'],
            'location_instructions' => $clue['location_instructions'] ?? '',
            'question' => $clue['question'],
            'answer_type' => $clue['answer_type'],
            'options' => !empty($clue['options']) ? json_decode($clue['options'], true) : [],
            'xp_reward' => (int)$clue['xp_reward'],
            'is_final_clue' => (bool)$clue['is_final_clue'],
        ];
    }

    /**
     * Submit an answer for the current clue
     */
    public static function submitAnswer(
        PDO $pdo,
        int $huntId,
        int $userId,
        int $clueId,
        string $submittedAnswer
    ): array {
        $submittedAnswer = trim($submittedAnswer);
        if (empty($submittedAnswer)) {
            throw new RuntimeException("Please enter or select an answer.", 400);
        }

        $pdo->beginTransaction();
        try {
            // Check participant
            $pStmt = $pdo->prepare("
                SELECT p.*, h.hunt_title, h.hunt_status, h.end_time, h.completion_xp, h.event_id,
                       (SELECT COUNT(*) FROM treasure_hunt_clues c WHERE c.hunt_id = p.hunt_id) AS total_clues
                FROM treasure_hunt_participants p
                JOIN treasure_hunts h ON p.hunt_id = h.hunt_id
                WHERE p.hunt_id = ? AND p.user_id = ? FOR UPDATE
            ");
            $pStmt->execute([$huntId, $userId]);
            $part = $pStmt->fetch(PDO::FETCH_ASSOC);

            if (!$part) {
                throw new RuntimeException("You are not registered as a participant in this hunt.", 404);
            }
            if ($part['participant_status'] === 'completed') {
                throw new RuntimeException("You have already completed this treasure hunt.", 400);
            }
            if ($part['hunt_status'] === 'paused') {
                throw new RuntimeException("This treasure hunt is currently paused by the organizer.", 400);
            }
            if ($part['hunt_status'] === 'cancelled') {
                throw new RuntimeException("This treasure hunt has been cancelled.", 400);
            }
            if (strtotime($part['end_time']) < time()) {
                throw new RuntimeException("This treasure hunt has ended.", 400);
            }

            // Verify clue matches participant's current progress
            $cStmt = $pdo->prepare("SELECT * FROM treasure_hunt_clues WHERE clue_id = ? AND hunt_id = ? FOR UPDATE");
            $cStmt->execute([$clueId, $huntId]);
            $clue = $cStmt->fetch(PDO::FETCH_ASSOC);

            if (!$clue) {
                throw new RuntimeException("Clue #$clueId not found in this hunt.", 404);
            }
            if ((int)$clue['clue_order'] !== (int)$part['current_clue_order']) {
                throw new RuntimeException("You cannot submit an answer for Clue #{$clue['clue_order']} while at Clue #{$part['current_clue_order']}.", 400);
            }

            $participantId = (int)$part['participant_id'];

            // Attempt count
            $attStmt = $pdo->prepare("SELECT COUNT(*) FROM treasure_hunt_submissions WHERE participant_id = ? AND clue_id = ?");
            $attStmt->execute([$participantId, $clueId]);
            $attemptNumber = (int)$attStmt->fetchColumn() + 1;

            // Check answer using constant-time verification with HMAC pepper & legacy fallback
            $isCorrect = self::verifyAnswer($submittedAnswer, $clue['answer_hash']) ? 1 : 0;

            // Record submission
            $subStmt = $pdo->prepare("
                INSERT INTO treasure_hunt_submissions (participant_id, clue_id, submitted_answer, is_correct, attempt_number, submitted_at)
                VALUES (?, ?, ?, ?, ?, NOW())
            ");
            $subStmt->execute([$participantId, $clueId, $submittedAnswer, $isCorrect, $attemptNumber]);

            if (!$isCorrect) {
                $pdo->commit();
                return [
                    'is_correct' => false,
                    'clue_solved' => false,
                    'hunt_completed' => false,
                    'attempt_number' => $attemptNumber,
                    'message' => 'Incorrect answer! Check the riddle and location carefully, then try again.',
                ];
            }

            // Correct! Award clue XP idempotently
            $clueXp = (int)$clue['xp_reward'];
            $clueKey = "hunt_{$huntId}_clue_{$clueId}_user_{$userId}";
            XpHelper::awardXp(
                $pdo,
                $userId,
                'treasure_hunt_clue',
                $clueXp,
                $clueKey,
                "Solved Clue #{$clue['clue_order']} ({$clue['clue_title']}) in {$part['hunt_title']}",
                $part['event_id'] ? (int)$part['event_id'] : null
            );

            $currentOrder = (int)$part['current_clue_order'];
            $totalClues = (int)$part['total_clues'];
            $isFinalClue = ($clue['is_final_clue'] == 1 || $currentOrder >= $totalClues);

            if ($isFinalClue) {
                // Hunt Completed! Award completion bonus XP
                $completionXp = (int)$part['completion_xp'];
                $compKey = "hunt_{$huntId}_completion_user_{$userId}";
                XpHelper::awardXp(
                    $pdo,
                    $userId,
                    'treasure_hunt_completion',
                    $completionXp,
                    $compKey,
                    "Completed Campus Treasure Hunt: {$part['hunt_title']}",
                    $part['event_id'] ? (int)$part['event_id'] : null
                );

                $newTotalEarned = (int)$part['total_xp_earned'] + $clueXp + $completionXp;

                $upStmt = $pdo->prepare("
                    UPDATE treasure_hunt_participants SET
                        participant_status = 'completed',
                        completed_at = NOW(),
                        total_xp_earned = ?,
                        updated_at = NOW()
                    WHERE participant_id = ?
                ");
                $upStmt->execute([$newTotalEarned, $participantId]);

                // Student Notification
                NotificationHelper::createNotification(
                    $pdo,
                    $userId,
                    'Treasure Hunt Completed! 🏆',
                    "You conquered \"{$part['hunt_title']}\" and earned a total of $newTotalEarned XP!",
                    'treasure_hunt',
                    $part['event_id'] ? (int)$part['event_id'] : null
                );

                $pdo->commit();

                return [
                    'is_correct' => true,
                    'clue_solved' => true,
                    'hunt_completed' => true,
                    'clue_xp_earned' => $clueXp,
                    'completion_bonus_xp' => $completionXp,
                    'total_xp_earned' => $newTotalEarned,
                    'message' => 'Brilliant! You solved the final clue and completed the Campus Treasure Hunt!',
                ];
            } else {
                // Progress to next clue
                $newOrder = $currentOrder + 1;
                $newTotalEarned = (int)$part['total_xp_earned'] + $clueXp;

                $upStmt = $pdo->prepare("
                    UPDATE treasure_hunt_participants SET
                        current_clue_order = ?,
                        total_xp_earned = ?,
                        updated_at = NOW()
                    WHERE participant_id = ?
                ");
                $upStmt->execute([$newOrder, $newTotalEarned, $participantId]);

                $pdo->commit();

                // Next clue details
                $nextClue = self::getCurrentClue($pdo, $huntId, $userId);

                return [
                    'is_correct' => true,
                    'clue_solved' => true,
                    'hunt_completed' => false,
                    'clue_xp_earned' => $clueXp,
                    'total_xp_earned' => $newTotalEarned,
                    'message' => 'Correct answer! Clue #' . $newOrder . ' has been unlocked.',
                    'next_clue' => $nextClue,
                ];
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Retrieve all hunts started or completed by a student
     */
    public static function getMyHunts(PDO $pdo, int $userId): array
    {
        $stmt = $pdo->prepare("
            SELECT 
                h.hunt_id,
                h.hunt_title,
                h.description,
                h.start_time,
                h.end_time,
                h.total_xp,
                h.hunt_status,
                e.title AS event_title,
                p.participant_id,
                p.current_clue_order,
                p.participant_status,
                p.started_at,
                p.completed_at,
                p.total_xp_earned,
                (SELECT COUNT(*) FROM treasure_hunt_clues c WHERE c.hunt_id = h.hunt_id) AS total_clues
            FROM treasure_hunt_participants p
            JOIN treasure_hunts h ON p.hunt_id = h.hunt_id
            LEFT JOIN events e ON h.event_id = e.event_id
            WHERE p.user_id = ?
            ORDER BY p.started_at DESC
        ");
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $active = [];
        $completed = [];

        foreach ($rows as $r) {
            $item = [
                'hunt_id' => (int)$r['hunt_id'],
                'participant_id' => (int)$r['participant_id'],
                'hunt_title' => $r['hunt_title'],
                'event_title' => $r['event_title'] ?? 'Campus Event',
                'description' => $r['description'] ?? '',
                'current_clue_order' => (int)$r['current_clue_order'],
                'total_clues' => (int)$r['total_clues'],
                'participant_status' => $r['participant_status'],
                'total_xp_earned' => (int)$r['total_xp_earned'],
                'total_xp' => (int)$r['total_xp'],
                'started_at' => $r['started_at'],
                'completed_at' => $r['completed_at'],
            ];

            if ($r['participant_status'] === 'completed') {
                $completed[] = $item;
            } else {
                $active[] = $item;
            }
        }

        return [
            'total_participations' => count($rows),
            'active_hunts' => $active,
            'completed_hunts' => $completed,
        ];
    }

    /**
     * Retrieve the hunt-specific leaderboard
     */
    public static function getHuntLeaderboard(PDO $pdo, int $huntId): array
    {
        $hStmt = $pdo->prepare("SELECT hunt_title FROM treasure_hunts WHERE hunt_id = ?");
        $hStmt->execute([$huntId]);
        $title = $hStmt->fetchColumn();

        if ($title === false) {
            throw new RuntimeException("Treasure Hunt #$huntId not found.", 404);
        }

        $stmt = $pdo->prepare("
            SELECT 
                p.user_id,
                u.name AS student_name,
                u.department AS student_department,
                p.participant_status,
                p.current_clue_order,
                p.total_xp_earned,
                p.started_at,
                p.completed_at,
                TIMESTAMPDIFF(SECOND, p.started_at, COALESCE(p.completed_at, NOW())) AS duration_seconds
            FROM treasure_hunt_participants p
            JOIN users u ON p.user_id = u.user_id
            WHERE p.hunt_id = ?
            ORDER BY 
                (p.participant_status = 'completed') DESC,
                p.total_xp_earned DESC,
                (CASE WHEN p.participant_status = 'completed' THEN TIMESTAMPDIFF(SECOND, p.started_at, p.completed_at) ELSE 99999999 END) ASC,
                p.started_at ASC
            LIMIT 50
        ");
        $stmt->execute([$huntId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $rank = 1;
        $leaderboard = [];
        foreach ($rows as $r) {
            $durSec = (int)$r['duration_seconds'];
            $mins = floor($durSec / 60);
            $secs = $durSec % 60;
            $formattedTime = "{$mins}m {$secs}s";

            $leaderboard[] = [
                'rank' => $rank++,
                'user_id' => (int)$r['user_id'],
                'student_name' => $r['student_name'],
                'student_department' => $r['student_department'] ?? 'General',
                'participant_status' => $r['participant_status'],
                'is_completed' => ($r['participant_status'] === 'completed'),
                'current_clue_order' => (int)$r['current_clue_order'],
                'total_xp_earned' => (int)$r['total_xp_earned'],
                'completion_time' => $r['completed_at'] ? $formattedTime : 'In Progress',
            ];
        }

        return [
            'hunt_id' => $huntId,
            'hunt_title' => $title,
            'total_ranked' => count($leaderboard),
            'leaderboard' => $leaderboard,
        ];
    }

    // =========================================================================
    // HELPER UTILITIES
    // =========================================================================

    private static function verifyHuntOwnership(PDO $pdo, int $huntId, int $organizerId, string $organizerRole): array
    {
        $stmt = $pdo->prepare("SELECT * FROM treasure_hunts WHERE hunt_id = ?");
        $stmt->execute([$huntId]);
        $hunt = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$hunt) {
            throw new RuntimeException("Treasure Hunt #$huntId not found.", 404);
        }

        if (strtolower($organizerRole) !== 'admin' && (int)$hunt['organizer_id'] !== $organizerId) {
            throw new RuntimeException("Access denied: You do not have permission to manage this treasure hunt.", 403);
        }

        return $hunt;
    }

    private static function recalculateHuntTotalXp(PDO $pdo, int $huntId): void
    {
        $stmt = $pdo->prepare("
            UPDATE treasure_hunts h
            SET h.total_xp = h.completion_xp + COALESCE((
                SELECT SUM(c.xp_reward) FROM treasure_hunt_clues c WHERE c.hunt_id = h.hunt_id
            ), 0)
            WHERE h.hunt_id = ?
        ");
        $stmt->execute([$huntId]);
    }

    private static function formatHuntSummary(array $row): array
    {
        $maxP = (int)$row['max_participants'];
        $curP = (int)($row['current_participants'] ?? $row['total_participants'] ?? 0);
        $avail = max(0, $maxP - $curP);

        return [
            'hunt_id' => (int)$row['hunt_id'],
            'event_id' => !empty($row['event_id']) ? (int)$row['event_id'] : null,
            'event_title' => $row['event_title'] ?? null,
            'organizer_id' => (int)$row['organizer_id'],
            'organizer_name' => $row['organizer_name'] ?? 'Campus Organizer',
            'hunt_title' => $row['hunt_title'],
            'description' => $row['description'] ?? '',
            'start_time' => $row['start_time'],
            'end_time' => $row['end_time'],
            'max_participants' => $maxP,
            'current_participants' => $curP,
            'available_spots' => $avail,
            'is_full' => ($avail <= 0),
            'total_xp' => (int)$row['total_xp'],
            'completion_xp' => (int)($row['completion_xp'] ?? 50),
            'total_clues' => (int)($row['total_clues'] ?? 0),
            'hunt_status' => $row['hunt_status'],
            'created_at' => $row['created_at'],
        ];
    }
}

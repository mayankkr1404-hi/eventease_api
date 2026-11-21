<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/notification_helper.php';

/**
 * EventEase Event Networking & Team Finder Helper
 */
class TeamHelper
{
    /**
     * Retrieve a student's public networking profile
     */
    public static function getStudentProfile(PDO $pdo, int $userId): array
    {
        $stmt = $pdo->prepare("
            SELECT u.user_id, u.name, u.department, u.role,
                   p.skills, p.interests, p.bio, p.updated_at
            FROM users u
            LEFT JOIN student_skill_profiles p ON u.user_id = p.user_id
            WHERE u.user_id = ?
        ");
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            throw new RuntimeException("Student #$userId not found.", 404);
        }

        return [
            'user_id' => (int)$user['user_id'],
            'name' => $user['name'],
            'department' => $user['department'] ?? 'General',
            'skills' => !empty($user['skills']) ? array_map('trim', explode(',', $user['skills'])) : [],
            'interests' => !empty($user['interests']) ? array_map('trim', explode(',', $user['interests'])) : [],
            'bio' => $user['bio'] ?? '',
            'has_profile' => !empty($user['skills']) || !empty($user['bio']),
        ];
    }

    /**
     * Update a student's networking profile
     */
    public static function updateStudentProfile(PDO $pdo, int $userId, array $data): array
    {
        $skills = isset($data['skills']) && is_array($data['skills'])
            ? implode(', ', array_map('trim', $data['skills']))
            : trim((string)($data['skills'] ?? ''));

        $interests = isset($data['interests']) && is_array($data['interests'])
            ? implode(', ', array_map('trim', $data['interests']))
            : trim((string)($data['interests'] ?? ''));

        $bio = trim((string)($data['bio'] ?? ''));

        if (strlen($bio) > 1000) {
            throw new RuntimeException("Bio cannot exceed 1000 characters.", 400);
        }
        if (strlen($skills) > 500) {
            throw new RuntimeException("Skills list cannot exceed 500 characters.", 400);
        }

        $stmt = $pdo->prepare("
            INSERT INTO student_skill_profiles (user_id, skills, interests, bio, updated_at)
            VALUES (?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE
                skills = VALUES(skills),
                interests = VALUES(interests),
                bio = VALUES(bio),
                updated_at = NOW()
        ");
        $stmt->execute([$userId, $skills, $interests, $bio]);

        return self::getStudentProfile($pdo, $userId);
    }

    /**
     * Create a new team for an active event
     */
    public static function createTeam(PDO $pdo, int $userId, string $userRole, array $data): array
    {
        if (strtolower($userRole) !== 'student' && strtolower($userRole) !== 'admin') {
            throw new RuntimeException("Only students can create event teams.", 403);
        }

        $eventId = filter_var($data['event_id'] ?? null, FILTER_VALIDATE_INT);
        $teamName = trim((string)($data['team_name'] ?? ''));
        $description = trim((string)($data['description'] ?? ''));
        $requiredSkills = isset($data['required_skills']) && is_array($data['required_skills'])
            ? implode(', ', array_map('trim', $data['required_skills']))
            : trim((string)($data['required_skills'] ?? ''));
        $maxMembers = filter_var($data['max_members'] ?? 4, FILTER_VALIDATE_INT) ?: 4;

        if (!$eventId || $eventId < 1) {
            throw new RuntimeException("A valid event_id is required.", 400);
        }
        if (strlen($teamName) < 3 || strlen($teamName) > 100) {
            throw new RuntimeException("Team name must be between 3 and 100 characters.", 400);
        }
        if ($maxMembers < 2 || $maxMembers > 20) {
            throw new RuntimeException("Maximum team members must be between 2 and 20.", 400);
        }

        // Verify event eligibility
        $evStmt = $pdo->prepare("SELECT event_id, title, status, start_time FROM events WHERE event_id = ?");
        $evStmt->execute([$eventId]);
        $event = $evStmt->fetch(PDO::FETCH_ASSOC);

        if (!$event) {
            throw new RuntimeException("Event #$eventId not found.", 404);
        }
        if ($event['status'] !== 'published') {
            throw new RuntimeException("Teams can only be formed for published events.", 400);
        }
        if (strtotime($event['start_time']) < time()) {
            throw new RuntimeException("Cannot create a team for an event that has already started or completed.", 400);
        }

        $pdo->beginTransaction();
        try {
            // Check: student must not already be in an active team for this event
            $existStmt = $pdo->prepare("
                SELECT m.team_id, t.team_name 
                FROM event_team_members m
                JOIN event_teams t ON m.team_id = t.team_id
                WHERE m.event_id = ? AND m.user_id = ? AND m.membership_status = 'active'
                FOR UPDATE
            ");
            $existStmt->execute([$eventId, $userId]);
            $existing = $existStmt->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                throw new RuntimeException("You are already an active member of team \"{$existing['team_name']}\" for this event.", 409);
            }

            // Insert event team
            $insTeam = $pdo->prepare("
                INSERT INTO event_teams (event_id, leader_id, team_name, description, required_skills, max_members, team_status, created_at)
                VALUES (?, ?, ?, ?, ?, ?, 'recruiting', NOW())
            ");
            $insTeam->execute([$eventId, $userId, $teamName, $description, $requiredSkills, $maxMembers]);
            $teamId = (int)$pdo->lastInsertId();

            // Insert initial leader membership
            $insMem = $pdo->prepare("
                INSERT INTO event_team_members (team_id, event_id, user_id, membership_role, membership_status, joined_at)
                VALUES (?, ?, ?, 'leader', 'active', NOW())
            ");
            $insMem->execute([$teamId, $eventId, $userId]);

            $pdo->commit();

            return self::getTeamDetails($pdo, $teamId, $userId);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof PDOException && ($e->getCode() == 23000 || str_contains($e->getMessage(), 'uq_active_team_member') || str_contains($e->getMessage(), 'Duplicate entry'))) {
                throw new RuntimeException("You are already an active member of another team for this event.", 409);
            }
            throw $e;
        }
    }

    /**
     * Retrieve recruiting and active teams for discovery
     */
    public static function discoverTeams(
        PDO $pdo,
        ?int $eventId = null,
        ?string $skill = null,
        ?string $search = null,
        int $limit = 30
    ): array {
        $sql = "
            SELECT 
                t.team_id,
                t.event_id,
                e.title AS event_title,
                e.start_time,
                e.venue,
                e.department AS event_department,
                t.team_name,
                t.description,
                t.required_skills,
                t.max_members,
                t.team_status,
                t.created_at,
                u.user_id AS leader_id,
                u.name AS leader_name,
                u.department AS leader_department,
                (SELECT COUNT(*) FROM event_team_members m WHERE m.team_id = t.team_id AND m.membership_status = 'active') AS active_members_count
            FROM event_teams t
            JOIN events e ON t.event_id = e.event_id
            JOIN users u ON t.leader_id = u.user_id
            WHERE e.status = 'published'
              AND e.start_time > NOW()
        ";

        $params = [];
        if ($eventId && $eventId > 0) {
            $sql .= " AND t.event_id = ?";
            $params[] = $eventId;
        }
        if (!empty($skill)) {
            $sql .= " AND (t.required_skills LIKE ?)";
            $params[] = '%' . trim($skill) . '%';
        }
        if (!empty($search)) {
            $sql .= " AND (t.team_name LIKE ? OR e.title LIKE ? OR t.description LIKE ?)";
            $searchTerm = '%' . trim($search) . '%';
            $params[] = $searchTerm;
            $params[] = $searchTerm;
            $params[] = $searchTerm;
        }

        $sql .= " ORDER BY (t.team_status = 'recruiting') DESC, t.created_at DESC LIMIT ?";
        $params[] = $limit;

        $stmt = $pdo->prepare($sql);
        foreach ($params as $idx => $val) {
            $type = is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR;
            $stmt->bindValue($idx + 1, $val, $type);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $teams = [];
        foreach ($rows as $r) {
            $maxM = (int)$r['max_members'];
            $curM = (int)$r['active_members_count'];
            $avail = max(0, $maxM - $curM);

            $teams[] = [
                'team_id' => (int)$r['team_id'],
                'event_id' => (int)$r['event_id'],
                'event_title' => $r['event_title'],
                'start_time' => $r['start_time'],
                'venue' => $r['venue'],
                'team_name' => $r['team_name'],
                'description' => $r['description'] ?? '',
                'required_skills' => !empty($r['required_skills']) ? array_map('trim', explode(',', $r['required_skills'])) : [],
                'max_members' => $maxM,
                'current_members' => $curM,
                'available_seats' => $avail,
                'team_status' => $r['team_status'],
                'is_full' => ($avail <= 0 || $r['team_status'] === 'full'),
                'leader' => [
                    'user_id' => (int)$r['leader_id'],
                    'name' => $r['leader_name'],
                    'department' => $r['leader_department'] ?? 'General',
                ],
            ];
        }

        return [
            'total_teams' => count($teams),
            'teams' => $teams,
        ];
    }

    /**
     * Retrieve full team details including members roster and permissions
     */
    public static function getTeamDetails(PDO $pdo, int $teamId, ?int $requesterId = null): array
    {
        $stmt = $pdo->prepare("
            SELECT 
                t.*,
                e.title AS event_title,
                e.start_time,
                e.venue,
                e.status AS event_status,
                e.department AS event_department,
                u.name AS leader_name,
                u.department AS leader_department
            FROM event_teams t
            JOIN events e ON t.event_id = e.event_id
            JOIN users u ON t.leader_id = u.user_id
            WHERE t.team_id = ?
        ");
        $stmt->execute([$teamId]);
        $team = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$team) {
            throw new RuntimeException("Team #$teamId not found.", 404);
        }

        // Active members roster
        $memStmt = $pdo->prepare("
            SELECT 
                m.membership_id,
                m.user_id,
                m.membership_role,
                m.membership_status,
                m.joined_at,
                u.name,
                u.department,
                p.skills,
                p.bio
            FROM event_team_members m
            JOIN users u ON m.user_id = u.user_id
            LEFT JOIN student_skill_profiles p ON u.user_id = p.user_id
            WHERE m.team_id = ? AND m.membership_status = 'active'
            ORDER BY (m.membership_role = 'leader') DESC, m.joined_at ASC
        ");
        $memStmt->execute([$teamId]);
        $members = $memStmt->fetchAll(PDO::FETCH_ASSOC);

        $memberList = [];
        $isLeader = false;
        $isMember = false;

        foreach ($members as $m) {
            $uid = (int)$m['user_id'];
            if ($requesterId && $uid === $requesterId) {
                $isMember = true;
                if ($m['membership_role'] === 'leader') {
                    $isLeader = true;
                }
            }
            $memberList[] = [
                'membership_id' => (int)$m['membership_id'],
                'user_id' => $uid,
                'name' => $m['name'],
                'department' => $m['department'] ?? 'General',
                'role' => $m['membership_role'],
                'joined_at' => $m['joined_at'],
                'skills' => !empty($m['skills']) ? array_map('trim', explode(',', $m['skills'])) : [],
                'bio' => $m['bio'] ?? '',
            ];
        }

        $maxM = (int)$team['max_members'];
        $curM = count($memberList);
        $avail = max(0, $maxM - $curM);

        return [
            'team_id' => (int)$team['team_id'],
            'event_id' => (int)$team['event_id'],
            'event_title' => $team['event_title'],
            'start_time' => $team['start_time'],
            'venue' => $team['venue'],
            'team_name' => $team['team_name'],
            'description' => $team['description'] ?? '',
            'required_skills' => !empty($team['required_skills']) ? array_map('trim', explode(',', $team['required_skills'])) : [],
            'max_members' => $maxM,
            'current_members' => $curM,
            'available_seats' => $avail,
            'team_status' => $team['team_status'],
            'is_full' => ($avail <= 0 || $team['team_status'] === 'full'),
            'leader' => [
                'user_id' => (int)$team['leader_id'],
                'name' => $team['leader_name'],
                'department' => $team['leader_department'] ?? 'General',
            ],
            'is_leader' => $isLeader,
            'is_member' => $isMember,
            'members' => $memberList,
        ];
    }

    /**
     * Retrieve teams led or joined by a student
     */
    public static function getMyTeams(PDO $pdo, int $userId): array
    {
        $sql = "
            SELECT 
                t.team_id,
                t.event_id,
                e.title AS event_title,
                e.start_time,
                e.venue,
                t.team_name,
                t.description,
                t.max_members,
                t.team_status,
                m.membership_role,
                m.joined_at,
                (SELECT COUNT(*) FROM event_team_members m2 WHERE m2.team_id = t.team_id AND m2.membership_status = 'active') AS active_members_count
            FROM event_team_members m
            JOIN event_teams t ON m.team_id = t.team_id
            JOIN events e ON t.event_id = e.event_id
            WHERE m.user_id = ? AND m.membership_status = 'active'
            ORDER BY t.created_at DESC
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $teamsLed = [];
        $teamsJoined = [];

        foreach ($rows as $r) {
            $maxM = (int)$r['max_members'];
            $curM = (int)$r['active_members_count'];
            $item = [
                'team_id' => (int)$r['team_id'],
                'event_id' => (int)$r['event_id'],
                'event_title' => $r['event_title'],
                'start_time' => $r['start_time'],
                'venue' => $r['venue'],
                'team_name' => $r['team_name'],
                'description' => $r['description'] ?? '',
                'max_members' => $maxM,
                'current_members' => $curM,
                'available_seats' => max(0, $maxM - $curM),
                'team_status' => $r['team_status'],
                'my_role' => $r['membership_role'],
                'joined_at' => $r['joined_at'],
            ];

            if ($r['membership_role'] === 'leader') {
                $teamsLed[] = $item;
            } else {
                $teamsJoined[] = $item;
            }
        }

        return [
            'total_teams' => count($rows),
            'teams_led' => $teamsLed,
            'teams_joined' => $teamsJoined,
        ];
    }

    /**
     * Submit a join request to a recruiting team
     */
    public static function requestJoinTeam(PDO $pdo, int $teamId, int $senderId, ?string $message = null): array
    {
        $stmt = $pdo->prepare("
            SELECT t.*, e.title AS event_title, e.start_time
            FROM event_teams t
            JOIN events e ON t.event_id = e.event_id
            WHERE t.team_id = ?
        ");
        $stmt->execute([$teamId]);
        $team = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$team) {
            throw new RuntimeException("Team #$teamId not found.", 404);
        }
        if ((int)$team['leader_id'] === $senderId) {
            throw new RuntimeException("You cannot request to join your own team.", 400);
        }
        if ($team['team_status'] !== 'recruiting') {
            throw new RuntimeException("This team is currently not recruiting new members.", 400);
        }

        $pdo->beginTransaction();
        try {
            // Check: already member of this event
            $memCheck = $pdo->prepare("
                SELECT membership_id FROM event_team_members 
                WHERE event_id = ? AND user_id = ? AND membership_status = 'active'
                FOR UPDATE
            ");
            $memCheck->execute([$team['event_id'], $senderId]);
            if ($memCheck->fetch()) {
                throw new RuntimeException("You are already an active member of a team for this event.", 409);
            }

            // Check: duplicate pending request
            $dupCheck = $pdo->prepare("
                SELECT request_id FROM event_team_requests 
                WHERE team_id = ? AND sender_id = ? AND request_type = 'join_request' AND request_status = 'pending'
            ");
            $dupCheck->execute([$teamId, $senderId]);
            if ($dupCheck->fetch()) {
                throw new RuntimeException("You already have a pending join request for this team.", 409);
            }

            // Check current team capacity
            $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM event_team_members WHERE team_id = ? AND membership_status = 'active'");
            $cntStmt->execute([$teamId]);
            $curCount = (int)$cntStmt->fetchColumn();
            if ($curCount >= (int)$team['max_members']) {
                throw new RuntimeException("This team has already reached its maximum capacity.", 400);
            }

            $insStmt = $pdo->prepare("
                INSERT INTO event_team_requests (team_id, sender_id, receiver_id, request_type, request_status, message, created_at)
                VALUES (?, ?, ?, 'join_request', 'pending', ?, NOW())
            ");
            $insStmt->execute([$teamId, $senderId, $team['leader_id'], trim((string)$message)]);
            $reqId = (int)$pdo->lastInsertId();

            // Notify leader
            NotificationHelper::createNotification(
                $pdo,
                (int)$team['leader_id'],
                'Join Request Received! 🤝',
                "A student requested to join your team \"{$team['team_name']}\" for \"{$team['event_title']}\".",
                'team_request',
                (int)$team['event_id']
            );

            $pdo->commit();

            return [
                'request_id' => $reqId,
                'team_id' => $teamId,
                'team_name' => $team['team_name'],
                'status' => 'pending',
                'message' => 'Join request submitted successfully.',
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof PDOException && ($e->getCode() == 23000 || str_contains($e->getMessage(), 'uq_active_team_member') || str_contains($e->getMessage(), 'Duplicate entry'))) {
                throw new RuntimeException("You are already an active member of another team for this event.", 409);
            }
            throw $e;
        }
    }

    /**
     * Leader responds to a student's join request (accept / reject)
     */
    public static function respondJoinRequest(PDO $pdo, int $requestId, int $leaderId, string $action): array
    {
        $action = strtolower(trim($action));
        if ($action !== 'accepted' && $action !== 'rejected') {
            throw new RuntimeException("Invalid action: must be 'accepted' or 'rejected'.", 400);
        }

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("
                SELECT r.*, t.event_id, t.team_name, t.leader_id, t.max_members, t.team_status, e.title AS event_title
                FROM event_team_requests r
                JOIN event_teams t ON r.team_id = t.team_id
                JOIN events e ON t.event_id = e.event_id
                WHERE r.request_id = ? FOR UPDATE
            ");
            $stmt->execute([$requestId]);
            $req = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$req) {
                throw new RuntimeException("Join request #$requestId not found.", 404);
            }
            if ((int)$req['leader_id'] !== $leaderId) {
                throw new RuntimeException("Access denied: Only the team leader can respond to join requests.", 403);
            }
            if ($req['request_status'] !== 'pending') {
                throw new RuntimeException("This request has already been processed.", 400);
            }

            $teamId = (int)$req['team_id'];
            $eventId = (int)$req['event_id'];
            $studentId = (int)$req['sender_id'];

            if ($action === 'accepted') {
                // Check capacity
                $curStmt = $pdo->prepare("SELECT COUNT(*) FROM event_team_members WHERE team_id = ? AND membership_status = 'active' FOR UPDATE");
                $curStmt->execute([$teamId]);
                $curCount = (int)$curStmt->fetchColumn();
                $maxMembers = (int)$req['max_members'];

                if ($curCount >= $maxMembers) {
                    throw new RuntimeException("Cannot accept: Team has already reached maximum capacity ($maxMembers).", 400);
                }

                // Check student not already in an active team for this event
                $alreadyStmt = $pdo->prepare("SELECT membership_id FROM event_team_members WHERE event_id = ? AND user_id = ? AND membership_status = 'active'");
                $alreadyStmt->execute([$eventId, $studentId]);
                if ($alreadyStmt->fetch()) {
                    throw new RuntimeException("Student is already an active member of another team for this event.", 409);
                }

                // Add member
                $insMem = $pdo->prepare("
                    INSERT INTO event_team_members (team_id, event_id, user_id, membership_role, membership_status, joined_at)
                    VALUES (?, ?, ?, 'member', 'active', NOW())
                ");
                $insMem->execute([$teamId, $eventId, $studentId]);

                // Update team status if now full
                if ($curCount + 1 >= $maxMembers) {
                    $pdo->prepare("UPDATE event_teams SET team_status = 'full' WHERE team_id = ?")->execute([$teamId]);
                }

                $pdo->prepare("UPDATE event_team_requests SET request_status = 'accepted', responded_at = NOW() WHERE request_id = ?")
                    ->execute([$requestId]);

                // Notify student
                NotificationHelper::createNotification(
                    $pdo,
                    $studentId,
                    'Join Request Accepted! 🎉',
                    "You are now a member of \"{$req['team_name']}\" for \"{$req['event_title']}\"!",
                    'team_accepted',
                    $eventId
                );
            } else {
                $pdo->prepare("UPDATE event_team_requests SET request_status = 'rejected', responded_at = NOW() WHERE request_id = ?")
                    ->execute([$requestId]);

                NotificationHelper::createNotification(
                    $pdo,
                    $studentId,
                    'Join Request Update',
                    "Your request to join \"{$req['team_name']}\" was not accepted.",
                    'team_rejected',
                    $eventId
                );
            }

            $pdo->commit();

            return [
                'request_id' => $requestId,
                'team_id' => $teamId,
                'status' => $action,
                'message' => "Request has been $action.",
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof PDOException && ($e->getCode() == 23000 || str_contains($e->getMessage(), 'uq_active_team_member') || str_contains($e->getMessage(), 'Duplicate entry'))) {
                throw new RuntimeException("You are already an active member of another team for this event.", 409);
            }
            throw $e;
        }
    }

    /**
     * Team leader sends an invitation to a student
     */
    public static function inviteStudent(PDO $pdo, int $teamId, int $leaderId, int $targetUserId, ?string $message = null): array
    {
        $stmt = $pdo->prepare("
            SELECT t.*, e.title AS event_title 
            FROM event_teams t 
            JOIN events e ON t.event_id = e.event_id 
            WHERE t.team_id = ?
        ");
        $stmt->execute([$teamId]);
        $team = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$team) {
            throw new RuntimeException("Team #$teamId not found.", 404);
        }
        if ((int)$team['leader_id'] !== $leaderId) {
            throw new RuntimeException("Only the team leader can invite students.", 403);
        }
        if ($leaderId === $targetUserId) {
            throw new RuntimeException("You cannot invite yourself.", 400);
        }
        if ($team['team_status'] !== 'recruiting') {
            throw new RuntimeException("Team is not currently recruiting new members.", 400);
        }

        $pdo->beginTransaction();
        try {
            // Check: target user not already member of this event
            $existStmt = $pdo->prepare("SELECT membership_id FROM event_team_members WHERE event_id = ? AND user_id = ? AND membership_status = 'active' FOR UPDATE");
            $existStmt->execute([$team['event_id'], $targetUserId]);
            if ($existStmt->fetch()) {
                throw new RuntimeException("Student is already an active member of a team for this event.", 409);
            }

            // Check duplicate pending invitation
            $dupStmt = $pdo->prepare("SELECT request_id FROM event_team_requests WHERE team_id = ? AND receiver_id = ? AND request_type = 'invitation' AND request_status = 'pending'");
            $dupStmt->execute([$teamId, $targetUserId]);
            if ($dupStmt->fetch()) {
                throw new RuntimeException("An invitation is already pending for this student.", 409);
            }

            $insStmt = $pdo->prepare("
                INSERT INTO event_team_requests (team_id, sender_id, receiver_id, request_type, request_status, message, created_at)
                VALUES (?, ?, ?, 'invitation', 'pending', ?, NOW())
            ");
            $insStmt->execute([$teamId, $leaderId, $targetUserId, trim((string)$message)]);
            $invId = (int)$pdo->lastInsertId();

            NotificationHelper::createNotification(
                $pdo,
                $targetUserId,
                'Team Invitation Received! ✉️',
                "You have been invited to join \"{$team['team_name']}\" for \"{$team['event_title']}\"!",
                'team_invitation',
                (int)$team['event_id']
            );

            $pdo->commit();

            return [
                'invitation_id' => $invId,
                'team_id' => $teamId,
                'receiver_id' => $targetUserId,
                'status' => 'pending',
                'message' => 'Invitation sent successfully.',
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof PDOException && ($e->getCode() == 23000 || str_contains($e->getMessage(), 'uq_active_team_member') || str_contains($e->getMessage(), 'Duplicate entry'))) {
                throw new RuntimeException("You are already an active member of another team for this event.", 409);
            }
            throw $e;
        }
    }

    /**
     * Student responds to an invitation (accept / reject)
     */
    public static function respondInvitation(PDO $pdo, int $requestId, int $studentId, string $action): array
    {
        $action = strtolower(trim($action));
        if ($action !== 'accepted' && $action !== 'rejected') {
            throw new RuntimeException("Invalid action: must be 'accepted' or 'rejected'.", 400);
        }

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("
                SELECT r.*, t.event_id, t.team_name, t.leader_id, t.max_members, t.team_status, e.title AS event_title
                FROM event_team_requests r
                JOIN event_teams t ON r.team_id = t.team_id
                JOIN events e ON t.event_id = e.event_id
                WHERE r.request_id = ? FOR UPDATE
            ");
            $stmt->execute([$requestId]);
            $req = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$req) {
                throw new RuntimeException("Invitation #$requestId not found.", 404);
            }
            if ((int)$req['receiver_id'] !== $studentId) {
                throw new RuntimeException("Access denied: You are not the recipient of this invitation.", 403);
            }
            if ($req['request_status'] !== 'pending') {
                throw new RuntimeException("This invitation has already been processed.", 400);
            }

            $teamId = (int)$req['team_id'];
            $eventId = (int)$req['event_id'];

            if ($action === 'accepted') {
                // Check capacity
                $curStmt = $pdo->prepare("SELECT COUNT(*) FROM event_team_members WHERE team_id = ? AND membership_status = 'active' FOR UPDATE");
                $curStmt->execute([$teamId]);
                $curCount = (int)$curStmt->fetchColumn();
                $maxMembers = (int)$req['max_members'];

                if ($curCount >= $maxMembers) {
                    throw new RuntimeException("Cannot accept invitation: Team has already reached capacity ($maxMembers).", 400);
                }

                // Check active in another team for this event
                $alreadyStmt = $pdo->prepare("SELECT membership_id FROM event_team_members WHERE event_id = ? AND user_id = ? AND membership_status = 'active'");
                $alreadyStmt->execute([$eventId, $studentId]);
                if ($alreadyStmt->fetch()) {
                    throw new RuntimeException("You are already an active member of another team for this event.", 409);
                }

                // Add member
                $insMem = $pdo->prepare("
                    INSERT INTO event_team_members (team_id, event_id, user_id, membership_role, membership_status, joined_at)
                    VALUES (?, ?, ?, 'member', 'active', NOW())
                ");
                $insMem->execute([$teamId, $eventId, $studentId]);

                if ($curCount + 1 >= $maxMembers) {
                    $pdo->prepare("UPDATE event_teams SET team_status = 'full' WHERE team_id = ?")->execute([$teamId]);
                }

                $pdo->prepare("UPDATE event_team_requests SET request_status = 'accepted', responded_at = NOW() WHERE request_id = ?")
                    ->execute([$requestId]);

                // Notify leader
                NotificationHelper::createNotification(
                    $pdo,
                    (int)$req['leader_id'],
                    'Invitation Accepted! 🤝',
                    "A student accepted your invitation and joined \"{$req['team_name']}\"!",
                    'team_invitation_accepted',
                    $eventId
                );
            } else {
                $pdo->prepare("UPDATE event_team_requests SET request_status = 'rejected', responded_at = NOW() WHERE request_id = ?")
                    ->execute([$requestId]);
            }

            $pdo->commit();

            return [
                'invitation_id' => $requestId,
                'team_id' => $teamId,
                'status' => $action,
                'message' => "Invitation $action.",
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof PDOException && ($e->getCode() == 23000 || str_contains($e->getMessage(), 'uq_active_team_member') || str_contains($e->getMessage(), 'Duplicate entry'))) {
                throw new RuntimeException("You are already an active member of another team for this event.", 409);
            }
            throw $e;
        }
    }

    /**
     * Retrieve pending requests for a team (leader view)
     */
    public static function getTeamPendingRequests(PDO $pdo, int $teamId, int $leaderId): array
    {
        $stmt = $pdo->prepare("SELECT leader_id FROM event_teams WHERE team_id = ?");
        $stmt->execute([$teamId]);
        $owner = $stmt->fetchColumn();

        if (!$owner || (int)$owner !== $leaderId) {
            throw new RuntimeException("Access denied: Only team leader can view team requests.", 403);
        }

        $sql = "
            SELECT 
                r.request_id,
                r.team_id,
                r.sender_id,
                u.name AS sender_name,
                u.department AS sender_department,
                p.skills AS sender_skills,
                p.bio AS sender_bio,
                r.message,
                r.created_at
            FROM event_team_requests r
            JOIN users u ON r.sender_id = u.user_id
            LEFT JOIN student_skill_profiles p ON u.user_id = p.user_id
            WHERE r.team_id = ? AND r.request_type = 'join_request' AND r.request_status = 'pending'
            ORDER BY r.created_at DESC
        ";
        $rStmt = $pdo->prepare($sql);
        $rStmt->execute([$teamId]);
        $requests = $rStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($requests as &$req) {
            $req['sender_skills'] = !empty($req['sender_skills']) ? array_map('trim', explode(',', $req['sender_skills'])) : [];
        }

        return [
            'team_id' => $teamId,
            'total_pending' => count($requests),
            'requests' => $requests,
        ];
    }

    /**
     * Retrieve a student's incoming invitations
     */
    public static function getStudentInvitations(PDO $pdo, int $userId): array
    {
        $sql = "
            SELECT 
                r.request_id,
                r.team_id,
                t.team_name,
                t.event_id,
                e.title AS event_title,
                e.start_time,
                e.venue,
                u.name AS leader_name,
                r.message,
                r.created_at
            FROM event_team_requests r
            JOIN event_teams t ON r.team_id = t.team_id
            JOIN events e ON t.event_id = e.event_id
            JOIN users u ON r.sender_id = u.user_id
            WHERE r.receiver_id = ? AND r.request_type = 'invitation' AND r.request_status = 'pending'
            ORDER BY r.created_at DESC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$userId]);
        $invites = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'total_invitations' => count($invites),
            'invitations' => $invites,
        ];
    }

    /**
     * Leave a team (members only; leaders must transfer or disband)
     */
    public static function leaveTeam(PDO $pdo, int $teamId, int $userId): array
    {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("
                SELECT m.membership_id, m.membership_role, t.leader_id, t.team_status, t.team_name 
                FROM event_team_members m
                JOIN event_teams t ON m.team_id = t.team_id
                WHERE m.team_id = ? AND m.user_id = ? AND m.membership_status = 'active'
                FOR UPDATE
            ");
            $stmt->execute([$teamId, $userId]);
            $mem = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$mem) {
                throw new RuntimeException("You are not an active member of this team.", 404);
            }
            if ($mem['membership_role'] === 'leader') {
                throw new RuntimeException("As team leader, you cannot leave the team without transferring leadership first or closing the team.", 400);
            }

            $pdo->prepare("UPDATE event_team_members SET membership_status = 'left' WHERE membership_id = ?")
                ->execute([$mem['membership_id']]);

            // If team was full, open back to recruiting
            if ($mem['team_status'] === 'full') {
                $pdo->prepare("UPDATE event_teams SET team_status = 'recruiting' WHERE team_id = ?")
                    ->execute([$teamId]);
            }

            $pdo->commit();

            return [
                'team_id' => $teamId,
                'status' => 'left',
                'message' => "You have left team \"{$mem['team_name']}\".",
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof PDOException && ($e->getCode() == 23000 || str_contains($e->getMessage(), 'uq_active_team_member') || str_contains($e->getMessage(), 'Duplicate entry'))) {
                throw new RuntimeException("You are already an active member of another team for this event.", 409);
            }
            throw $e;
        }
    }

    /**
     * Remove a member (leader only)
     */
    public static function removeMember(PDO $pdo, int $teamId, int $leaderId, int $targetUserId): array
    {
        $pdo->beginTransaction();
        try {
            $teamStmt = $pdo->prepare("SELECT leader_id, team_status, team_name, event_id FROM event_teams WHERE team_id = ? FOR UPDATE");
            $teamStmt->execute([$teamId]);
            $team = $teamStmt->fetch(PDO::FETCH_ASSOC);

            if (!$team) throw new RuntimeException("Team #$teamId not found.", 404);
            if ((int)$team['leader_id'] !== $leaderId) {
                throw new RuntimeException("Only the team leader can remove members.", 403);
            }
            if ($leaderId === $targetUserId) {
                throw new RuntimeException("The leader cannot be removed from the team.", 400);
            }

            $memStmt = $pdo->prepare("SELECT membership_id FROM event_team_members WHERE team_id = ? AND user_id = ? AND membership_status = 'active' FOR UPDATE");
            $memStmt->execute([$teamId, $targetUserId]);
            $mem = $memStmt->fetch(PDO::FETCH_ASSOC);
            if (!$mem) {
                throw new RuntimeException("Target user is not an active member of this team.", 404);
            }

            $pdo->prepare("UPDATE event_team_members SET membership_status = 'removed' WHERE membership_id = ?")
                ->execute([$mem['membership_id']]);

            if ($team['team_status'] === 'full') {
                $pdo->prepare("UPDATE event_teams SET team_status = 'recruiting' WHERE team_id = ?")->execute([$teamId]);
            }

            NotificationHelper::createNotification(
                $pdo,
                $targetUserId,
                'Team Update',
                "You have been removed from team \"{$team['team_name']}\".",
                'team_removed',
                (int)$team['event_id']
            );

            $pdo->commit();

            return [
                'team_id' => $teamId,
                'user_id' => $targetUserId,
                'status' => 'removed',
                'message' => 'Member removed successfully.',
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof PDOException && ($e->getCode() == 23000 || str_contains($e->getMessage(), 'uq_active_team_member') || str_contains($e->getMessage(), 'Duplicate entry'))) {
                throw new RuntimeException("You are already an active member of another team for this event.", 409);
            }
            throw $e;
        }
    }

    /**
     * Transfer leadership to another active team member
     */
    public static function transferLeadership(PDO $pdo, int $teamId, int $currentLeaderId, int $newLeaderId): array
    {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT leader_id, team_name, event_id FROM event_teams WHERE team_id = ? FOR UPDATE");
            $stmt->execute([$teamId]);
            $team = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$team) throw new RuntimeException("Team #$teamId not found.", 404);
            if ((int)$team['leader_id'] !== $currentLeaderId) {
                throw new RuntimeException("Only the current team leader can transfer leadership.", 403);
            }
            if ($currentLeaderId === $newLeaderId) {
                throw new RuntimeException("You are already the leader.", 400);
            }

            // Target must be active member of this team
            $targetStmt = $pdo->prepare("SELECT membership_id FROM event_team_members WHERE team_id = ? AND user_id = ? AND membership_status = 'active' FOR UPDATE");
            $targetStmt->execute([$teamId, $newLeaderId]);
            if (!$targetStmt->fetch()) {
                throw new RuntimeException("New leader must be an active member of the team.", 400);
            }

            // Update current leader to member
            $pdo->prepare("UPDATE event_team_members SET membership_role = 'member' WHERE team_id = ? AND user_id = ?")
                ->execute([$teamId, $currentLeaderId]);

            // Update new leader
            $pdo->prepare("UPDATE event_team_members SET membership_role = 'leader' WHERE team_id = ? AND user_id = ?")
                ->execute([$teamId, $newLeaderId]);

            // Update team leader_id
            $pdo->prepare("UPDATE event_teams SET leader_id = ? WHERE team_id = ?")
                ->execute([$newLeaderId, $teamId]);

            NotificationHelper::createNotification(
                $pdo,
                $newLeaderId,
                'Leadership Transferred! 👑',
                "You are now the team leader of \"{$team['team_name']}\"!",
                'team_leader_promoted',
                (int)$team['event_id']
            );

            $pdo->commit();

            return [
                'team_id' => $teamId,
                'new_leader_id' => $newLeaderId,
                'message' => 'Team leadership transferred successfully.',
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof PDOException && ($e->getCode() == 23000 || str_contains($e->getMessage(), 'uq_active_team_member') || str_contains($e->getMessage(), 'Duplicate entry'))) {
                throw new RuntimeException("You are already an active member of another team for this event.", 409);
            }
            throw $e;
        }
    }

    /**
     * Retrieve teams registered for an organizer's event
     */
    public static function getOrganizerEventTeams(PDO $pdo, int $eventId, int $organizerId, string $organizerRole): array
    {
        // Ownership check
        $stmt = $pdo->prepare("SELECT event_id, organizer_id, title FROM events WHERE event_id = ?");
        $stmt->execute([$eventId]);
        $event = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$event) throw new RuntimeException("Event #$eventId not found.", 404);
        if (strtolower($organizerRole) !== 'admin' && (int)$event['organizer_id'] !== $organizerId) {
            throw new RuntimeException("Access denied: You can only view teams for events you organize.", 403);
        }

        $teams = self::discoverTeams($pdo, $eventId, null, null, 100);

        return [
            'event_id' => $eventId,
            'event_title' => $event['title'],
            'total_teams' => $teams['total_teams'],
            'teams' => $teams['teams'],
        ];
    }
}

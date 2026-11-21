<?php

require_once __DIR__ . '/../config/db.php';

/**
 * EventEase Smart Event Recommendation Engine
 * 
 * Computes personalized, explainable event recommendations and trending
 * events using a multi-signal weighted scoring model.
 */
class RecommendationHelper
{
    /**
     * Retrieve all categories with user preference selection status
     */
    public static function getStudentPreferences(PDO $pdo, int $userId): array
    {
        $sql = "
            SELECT 
                c.category_id,
                c.category_name,
                c.description,
                CASE WHEN sep.preference_id IS NOT NULL THEN 1 ELSE 0 END AS is_selected
            FROM categories c
            LEFT JOIN student_event_preferences sep 
                ON (c.category_id = sep.category_id AND sep.user_id = ?)
            ORDER BY c.category_id ASC
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $selectedIds = [];
        $categories = [];

        foreach ($rows as $r) {
            $catId = (int)$r['category_id'];
            $isSelected = ((int)$r['is_selected'] === 1);
            if ($isSelected) {
                $selectedIds[] = $catId;
            }
            $categories[] = [
                'category_id' => $catId,
                'category_name' => $r['category_name'],
                'description' => $r['description'] ?? '',
                'is_selected' => $isSelected,
            ];
        }

        return [
            'user_id' => $userId,
            'total_preferences' => count($selectedIds),
            'selected_category_ids' => $selectedIds,
            'categories' => $categories,
        ];
    }

    /**
     * Update student event category preferences
     */
    public static function updateStudentPreferences(PDO $pdo, int $userId, array $categoryIds): array
    {
        // 1. Validate category IDs
        if (!empty($categoryIds)) {
            $placeholders = implode(',', array_fill(0, count($categoryIds), '?'));
            $valStmt = $pdo->prepare("SELECT category_id FROM categories WHERE category_id IN ($placeholders)");
            $valStmt->execute(array_map('intval', $categoryIds));
            $validDbIds = $valStmt->fetchAll(PDO::FETCH_COLUMN);

            foreach ($categoryIds as $cid) {
                if (!in_array((int)$cid, $validDbIds)) {
                    throw new RuntimeException("Invalid category_id '$cid' specified.", 400);
                }
            }
        }

        $pdo->beginTransaction();
        try {
            // 2. Remove existing preferences
            $delStmt = $pdo->prepare("DELETE FROM student_event_preferences WHERE user_id = ?");
            $delStmt->execute([$userId]);

            // 3. Insert unique selected preferences
            $uniqueIds = array_unique(array_map('intval', $categoryIds));
            if (!empty($uniqueIds)) {
                $insStmt = $pdo->prepare("INSERT INTO student_event_preferences (user_id, category_id, created_at) VALUES (?, ?, NOW())");
                foreach ($uniqueIds as $cid) {
                    $insStmt->execute([$userId, $cid]);
                }
            }

            $pdo->commit();

            return self::getStudentPreferences($pdo, $userId);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Compute explainable personalized event recommendations
     */
    public static function getPersonalizedRecommendations(PDO $pdo, int $userId, int $limit = 10): array
    {
        // 1. Retrieve student profile details
        $uStmt = $pdo->prepare("SELECT user_id, name, department FROM users WHERE user_id = ?");
        $uStmt->execute([$userId]);
        $student = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (!$student) {
            throw new RuntimeException("Student #$userId not found.", 404);
        }
        $studentDept = trim($student['department'] ?? '');

        // 2. Retrieve student's preferred category IDs
        $prefStmt = $pdo->prepare("SELECT category_id FROM student_event_preferences WHERE user_id = ?");
        $prefStmt->execute([$userId]);
        $preferredCategoryIds = array_map('intval', $prefStmt->fetchAll(PDO::FETCH_COLUMN));

        // 3. Retrieve student's historical participation categories (from registrations & attendance)
        $historyStmt = $pdo->prepare("
            SELECT DISTINCT e.category_id 
            FROM registrations r
            JOIN events e ON r.event_id = e.event_id
            WHERE r.user_id = ? AND r.status = 'registered'
        ");
        $historyStmt->execute([$userId]);
        $historyCategoryIds = array_map('intval', $historyStmt->fetchAll(PDO::FETCH_COLUMN));

        // 4. Retrieve event IDs the student is already registered for (strictly exclude)
        $alreadyRegStmt = $pdo->prepare("SELECT event_id FROM registrations WHERE user_id = ? AND status = 'registered'");
        $alreadyRegStmt->execute([$userId]);
        $alreadyRegisteredEventIds = array_map('intval', $alreadyRegStmt->fetchAll(PDO::FETCH_COLUMN));

        // 5. Query candidate upcoming events
        // Criteria: status = 'published', start_time > NOW(), registration_deadline > NOW()
        $candidateSql = "
            SELECT 
                e.event_id,
                e.title,
                e.description,
                e.category_id,
                c.category_name,
                e.organizer_id,
                u.name AS organizer_name,
                e.venue,
                e.start_time,
                e.end_time,
                e.registration_deadline,
                e.capacity,
                e.status,
                e.department,
                e.created_at,
                (SELECT COUNT(*) FROM registrations r WHERE r.event_id = e.event_id AND r.status = 'registered') AS registered_count,
                (SELECT AVG(f.rating) FROM feedback f WHERE f.event_id = e.event_id) AS avg_rating
            FROM events e
            JOIN categories c ON e.category_id = c.category_id
            JOIN users u ON e.organizer_id = u.user_id
            WHERE e.status = 'published'
              AND e.start_time > NOW()
              AND e.registration_deadline > NOW()
        ";

        if (!empty($alreadyRegisteredEventIds)) {
            $placeholders = implode(',', array_fill(0, count($alreadyRegisteredEventIds), '?'));
            $candidateSql .= " AND e.event_id NOT IN ($placeholders)";
            $stmt = $pdo->prepare($candidateSql);
            $stmt->execute($alreadyRegisteredEventIds);
        } else {
            $stmt = $pdo->query($candidateSql);
        }

        $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $now = time();
        $scoredEvents = [];

        foreach ($candidates as $event) {
            $catId = (int)$event['category_id'];
            $capacity = max(1, (int)$event['capacity']);
            $regCount = (int)$event['registered_count'];
            $availableSeats = max(0, $capacity - $regCount);
            $deadlineTime = strtotime($event['registration_deadline']);
            $secondsUntilDeadline = $deadlineTime - $now;

            $score = 0;
            $explanations = [];

            // Signal 1: Interest / Category Match (up to 35 pts)
            if (in_array($catId, $preferredCategoryIds)) {
                $score += 35;
                $explanations[] = "Matches your interest in {$event['category_name']}";
            }

            // Signal 2: Department Relevance (up to 20 pts)
            $eventDept = trim($event['department'] ?? '');
            if (!empty($studentDept) && !empty($eventDept) && strcasecmp($studentDept, $eventDept) === 0) {
                $score += 20;
                $explanations[] = "Popular in your $studentDept department";
            } elseif (empty($eventDept) || strcasecmp($eventDept, 'All') === 0 || strcasecmp($eventDept, 'All Departments') === 0) {
                $score += 10;
            }

            // Signal 3: Previous Participation Pattern (up to 20 pts)
            if (in_array($catId, $historyCategoryIds)) {
                $score += 20;
                $explanations[] = "Similar to events you previously joined";
            }

            // Signal 4: Event Popularity (up to 10 pts)
            $fillRatio = $regCount / $capacity;
            if ($fillRatio >= 0.75 || $regCount >= 20) {
                $score += 10;
                $explanations[] = "Trending on campus";
            } elseif ($fillRatio >= 0.4 || $regCount >= 10) {
                $score += 6;
                $explanations[] = "Popular upcoming event";
            } elseif ($regCount > 0) {
                $score += 3;
            }

            // Signal 5: Urgency & Availability (up to 15 pts)
            if ($availableSeats > 0) {
                $score += 5;
            }
            if ($secondsUntilDeadline > 0 && $secondsUntilDeadline <= 172800) { // within 48 hours
                $score += 10;
                $explanations[] = "Registration closing soon";
            } elseif ($secondsUntilDeadline <= 604800) { // within 7 days
                $score += 5;
            }

            // Fallback for new students or unselected interests
            if (empty($explanations)) {
                $score += 25;
                $explanations[] = "Featured campus event";
            }

            // Normalize score to 1-100 scale
            $finalScore = min(100, max(15, $score));

            // Determine friendly relevance label
            $relevanceLabel = match (true) {
                $finalScore >= 75 => 'High Match',
                $finalScore >= 50 => 'Recommended',
                default => 'Trending',
            };

            $primaryExplanation = !empty($explanations)
                ? implode(' • ', array_slice($explanations, 0, 2))
                : 'Recommended for you';

            $scoredEvents[] = [
                'event_id' => (int)$event['event_id'],
                'title' => $event['title'],
                'description' => $event['description'] ?? '',
                'category_id' => $catId,
                'category_name' => $event['category_name'],
                'organizer_id' => (int)$event['organizer_id'],
                'organizer_name' => $event['organizer_name'],
                'venue' => $event['venue'],
                'start_time' => $event['start_time'],
                'end_time' => $event['end_time'],
                'registration_deadline' => $event['registration_deadline'],
                'capacity' => $capacity,
                'registered_count' => $regCount,
                'available_seats' => $availableSeats,
                'is_full' => ($availableSeats <= 0),
                'department' => $event['department'] ?? 'Campus',
                'recommendation_score' => $finalScore,
                'relevance_label' => $relevanceLabel,
                'explanation' => $primaryExplanation,
            ];
        }

        // Sort by recommendation score descending, then start_time ascending
        usort($scoredEvents, function ($a, $b) {
            if ($b['recommendation_score'] !== $a['recommendation_score']) {
                return $b['recommendation_score'] <=> $a['recommendation_score'];
            }
            return strtotime($a['start_time']) <=> strtotime($b['start_time']);
        });

        $topRecommendations = array_slice($scoredEvents, 0, $limit);

        return [
            'user_id' => $userId,
            'student_department' => $studentDept,
            'preferences_count' => count($preferredCategoryIds),
            'total_recommendations' => count($topRecommendations),
            'recommendations' => $topRecommendations,
        ];
    }

    /**
     * Compute trending events on campus based on genuine database activity
     */
    public static function getTrendingEvents(PDO $pdo, ?int $userId = null, int $limit = 6): array
    {
        $sql = "
            SELECT 
                e.event_id,
                e.title,
                e.description,
                e.category_id,
                c.category_name,
                e.venue,
                e.start_time,
                e.end_time,
                e.registration_deadline,
                e.capacity,
                e.department,
                u.name AS organizer_name,
                COUNT(DISTINCT r.registration_id) AS registered_count,
                COUNT(DISTINCT a.attendance_id) AS attendance_count,
                AVG(f.rating) AS avg_rating
            FROM events e
            JOIN categories c ON e.category_id = c.category_id
            JOIN users u ON e.organizer_id = u.user_id
            LEFT JOIN registrations r ON (e.event_id = r.event_id AND r.status = 'registered')
            LEFT JOIN attendance a ON (e.event_id = a.event_id AND a.attendance_status = 'present')
            LEFT JOIN feedback f ON e.event_id = f.event_id
            WHERE e.status = 'published'
              AND e.start_time > NOW()
              AND e.registration_deadline > NOW()
            GROUP BY e.event_id, c.category_name, u.name
            ORDER BY registered_count DESC, e.start_time ASC
            LIMIT ?
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $trending = [];
        foreach ($rows as $r) {
            $capacity = max(1, (int)$r['capacity']);
            $regCount = (int)$r['registered_count'];
            $fillRatio = min(1.0, $regCount / $capacity);
            $popularityScore = min(100, (int)round(($regCount * 3) + ($fillRatio * 50) + 20));

            $trending[] = [
                'event_id' => (int)$r['event_id'],
                'title' => $r['title'],
                'description' => $r['description'] ?? '',
                'category_id' => (int)$r['category_id'],
                'category_name' => $r['category_name'],
                'venue' => $r['venue'],
                'start_time' => $r['start_time'],
                'end_time' => $r['end_time'],
                'registration_deadline' => $r['registration_deadline'],
                'capacity' => $capacity,
                'registered_count' => $regCount,
                'available_seats' => max(0, $capacity - $regCount),
                'organizer_name' => $r['organizer_name'],
                'department' => $r['department'] ?? 'Campus',
                'popularity_score' => $popularityScore,
                'fill_percentage' => round($fillRatio * 100),
                'tag' => $regCount > 5 ? 'Hot Registration' : 'Rising',
            ];
        }

        return [
            'total_trending' => count($trending),
            'trending_events' => $trending,
        ];
    }
}

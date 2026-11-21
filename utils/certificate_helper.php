<?php

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/notification_helper.php';

use chillerlan\QRCode\QRCode;

/**
 * EventEase Certificate Helper
 * 
 * Handles participation certificate issuance, eligibility auditing,
 * cryptographic verification, revocation, and server-side PDF generation.
 */
class CertificateHelper
{
    /**
     * Generate unique certificate number: CERT-YYYY-XXXXXXXX
     */
    public static function generateCertificateNumber(): string
    {
        $year = date('Y');
        $random = strtoupper(bin2hex(random_bytes(4)));
        return "CERT-{$year}-{$random}";
    }

    /**
     * Generate cryptographically secure random verification token (48 hex chars)
     */
    public static function generateVerificationToken(): string
    {
        return bin2hex(random_bytes(24));
    }

    /**
     * Hash token with SHA-256 for persistent database storage
     */
    public static function hashVerificationToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Generate a short-lived scoped download token for certificate PDF downloads (valid 120s)
     */
    public static function generateDownloadToken(int $certificateId, int $userId, string $role): string
    {
        $payload = [
            'action' => 'download_certificate',
            'cert_id' => $certificateId,
            'user_id' => $userId,
            'role' => $role,
            'exp' => time() + 120,
        ];
        $json = json_encode($payload);
        $b64 = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($json));
        $secret = env('CERTIFICATE_DOWNLOAD_SECRET', defined('JWT_SECRET') ? JWT_SECRET : 'EventEase_Download_Secret_2026');
        $sig = hash_hmac('sha256', $b64, $secret);
        return "{$b64}.{$sig}";
    }

    /**
     * Verify a short-lived certificate download token
     */
    public static function verifyDownloadToken(string $token, int $expectedCertId): ?object
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            return null;
        }
        [$b64, $sig] = $parts;
        $secret = env('CERTIFICATE_DOWNLOAD_SECRET', defined('JWT_SECRET') ? JWT_SECRET : 'EventEase_Download_Secret_2026');
        $expectedSig = hash_hmac('sha256', $b64, $secret);
        if (!hash_equals($expectedSig, $sig)) {
            return null;
        }
        $remainder = strlen($b64) % 4;
        if ($remainder) {
            $b64 .= str_repeat('=', 4 - $remainder);
        }
        $json = base64_decode(str_replace(['-', '_'], ['+', '/'], $b64));
        $payload = json_decode($json, true);
        if (!$payload || !is_array($payload)) {
            return null;
        }
        if (($payload['action'] ?? '') !== 'download_certificate') {
            return null;
        }
        if ((int)($payload['cert_id'] ?? 0) !== $expectedCertId) {
            return null;
        }
        if (($payload['exp'] ?? 0) < time()) {
            return null;
        }
        return (object)[
            'user_id' => (int)$payload['user_id'],
            'role' => (string)$payload['role'],
        ];
    }

    /**
     * Verify organizer ownership of an event (or admin override)
     */
    public static function checkEventOwnership(PDO $pdo, int $eventId, int $requesterId, string $requesterRole): array
    {
        $stmt = $pdo->prepare("SELECT event_id, organizer_id, title, status, start_time, end_time, venue, department FROM events WHERE event_id = ?");
        $stmt->execute([$eventId]);
        $event = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$event) {
            throw new RuntimeException("Event #$eventId not found.", 404);
        }

        if (strtolower($requesterRole) !== 'admin' && (int)$event['organizer_id'] !== $requesterId) {
            throw new RuntimeException("Access denied: You do not have permission to manage certificates for this event.", 403);
        }

        if (!in_array($event['status'], ['published', 'completed'])) {
            throw new RuntimeException("Certificates can only be issued for approved and published/completed events.", 400);
        }

        return $event;
    }

    /**
     * Retrieve eligible attendance-based participants for an event
     */
    public static function getEligibleParticipants(PDO $pdo, int $eventId, int $requesterId, string $requesterRole): array
    {
        $event = self::checkEventOwnership($pdo, $eventId, $requesterId, $requesterRole);

        $sql = "
            SELECT 
                a.attendance_id,
                a.user_id,
                u.name AS student_name,
                u.email AS student_email,
                u.department AS student_department,
                a.check_in_time,
                a.attendance_status,
                c.certificate_id,
                c.certificate_number,
                c.status AS certificate_status,
                c.issue_date,
                c.created_at AS issued_at
            FROM attendance a
            JOIN users u ON a.user_id = u.user_id
            LEFT JOIN event_certificates c ON (a.event_id = c.event_id AND a.user_id = c.user_id)
            WHERE a.event_id = ? AND a.attendance_status = 'present'
            ORDER BY u.name ASC
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([$eventId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $eligible = [];
        $issued = [];

        foreach ($rows as $row) {
            $isIssued = !empty($row['certificate_id']);
            $item = [
                'attendance_id' => (int)$row['attendance_id'],
                'user_id' => (int)$row['user_id'],
                'student_name' => $row['student_name'],
                'student_email' => $row['student_email'],
                'student_department' => $row['student_department'] ?? 'General',
                'check_in_time' => $row['check_in_time'],
                'is_issued' => $isIssued,
                'certificate_id' => $isIssued ? (int)$row['certificate_id'] : null,
                'certificate_number' => $row['certificate_number'],
                'certificate_status' => $row['certificate_status'],
                'issue_date' => $row['issue_date'],
                'issued_at' => $row['issued_at'],
            ];

            if ($isIssued) {
                $issued[] = $item;
            } else {
                $eligible[] = $item;
            }
        }

        return [
            'event' => [
                'event_id' => (int)$event['event_id'],
                'title' => $event['title'],
                'status' => $event['status'],
                'department' => $event['department'],
            ],
            'total_verified_attendees' => count($rows),
            'total_issued' => count($issued),
            'total_pending' => count($eligible),
            'participants' => array_merge($eligible, $issued),
        ];
    }

    /**
     * Issue an individual certificate with strict attendance validation
     */
    public static function issueCertificate(
        PDO $pdo,
        int $eventId,
        int $userId,
        int $issuedBy,
        string $issuedByRole,
        string $certificateType = 'participation'
    ): array {
        // 1. Authorization
        $event = self::checkEventOwnership($pdo, $eventId, $issuedBy, $issuedByRole);

        // 2. Prevent self-issuance if student
        if ($userId === $issuedBy && strtolower($issuedByRole) !== 'admin') {
            throw new RuntimeException("Students and organizers cannot award certificates to themselves.", 403);
        }

        // 3. User must exist
        $userStmt = $pdo->prepare("SELECT user_id, name, email FROM users WHERE user_id = ?");
        $userStmt->execute([$userId]);
        $recipient = $userStmt->fetch(PDO::FETCH_ASSOC);
        if (!$recipient) {
            throw new RuntimeException("Recipient user #$userId does not exist.", 404);
        }

        $pdo->beginTransaction();
        try {
            // 4. Concurrency lock: check duplicate
            $lockStmt = $pdo->prepare("SELECT certificate_id FROM event_certificates WHERE event_id = ? AND user_id = ? FOR UPDATE");
            $lockStmt->execute([$eventId, $userId]);
            $existing = $lockStmt->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                throw new RuntimeException("A certificate has already been issued to this student for this event.", 409);
            }

            // 5. Verify attendance record
            $attStmt = $pdo->prepare("
                SELECT attendance_id, check_in_time 
                FROM attendance 
                WHERE event_id = ? AND user_id = ? AND attendance_status = 'present' 
                LIMIT 1
            ");
            $attStmt->execute([$eventId, $userId]);
            $attendance = $attStmt->fetch(PDO::FETCH_ASSOC);

            if (!$attendance) {
                throw new RuntimeException("Student is not eligible for a certificate because verified attendance is not recorded for this event.", 400);
            }

            // 6. Generate credentials
            $certNumber = self::generateCertificateNumber();
            $token = self::generateVerificationToken();
            $tokenHash = self::hashVerificationToken($token);
            $issueDate = date('Y-m-d');

            $insertStmt = $pdo->prepare("
                INSERT INTO event_certificates (
                    event_id, user_id, attendance_id, certificate_number, certificate_type,
                    recipient_name_snapshot, event_name_snapshot, issue_date,
                    verification_token_hash, status, issued_by, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'issued', ?, NOW())
            ");

            $insertStmt->execute([
                $eventId,
                $userId,
                (int)$attendance['attendance_id'],
                $certNumber,
                $certificateType,
                $recipient['name'],
                $event['title'],
                $issueDate,
                $tokenHash,
                $issuedBy
            ]);

            $certId = (int)$pdo->lastInsertId();

            // 7. Dispatch in-app notification to student
            NotificationHelper::createNotification(
                $pdo,
                $userId,
                'Certificate Issued! 🎓',
                "Your official Certificate of Participation for \"{$event['title']}\" has been issued. Check your Certificate Vault to view and download it.",
                'certificate',
                $eventId
            );

            $pdo->commit();

            return [
                'certificate_id' => $certId,
                'certificate_number' => $certNumber,
                'verification_token' => $token,
                'recipient_name' => $recipient['name'],
                'event_title' => $event['title'],
                'issue_date' => $issueDate,
                'status' => 'issued',
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Bulk issue certificates to all or specified eligible attendees
     */
    public static function bulkIssueCertificates(
        PDO $pdo,
        int $eventId,
        int $issuedBy,
        string $issuedByRole,
        ?array $targetUserIds = null
    ): array {
        $event = self::checkEventOwnership($pdo, $eventId, $issuedBy, $issuedByRole);

        // Query all eligible verified attendees without an existing certificate
        $sql = "
            SELECT a.attendance_id, a.user_id, u.name AS student_name
            FROM attendance a
            JOIN users u ON a.user_id = u.user_id
            LEFT JOIN event_certificates c ON (a.event_id = c.event_id AND a.user_id = c.user_id)
            WHERE a.event_id = ? AND a.attendance_status = 'present' AND c.certificate_id IS NULL
        ";

        $params = [$eventId];
        if (!empty($targetUserIds)) {
            $placeholders = implode(',', array_fill(0, count($targetUserIds), '?'));
            $sql .= " AND a.user_id IN ($placeholders)";
            foreach ($targetUserIds as $tid) {
                $params[] = (int)$tid;
            }
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $totalEligible = count($candidates);
        $issuedCount = 0;
        $skippedCount = 0;
        $issuedCerts = [];

        $pdo->beginTransaction();
        try {
            foreach ($candidates as $cand) {
                $userId = (int)$cand['user_id'];
                $attId = (int)$cand['attendance_id'];

                // Check again with FOR UPDATE lock
                $checkStmt = $pdo->prepare("SELECT certificate_id FROM event_certificates WHERE event_id = ? AND user_id = ? FOR UPDATE");
                $checkStmt->execute([$eventId, $userId]);
                if ($checkStmt->fetch()) {
                    $skippedCount++;
                    continue;
                }

                $certNumber = self::generateCertificateNumber();
                $token = self::generateVerificationToken();
                $tokenHash = self::hashVerificationToken($token);
                $issueDate = date('Y-m-d');

                $insStmt = $pdo->prepare("
                    INSERT INTO event_certificates (
                        event_id, user_id, attendance_id, certificate_number, certificate_type,
                        recipient_name_snapshot, event_name_snapshot, issue_date,
                        verification_token_hash, status, issued_by, created_at
                    ) VALUES (?, ?, ?, ?, 'participation', ?, ?, ?, ?, 'issued', ?, NOW())
                ");

                $insStmt->execute([
                    $eventId,
                    $userId,
                    $attId,
                    $certNumber,
                    $cand['student_name'],
                    $event['title'],
                    $issueDate,
                    $tokenHash,
                    $issuedBy
                ]);

                $certId = (int)$pdo->lastInsertId();

                NotificationHelper::createNotification(
                    $pdo,
                    $userId,
                    'Certificate Issued! 🎓',
                    "Your official Certificate of Participation for \"{$event['title']}\" has been issued. View and download it in your Vault.",
                    'certificate',
                    $eventId
                );

                $issuedCount++;
                $issuedCerts[] = [
                    'certificate_id' => $certId,
                    'certificate_number' => $certNumber,
                    'user_id' => $userId,
                    'student_name' => $cand['student_name'],
                ];
            }

            $pdo->commit();

            return [
                'event_id' => $eventId,
                'event_title' => $event['title'],
                'total_eligible' => $totalEligible,
                'issued_count' => $issuedCount,
                'skipped_count' => $skippedCount,
                'certificates' => $issuedCerts,
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Revoke a certificate with mandatory reason and preservation of audit trail
     */
    public static function revokeCertificate(
        PDO $pdo,
        int $certificateId,
        int $revokedBy,
        string $revokedByRole,
        string $reason
    ): array {
        $trimmedReason = trim($reason);
        if (strlen($trimmedReason) < 3) {
            throw new RuntimeException("A valid revocation reason (minimum 3 characters) is required.", 400);
        }

        $stmt = $pdo->prepare("
            SELECT c.*, e.organizer_id, e.title AS event_title 
            FROM event_certificates c
            JOIN events e ON c.event_id = e.event_id
            WHERE c.certificate_id = ?
        ");
        $stmt->execute([$certificateId]);
        $cert = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$cert) {
            throw new RuntimeException("Certificate #$certificateId not found.", 404);
        }

        if (strtolower($revokedByRole) !== 'admin' && (int)$cert['organizer_id'] !== $revokedBy) {
            throw new RuntimeException("Access denied: You can only revoke certificates for your own events.", 403);
        }

        if ($cert['status'] === 'revoked') {
            throw new RuntimeException("Certificate #{$cert['certificate_number']} is already revoked.", 400);
        }

        $upStmt = $pdo->prepare("
            UPDATE event_certificates 
            SET status = 'revoked', 
                revoked_at = NOW(), 
                revoked_by = ?, 
                revocation_reason = ? 
            WHERE certificate_id = ?
        ");
        $upStmt->execute([$revokedBy, $trimmedReason, $certificateId]);

        // Dispatch in-app alert to student
        NotificationHelper::createNotification(
            $pdo,
            (int)$cert['user_id'],
            'Certificate Revoked ⚠️',
            "Your Certificate {$cert['certificate_number']} for \"{$cert['event_title']}\" has been revoked. Reason: $trimmedReason",
            'certificate_revoked',
            (int)$cert['event_id']
        );

        return [
            'certificate_id' => $certificateId,
            'certificate_number' => $cert['certificate_number'],
            'status' => 'revoked',
            'revocation_reason' => $trimmedReason,
            'revoked_at' => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * Public verification of a certificate token
     */
    public static function verifyCertificateToken(PDO $pdo, string $token): array
    {
        $token = trim($token);
        if (empty($token)) {
            return [
                'valid' => false,
                'status' => 'invalid',
                'message' => 'Verification token is empty.',
            ];
        }

        $tokenHash = self::hashVerificationToken($token);

        $stmt = $pdo->prepare("
            SELECT 
                c.certificate_number,
                c.certificate_type,
                c.recipient_name_snapshot,
                c.event_name_snapshot,
                c.issue_date,
                c.status,
                c.revocation_reason,
                c.revoked_at,
                c.created_at,
                e.venue,
                e.start_time,
                e.end_time,
                e.department,
                u.name AS organizer_name
            FROM event_certificates c
            JOIN events e ON c.event_id = e.event_id
            JOIN users u ON e.organizer_id = u.user_id
            WHERE c.verification_token_hash = ?
        ");
        $stmt->execute([$tokenHash]);
        $cert = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$cert) {
            return [
                'valid' => false,
                'status' => 'invalid',
                'message' => 'Certificate verification token is invalid. No authentic record found.',
            ];
        }

        if ($cert['status'] === 'revoked') {
            return [
                'valid' => false,
                'status' => 'revoked',
                'certificate_number' => $cert['certificate_number'],
                'recipient_name' => $cert['recipient_name_snapshot'],
                'event_name' => $cert['event_name_snapshot'],
                'issue_date' => $cert['issue_date'],
                'revoked_at' => $cert['revoked_at'],
                'revocation_reason' => $cert['revocation_reason'],
                'message' => 'This certificate has been officially revoked by the issuing authority.',
            ];
        }

        return [
            'valid' => true,
            'status' => 'issued',
            'certificate_number' => $cert['certificate_number'],
            'certificate_type' => ucfirst($cert['certificate_type']),
            'recipient_name' => $cert['recipient_name_snapshot'],
            'event_name' => $cert['event_name_snapshot'],
            'issue_date' => $cert['issue_date'],
            'issuing_authority' => 'EventEase Academic Partner',
            'organizer_name' => $cert['organizer_name'],
            'department' => $cert['department'] ?? 'Campus Community',
            'venue' => $cert['venue'],
            'event_date' => date('d M Y', strtotime($cert['start_time'])),
            'message' => 'This certificate is verified and authentic.',
        ];
    }

    /**
     * Retrieve student's certificates for Certificate Vault
     */
    public static function getStudentCertificates(PDO $pdo, int $userId): array
    {
        $stmt = $pdo->prepare("
            SELECT 
                c.certificate_id,
                c.certificate_number,
                c.certificate_type,
                c.recipient_name_snapshot,
                c.event_name_snapshot,
                c.issue_date,
                c.status,
                c.revocation_reason,
                c.revoked_at,
                c.created_at,
                e.event_id,
                e.venue,
                e.start_time,
                e.end_time,
                e.department,
                cat.category_name
            FROM event_certificates c
            JOIN events e ON c.event_id = e.event_id
            LEFT JOIN categories cat ON e.category_id = cat.category_id
            WHERE c.user_id = ?
            ORDER BY c.issue_date DESC, c.created_at DESC
        ");
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $total = count($rows);
        $active = 0;
        $revoked = 0;

        foreach ($rows as &$r) {
            $r['certificate_id'] = (int)$r['certificate_id'];
            $r['event_id'] = (int)$r['event_id'];
            $r['is_active'] = ($r['status'] === 'issued');
            if ($r['is_active']) {
                $active++;
            } else {
                $revoked++;
            }
        }

        return [
            'total_certificates' => $total,
            'active_certificates' => $active,
            'revoked_certificates' => $revoked,
            'certificates' => $rows,
        ];
    }

    /**
     * Retrieve specific certificate details with authorization check
     */
    public static function getCertificateDetails(PDO $pdo, int $certificateId, int $requesterId, string $requesterRole): array
    {
        $stmt = $pdo->prepare("
            SELECT 
                c.*,
                e.title AS event_title,
                e.start_time,
                e.end_time,
                e.venue,
                e.department,
                e.organizer_id,
                u.name AS organizer_name,
                s.email AS student_email,
                s.department AS student_department
            FROM event_certificates c
            JOIN events e ON c.event_id = e.event_id
            JOIN users u ON e.organizer_id = u.user_id
            JOIN users s ON c.user_id = s.user_id
            WHERE c.certificate_id = ?
        ");
        $stmt->execute([$certificateId]);
        $cert = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$cert) {
            throw new RuntimeException("Certificate #$certificateId not found.", 404);
        }

        $role = strtolower($requesterRole);
        $isOwner = ((int)$cert['user_id'] === $requesterId);
        $isOrganizer = ((int)$cert['organizer_id'] === $requesterId);
        $isAdmin = ($role === 'admin');

        if (!$isOwner && !$isOrganizer && !$isAdmin) {
            throw new RuntimeException("Access denied: You do not have permission to view this certificate.", 403);
        }

        return $cert;
    }

    /**
     * Generate pure server-side PDF certificate using FPDF and vector QR code
     */
    public static function generateCertificatePdf(PDO $pdo, int $certificateId, int $requesterId, string $requesterRole): string
    {
        $cert = self::getCertificateDetails($pdo, $certificateId, $requesterId, $requesterRole);

        // Verification URL
        // In local/production, this routes to public verify endpoint
        $verifyUrl = "http://localhost/eventease_api/api/certificates/verify.php?token=" . urlencode($cert['verification_token_hash']);

        // Generate vector QR Matrix
        $qrcode = new QRCode();
        $matrix = $qrcode->getQRMatrix($verifyUrl);
        $matrixSize = $matrix->getSize();

        // Initialize FPDF Landscape A4 (297mm x 210mm)
        $pdf = new FPDF('L', 'mm', 'A4');
        $pdf->SetAutoPageBreak(false);
        $pdf->AddPage();

        // 1. Background fill
        $pdf->SetFillColor(250, 252, 255);
        $pdf->Rect(0, 0, 297, 210, 'F');

        // 2. Double Border Design
        // Outer dark navy border
        $pdf->SetDrawColor(26, 42, 68);
        $pdf->SetLineWidth(2.5);
        $pdf->Rect(8, 8, 281, 194);

        // Inner gold/emerald decorative border
        $pdf->SetDrawColor(183, 243, 107); // EventEase Accent Lime/Gold
        $pdf->SetLineWidth(0.8);
        $pdf->Rect(12, 12, 273, 186);

        // Corner decorative accents
        $pdf->SetDrawColor(99, 214, 195); // EventEase Teal
        $pdf->SetLineWidth(1.5);
        // Top-Left corner
        $pdf->Line(14, 14, 28, 14);
        $pdf->Line(14, 14, 14, 28);
        // Top-Right corner
        $pdf->Line(283, 14, 269, 14);
        $pdf->Line(283, 14, 283, 28);
        // Bottom-Left corner
        $pdf->Line(14, 196, 28, 196);
        $pdf->Line(14, 196, 14, 182);
        // Bottom-Right corner
        $pdf->Line(283, 196, 269, 196);
        $pdf->Line(283, 196, 283, 182);

        // Watermark if revoked
        if ($cert['status'] === 'revoked') {
            $pdf->SetTextColor(230, 200, 200);
            $pdf->SetFont('Arial', 'B', 48);
            $pdf->SetXY(30, 85);
            $pdf->Cell(237, 25, 'REVOKED CERTIFICATE', 0, 0, 'C');
        }

        // 3. Institution / Brand Header
        $pdf->SetTextColor(70, 85, 110);
        $pdf->SetFont('Arial', 'B', 12);
        $pdf->SetXY(20, 22);
        $pdf->Cell(257, 7, 'EVENTEASE CAMPUS EXCELLENCE INITIATIVE', 0, 1, 'C');

        $pdf->SetFont('Arial', '', 9);
        $pdf->SetTextColor(110, 125, 145);
        $pdf->Cell(257, 5, 'OFFICIAL VERIFIED RECORD OF ACADEMIC PARTICIPATION', 0, 1, 'C');

        // 4. Main Certificate Heading
        $pdf->Ln(5);
        $pdf->SetTextColor(20, 35, 60);
        $pdf->SetFont('Arial', 'B', 28);
        $title = strtoupper($cert['certificate_type'] === 'participation' ? 'Certificate of Participation' : 'Certificate of Merit');
        $pdf->Cell(257, 12, $title, 0, 1, 'C');

        // 5. Presentation line
        $pdf->Ln(4);
        $pdf->SetFont('Arial', 'I', 13);
        $pdf->SetTextColor(90, 105, 125);
        $pdf->Cell(257, 7, 'This credential is proudly awarded to', 0, 1, 'C');

        // 6. Recipient Name Snapshot
        $pdf->Ln(3);
        $pdf->SetFont('Arial', 'B', 22);
        $pdf->SetTextColor(16, 27, 45); // Deep primary
        $pdf->Cell(257, 10, $cert['recipient_name_snapshot'], 0, 1, 'C');

        // Underline under recipient name
        $nameWidth = $pdf->GetStringWidth($cert['recipient_name_snapshot']);
        $lineStart = 148.5 - ($nameWidth / 2) - 10;
        $lineEnd = 148.5 + ($nameWidth / 2) + 10;
        $pdf->SetDrawColor(99, 214, 195);
        $pdf->SetLineWidth(0.6);
        $pdf->Line(max(50, $lineStart), 93, min(247, $lineEnd), 93);

        // 7. Commendation description
        $pdf->Ln(5);
        $pdf->SetFont('Arial', '', 12);
        $pdf->SetTextColor(70, 85, 110);
        $pdf->Cell(257, 7, 'for verified attendance and active participation in the academic event', 0, 1, 'C');

        // 8. Event Title Snapshot
        $pdf->Ln(2);
        $pdf->SetFont('Arial', 'B', 18);
        $pdf->SetTextColor(30, 80, 140);
        $pdf->Cell(257, 9, '"' . $cert['event_name_snapshot'] . '"', 0, 1, 'C');

        // 9. Event Details Line (Date, Venue, Department)
        $pdf->Ln(3);
        $pdf->SetFont('Arial', '', 10);
        $pdf->SetTextColor(100, 115, 135);
        $eventDate = date('F d, Y', strtotime($cert['start_time']));
        $detailsText = "Held on {$eventDate}  |  Venue: {$cert['venue']}  |  Department: {$cert['department']}";
        $pdf->Cell(257, 6, $detailsText, 0, 1, 'C');

        // 10. Footer Section: Signatures & QR Code
        $footerY = 142;

        // Left signature block: Issuing Authority
        $pdf->SetDrawColor(180, 195, 210);
        $pdf->SetLineWidth(0.4);
        $pdf->Line(28, $footerY + 22, 98, $footerY + 22);

        $pdf->SetFont('Arial', 'B', 10);
        $pdf->SetTextColor(30, 45, 65);
        $pdf->SetXY(28, $footerY + 24);
        $pdf->Cell(70, 5, $cert['organizer_name'], 0, 1, 'C');

        $pdf->SetFont('Arial', '', 8);
        $pdf->SetTextColor(110, 125, 145);
        $pdf->SetX(28);
        $pdf->Cell(70, 4, 'Event Organizer / Convener', 0, 1, 'C');

        // Center block: Certificate ID & Issue Date
        $pdf->SetXY(105, $footerY + 12);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetTextColor(40, 55, 80);
        $pdf->Cell(87, 5, "Certificate ID: " . $cert['certificate_number'], 0, 1, 'C');

        $pdf->SetX(105);
        $pdf->SetFont('Arial', '', 8);
        $pdf->SetTextColor(100, 115, 135);
        $formattedIssueDate = date('d M Y', strtotime($cert['issue_date']));
        $pdf->Cell(87, 4, "Issued: {$formattedIssueDate}", 0, 1, 'C');

        $pdf->SetX(105);
        $pdf->Cell(87, 4, "Security Status: " . strtoupper($cert['status']), 0, 1, 'C');

        // Right block: Vector QR Code
        $qrTargetMm = 28;
        $qrStartX = 238;
        $qrStartY = $footerY + 2;
        $moduleSize = $qrTargetMm / $matrixSize;

        // QR Background box
        $pdf->SetFillColor(255, 255, 255);
        $pdf->SetDrawColor(200, 215, 230);
        $pdf->SetLineWidth(0.3);
        $pdf->Rect($qrStartX - 2, $qrStartY - 2, $qrTargetMm + 4, $qrTargetMm + 4, 'FD');

        // Draw pure vector QR modules
        $pdf->SetFillColor(20, 35, 60);
        for ($r = 0; $r < $matrixSize; $r++) {
            for ($c = 0; $c < $matrixSize; $c++) {
                if ($matrix->check($c, $r)) {
                    $pdf->Rect($qrStartX + ($c * $moduleSize), $qrStartY + ($r * $moduleSize), $moduleSize, $moduleSize, 'F');
                }
            }
        }

        // Caption under QR
        $pdf->SetFont('Arial', 'B', 7);
        $pdf->SetTextColor(80, 95, 120);
        $pdf->SetXY(225, $qrStartY + $qrTargetMm + 3);
        $pdf->Cell(54, 4, 'Scan to Verify Authenticity', 0, 1, 'C');

        return $pdf->Output('S');
    }
}

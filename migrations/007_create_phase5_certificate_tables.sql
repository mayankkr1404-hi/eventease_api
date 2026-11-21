-- =========================================================
-- EVENTEASE PHASE 5: DIGITAL CERTIFICATE VAULT MIGRATION
-- Migration: 007_create_phase5_certificate_tables.sql
-- Description: Creates event_certificates and certificate_templates tables
-- =========================================================

-- 1. Certificate Templates Table
CREATE TABLE IF NOT EXISTS certificate_templates (
    template_id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    template_type ENUM('participation', 'merit', 'speaker', 'organizer') NOT NULL DEFAULT 'participation',
    title VARCHAR(200) NOT NULL DEFAULT 'Certificate of Participation',
    subtitle VARCHAR(255) NOT NULL DEFAULT 'This is proudly presented to',
    body_text TEXT NOT NULL,
    border_style VARCHAR(50) NOT NULL DEFAULT 'classic_gold',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_template_type (template_type),
    INDEX idx_template_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Seed Default Participation Template
INSERT INTO certificate_templates (name, template_type, title, subtitle, body_text, border_style, is_active)
SELECT 'Default Participation Template', 'participation', 'Certificate of Participation', 
       'This is proudly presented to', 
       'for verified attendance, active participation, and meritorious contribution to the academic campus event',
       'classic_gold', 1
WHERE NOT EXISTS (
    SELECT 1 FROM certificate_templates WHERE template_type = 'participation' LIMIT 1
);

-- 3. Event Certificates Table
CREATE TABLE IF NOT EXISTS event_certificates (
    certificate_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    event_id INT NOT NULL,
    user_id INT NOT NULL,
    attendance_id INT NOT NULL,
    certificate_number VARCHAR(64) NOT NULL,
    certificate_type ENUM('participation', 'merit', 'speaker', 'organizer') NOT NULL DEFAULT 'participation',
    recipient_name_snapshot VARCHAR(255) NOT NULL,
    event_name_snapshot VARCHAR(255) NOT NULL,
    issue_date DATE NOT NULL,
    verification_token_hash CHAR(64) NOT NULL,
    status ENUM('issued', 'revoked') NOT NULL DEFAULT 'issued',
    issued_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    revoked_at DATETIME NULL DEFAULT NULL,
    revoked_by INT NULL DEFAULT NULL,
    revocation_reason TEXT NULL DEFAULT NULL,
    
    -- Unique Constraints
    UNIQUE KEY uk_cert_number (certificate_number),
    UNIQUE KEY uk_token_hash (verification_token_hash),
    UNIQUE KEY uk_user_event_cert (user_id, event_id),
    
    -- Foreign Keys
    CONSTRAINT fk_cert_event FOREIGN KEY (event_id) REFERENCES events(event_id) ON DELETE CASCADE,
    CONSTRAINT fk_cert_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_cert_attendance FOREIGN KEY (attendance_id) REFERENCES attendance(attendance_id) ON DELETE CASCADE,
    CONSTRAINT fk_cert_issued_by FOREIGN KEY (issued_by) REFERENCES users(user_id) ON DELETE RESTRICT,
    CONSTRAINT fk_cert_revoked_by FOREIGN KEY (revoked_by) REFERENCES users(user_id) ON DELETE SET NULL,

    -- Indexes
    INDEX idx_cert_student (user_id),
    INDEX idx_cert_event (event_id),
    INDEX idx_cert_status (status),
    INDEX idx_cert_attendance (attendance_id),
    INDEX idx_cert_issue_date (issue_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

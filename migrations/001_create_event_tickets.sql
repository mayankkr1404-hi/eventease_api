-- EventEase Database Migration: 001_create_event_tickets.sql
-- Description: Additive migration creating event_tickets and ticket_scan_logs tables.
-- Direction: UP (Additive)

CREATE TABLE IF NOT EXISTS event_tickets (
    ticket_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    registration_id INT NOT NULL,
    event_id INT NOT NULL,
    user_id INT NOT NULL,
    ticket_number VARCHAR(50) NOT NULL UNIQUE,
    ticket_hash VARCHAR(64) NOT NULL UNIQUE,
    ticket_code VARCHAR(20) NOT NULL UNIQUE,
    status ENUM('active', 'checked_in', 'expired', 'revoked') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,
    checked_in_at DATETIME NULL,
    checked_in_by INT NULL,
    revoked_at DATETIME NULL,
    revoked_reason VARCHAR(255) NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_event_user (event_id, user_id),
    INDEX idx_ticket_status (status),
    INDEX idx_ticket_code (ticket_code),
    CONSTRAINT fk_tickets_registration FOREIGN KEY (registration_id) REFERENCES registrations(registration_id) ON DELETE RESTRICT,
    CONSTRAINT fk_tickets_event FOREIGN KEY (event_id) REFERENCES events(event_id) ON DELETE RESTRICT,
    CONSTRAINT fk_tickets_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE RESTRICT,
    CONSTRAINT fk_tickets_checked_in_by FOREIGN KEY (checked_in_by) REFERENCES users(user_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_scan_logs (
    log_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    scanner_user_id INT NOT NULL,
    event_id INT NOT NULL,
    attempted_code_hash VARCHAR(64) NULL,
    scan_result ENUM('success', 'duplicate', 'invalid', 'expired', 'revoked', 'wrong_event', 'unauthorized') NOT NULL,
    ip_address VARCHAR(45) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_scanner_window (scanner_user_id, created_at),
    INDEX idx_ip_window (ip_address, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- EventEase Phase 4 Migration 006
-- Live Event Mode: Live Sessions, Announcements, and Schedule Items

-- 1. Create Event Live Sessions Table (One state record per event)
CREATE TABLE IF NOT EXISTS event_live_sessions (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    event_id INT NOT NULL UNIQUE,
    started_by INT NOT NULL,
    status ENUM('not_started', 'live', 'paused', 'ended') NOT NULL DEFAULT 'not_started',
    started_at DATETIME NULL,
    paused_at DATETIME NULL,
    resumed_at DATETIME NULL,
    ended_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_live_event FOREIGN KEY (event_id) REFERENCES events(event_id) ON DELETE CASCADE,
    CONSTRAINT fk_live_starter FOREIGN KEY (started_by) REFERENCES users(user_id) ON DELETE CASCADE,
    INDEX idx_live_status (event_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Create Event Announcements Table
CREATE TABLE IF NOT EXISTS event_announcements (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    event_id INT NOT NULL,
    organizer_id INT NOT NULL,
    title VARCHAR(200) NOT NULL,
    message TEXT NOT NULL,
    announcement_type ENUM('general', 'important', 'schedule_update', 'venue_change', 'emergency') NOT NULL DEFAULT 'general',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    published_at DATETIME NOT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_announcement_event FOREIGN KEY (event_id) REFERENCES events(event_id) ON DELETE CASCADE,
    CONSTRAINT fk_announcement_org FOREIGN KEY (organizer_id) REFERENCES users(user_id) ON DELETE CASCADE,
    INDEX idx_announcement_event (event_id, is_active, published_at),
    INDEX idx_announcement_type (announcement_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Create Event Schedule Items Table
CREATE TABLE IF NOT EXISTS event_schedule_items (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    event_id INT NOT NULL,
    title VARCHAR(200) NOT NULL,
    description TEXT NULL,
    venue VARCHAR(200) NULL,
    start_at DATETIME NOT NULL,
    end_at DATETIME NOT NULL,
    display_order INT NOT NULL DEFAULT 0,
    status ENUM('upcoming', 'ongoing', 'completed', 'cancelled') NOT NULL DEFAULT 'upcoming',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_schedule_event FOREIGN KEY (event_id) REFERENCES events(event_id) ON DELETE CASCADE,
    INDEX idx_schedule_event (event_id, display_order, start_at),
    INDEX idx_schedule_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

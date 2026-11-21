-- EventEase Phase 2 Migration 004
-- Campus XP System, Achievements, Waitlist State Machine Enhancements, and In-App Notifications

-- 1. Create XP Transactions Ledger (Immutable)
CREATE TABLE IF NOT EXISTS xp_transactions (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    event_id INT NULL,
    activity_type VARCHAR(50) NOT NULL,
    xp_amount INT NOT NULL,
    idempotency_key VARCHAR(100) NOT NULL UNIQUE,
    description VARCHAR(255) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_xp_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_xp_event FOREIGN KEY (event_id) REFERENCES events(event_id) ON DELETE SET NULL,
    INDEX idx_xp_user (user_id, created_at),
    INDEX idx_xp_activity (activity_type),
    INDEX idx_xp_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Create Achievements Table
CREATE TABLE IF NOT EXISTS achievements (
    achievement_id INT AUTO_INCREMENT PRIMARY KEY,
    achievement_code VARCHAR(50) NOT NULL UNIQUE,
    title VARCHAR(100) NOT NULL,
    description VARCHAR(255) NOT NULL,
    icon VARCHAR(50) NOT NULL,
    xp_reward INT NOT NULL DEFAULT 0,
    criteria_type VARCHAR(50) NOT NULL,
    criteria_value INT NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ach_code (achievement_code),
    INDEX idx_ach_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Create User Achievements Table
CREATE TABLE IF NOT EXISTS user_achievements (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    achievement_id INT NOT NULL,
    unlocked_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    xp_awarded INT NOT NULL DEFAULT 0,
    CONSTRAINT fk_user_ach_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_user_ach_def FOREIGN KEY (achievement_id) REFERENCES achievements(achievement_id) ON DELETE CASCADE,
    UNIQUE KEY uq_user_achievement (user_id, achievement_id),
    INDEX idx_user_ach_time (user_id, unlocked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Seed Initial Core Achievements
INSERT IGNORE INTO achievements 
(achievement_code, title, description, icon, xp_reward, criteria_type, criteria_value, is_active)
VALUES
('first_steps', 'First Steps', 'Attend your first campus event', 'flag', 50, 'events_attended', 1, 1),
('event_explorer', 'Event Explorer', 'Attend 5 campus events', 'explore', 100, 'events_attended', 5, 1),
('campus_enthusiast', 'Campus Enthusiast', 'Attend 10 campus events', 'star', 200, 'events_attended', 10, 1),
('feedback_champion', 'Feedback Champion', 'Submit 5 helpful event reviews', 'reviews', 150, 'feedback_submitted', 5, 1),
('campus_legend', 'Campus Legend', 'Attend 25 campus events', 'workspace_premium', 500, 'events_attended', 25, 1);

-- 5. Create In-App Notifications Table
CREATE TABLE IF NOT EXISTS in_app_notifications (
    notification_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    title VARCHAR(150) NOT NULL,
    message TEXT NOT NULL,
    type VARCHAR(50) NOT NULL,
    related_event_id INT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_notif_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_notif_event FOREIGN KEY (related_event_id) REFERENCES events(event_id) ON DELETE SET NULL,
    INDEX idx_notif_user (user_id, is_read, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

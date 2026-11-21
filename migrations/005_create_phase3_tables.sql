-- EventEase Phase 3 Migration 005
-- Digital Campus Passport, Digital Event Stamps, and Secure Passport Sharing

-- 1. Create Campus Passports Table (One per student)
CREATE TABLE IF NOT EXISTS campus_passports (
    passport_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL UNIQUE,
    passport_number VARCHAR(30) NOT NULL UNIQUE,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_passport_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    INDEX idx_passport_user (user_id),
    INDEX idx_passport_number (passport_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Create Passport Stamps Table (Verified event participation stamps)
CREATE TABLE IF NOT EXISTS passport_stamps (
    stamp_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    passport_id BIGINT NOT NULL,
    event_id INT NOT NULL,
    attendance_id INT NOT NULL UNIQUE,
    stamp_type VARCHAR(50) NOT NULL DEFAULT 'standard',
    stamp_title VARCHAR(200) NOT NULL,
    stamp_description VARCHAR(255) NULL,
    earned_at DATETIME NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_stamp_passport FOREIGN KEY (passport_id) REFERENCES campus_passports(passport_id) ON DELETE CASCADE,
    CONSTRAINT fk_stamp_event FOREIGN KEY (event_id) REFERENCES events(event_id) ON DELETE CASCADE,
    CONSTRAINT fk_stamp_attendance FOREIGN KEY (attendance_id) REFERENCES attendance(attendance_id) ON DELETE CASCADE,
    UNIQUE KEY uq_passport_event (passport_id, event_id),
    INDEX idx_stamp_passport (passport_id, earned_at),
    INDEX idx_stamp_type (stamp_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Create Passport Shares Table (Controlled public sharing)
CREATE TABLE IF NOT EXISTS passport_shares (
    share_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    passport_id BIGINT NOT NULL,
    share_token_hash VARCHAR(64) NOT NULL UNIQUE,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    expires_at DATETIME NULL,
    revoked_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_share_passport FOREIGN KEY (passport_id) REFERENCES campus_passports(passport_id) ON DELETE CASCADE,
    INDEX idx_share_token (share_token_hash, is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Seed Additional Diverse Campus Categories
INSERT IGNORE INTO categories (category_name, description) VALUES
('Workshop', 'Hands-on practical workshops, bootcamps and skill building'),
('Cultural', 'Music, dance, drama, art and literary cultural events'),
('Sports', 'Athletics, tournaments, team sports and fitness'),
('Seminar', 'Guest lectures, research seminars and panel discussions'),
('Competition', 'Hackathons, coding contests, quizzes and sports cups'),
('Club Activity', 'Student club meetups, community sessions and showcases'),
('Other', 'General campus gatherings and special events');

-- 5. Seed Additional Campus Passport Milestones in Achievements
INSERT IGNORE INTO achievements 
(achievement_code, title, description, icon, xp_reward, criteria_type, criteria_value, is_active)
VALUES
('category_explorer', 'Category Explorer', 'Explore 3 distinct event categories in your passport', 'category', 150, 'categories_explored', 3, 1),
('campus_traveler', 'Campus Traveler', 'Attend events hosted by 2 different departments', 'flight_takeoff', 150, 'departments_explored', 2, 1);

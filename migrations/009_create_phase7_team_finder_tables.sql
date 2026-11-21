-- =========================================================
-- EVENTEASE PHASE 7: EVENT NETWORKING & TEAM FINDER MIGRATION
-- Migration: 009_create_phase7_team_finder_tables.sql
-- =========================================================

-- 1. Student Skill & Networking Profiles
CREATE TABLE IF NOT EXISTS student_skill_profiles (
    profile_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL UNIQUE,
    skills TEXT NULL,
    interests TEXT NULL,
    bio TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_ssp_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    INDEX idx_ssp_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Event Teams Table
CREATE TABLE IF NOT EXISTS event_teams (
    team_id INT AUTO_INCREMENT PRIMARY KEY,
    event_id INT NOT NULL,
    leader_id INT NOT NULL,
    team_name VARCHAR(150) NOT NULL,
    description TEXT NULL,
    required_skills TEXT NULL,
    max_members INT NOT NULL DEFAULT 4,
    team_status ENUM('recruiting', 'full', 'closed') NOT NULL DEFAULT 'recruiting',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_team_event FOREIGN KEY (event_id) REFERENCES events(event_id) ON DELETE CASCADE,
    CONSTRAINT fk_team_leader FOREIGN KEY (leader_id) REFERENCES users(user_id) ON DELETE CASCADE,
    INDEX idx_team_event (event_id),
    INDEX idx_team_leader (leader_id),
    INDEX idx_team_status (team_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Event Team Members Table
CREATE TABLE IF NOT EXISTS event_team_members (
    membership_id INT AUTO_INCREMENT PRIMARY KEY,
    team_id INT NOT NULL,
    event_id INT NOT NULL,
    user_id INT NOT NULL,
    membership_role ENUM('leader', 'member') NOT NULL DEFAULT 'member',
    membership_status ENUM('active', 'removed', 'left') NOT NULL DEFAULT 'active',
    joined_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_mem_team FOREIGN KEY (team_id) REFERENCES event_teams(team_id) ON DELETE CASCADE,
    CONSTRAINT fk_mem_event FOREIGN KEY (event_id) REFERENCES events(event_id) ON DELETE CASCADE,
    CONSTRAINT fk_mem_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    INDEX idx_mem_team (team_id),
    INDEX idx_mem_event (event_id),
    INDEX idx_mem_user (user_id),
    INDEX idx_mem_status (membership_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Event Team Requests & Invitations Table
CREATE TABLE IF NOT EXISTS event_team_requests (
    request_id INT AUTO_INCREMENT PRIMARY KEY,
    team_id INT NOT NULL,
    sender_id INT NOT NULL,
    receiver_id INT NOT NULL,
    request_type ENUM('join_request', 'invitation') NOT NULL,
    request_status ENUM('pending', 'accepted', 'rejected', 'cancelled') NOT NULL DEFAULT 'pending',
    message TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    responded_at DATETIME NULL DEFAULT NULL,
    CONSTRAINT fk_req_team FOREIGN KEY (team_id) REFERENCES event_teams(team_id) ON DELETE CASCADE,
    CONSTRAINT fk_req_sender FOREIGN KEY (sender_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_req_receiver FOREIGN KEY (receiver_id) REFERENCES users(user_id) ON DELETE CASCADE,
    INDEX idx_req_team (team_id),
    INDEX idx_req_sender (sender_id),
    INDEX idx_req_receiver (receiver_id),
    INDEX idx_req_status (request_status),
    INDEX idx_req_type (request_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

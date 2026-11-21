-- Phase 8: Campus Treasure Hunt Tables Migration
-- Migration 010

CREATE TABLE IF NOT EXISTS `treasure_hunts` (
    `hunt_id` INT AUTO_INCREMENT PRIMARY KEY,
    `event_id` INT NULL,
    `organizer_id` INT NOT NULL,
    `hunt_title` VARCHAR(150) NOT NULL,
    `description` TEXT NULL,
    `instructions` TEXT NULL,
    `start_time` DATETIME NOT NULL,
    `end_time` DATETIME NOT NULL,
    `max_participants` INT NOT NULL DEFAULT 100,
    `total_xp` INT NOT NULL DEFAULT 100,
    `completion_xp` INT NOT NULL DEFAULT 50,
    `hunt_status` ENUM('draft', 'published', 'active', 'paused', 'completed', 'cancelled') NOT NULL DEFAULT 'draft',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_hunt_status_time` (`hunt_status`, `start_time`, `end_time`),
    INDEX `idx_hunt_organizer` (`organizer_id`),
    INDEX `idx_hunt_event` (`event_id`),
    CONSTRAINT `fk_th_event` FOREIGN KEY (`event_id`) REFERENCES `events` (`event_id`) ON DELETE SET NULL,
    CONSTRAINT `fk_th_organizer` FOREIGN KEY (`organizer_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `treasure_hunt_clues` (
    `clue_id` INT AUTO_INCREMENT PRIMARY KEY,
    `hunt_id` INT NOT NULL,
    `clue_order` INT NOT NULL,
    `clue_title` VARCHAR(150) NOT NULL,
    `clue_description` TEXT NULL,
    `location_name` VARCHAR(150) NOT NULL,
    `location_instructions` TEXT NULL,
    `question` TEXT NOT NULL,
    `answer_hash` VARCHAR(64) NOT NULL,
    `answer_type` ENUM('text', 'numeric', 'multiple_choice') NOT NULL DEFAULT 'text',
    `options` JSON NULL,
    `xp_reward` INT NOT NULL DEFAULT 15,
    `is_final_clue` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_hunt_clue_order` (`hunt_id`, `clue_order`),
    INDEX `idx_clue_hunt` (`hunt_id`),
    CONSTRAINT `fk_th_clue_hunt` FOREIGN KEY (`hunt_id`) REFERENCES `treasure_hunts` (`hunt_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `treasure_hunt_participants` (
    `participant_id` INT AUTO_INCREMENT PRIMARY KEY,
    `hunt_id` INT NOT NULL,
    `user_id` INT NOT NULL,
    `current_clue_order` INT NOT NULL DEFAULT 1,
    `participant_status` ENUM('active', 'completed', 'abandoned') NOT NULL DEFAULT 'active',
    `started_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `completed_at` DATETIME NULL,
    `total_xp_earned` INT NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_hunt_user` (`hunt_id`, `user_id`),
    INDEX `idx_th_part_hunt_status` (`hunt_id`, `participant_status`),
    INDEX `idx_th_part_user` (`user_id`),
    CONSTRAINT `fk_th_part_hunt` FOREIGN KEY (`hunt_id`) REFERENCES `treasure_hunts` (`hunt_id`) ON DELETE CASCADE,
    CONSTRAINT `fk_th_part_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `treasure_hunt_submissions` (
    `submission_id` INT AUTO_INCREMENT PRIMARY KEY,
    `participant_id` INT NOT NULL,
    `clue_id` INT NOT NULL,
    `submitted_answer` VARCHAR(255) NOT NULL,
    `is_correct` TINYINT(1) NOT NULL DEFAULT 0,
    `attempt_number` INT NOT NULL DEFAULT 1,
    `submitted_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_th_sub_part_clue` (`participant_id`, `clue_id`),
    CONSTRAINT `fk_th_sub_part` FOREIGN KEY (`participant_id`) REFERENCES `treasure_hunt_participants` (`participant_id`) ON DELETE CASCADE,
    CONSTRAINT `fk_th_sub_clue` FOREIGN KEY (`clue_id`) REFERENCES `treasure_hunt_clues` (`clue_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

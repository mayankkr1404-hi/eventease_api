-- =========================================================
-- EVENTEASE PHASE 6: SMART EVENT RECOMMENDATIONS MIGRATION
-- Migration: 008_create_phase6_recommendation_tables.sql
-- Description: Creates student_event_preferences table
-- =========================================================

CREATE TABLE IF NOT EXISTS student_event_preferences (
    preference_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    category_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    -- Unique constraint: each student can select each category at most once
    UNIQUE KEY uk_user_category (user_id, category_id),

    -- Foreign Keys
    CONSTRAINT fk_pref_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_pref_category FOREIGN KEY (category_id) REFERENCES categories(category_id) ON DELETE CASCADE,

    -- Indexes
    INDEX idx_pref_user (user_id),
    INDEX idx_pref_cat (category_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

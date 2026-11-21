-- EventEase Phase 2 Rollback 004
-- Safely rolls back Phase 2 tables without dropping pre-existing core tables

-- Remove added waitlist columns
ALTER TABLE waitlist
DROP COLUMN IF EXISTS offer_token_hash,
DROP COLUMN IF EXISTS response_at,
DROP COLUMN IF EXISTS offer_expires_at,
DROP COLUMN IF EXISTS offered_at;

-- Revert waitlist status ENUM to original
ALTER TABLE waitlist 
MODIFY COLUMN status ENUM('waiting', 'promoted', 'cancelled') NOT NULL DEFAULT 'waiting';

-- Drop Phase 2 tables
DROP TABLE IF EXISTS in_app_notifications;
DROP TABLE IF EXISTS user_achievements;
DROP TABLE IF EXISTS achievements;
DROP TABLE IF EXISTS xp_transactions;

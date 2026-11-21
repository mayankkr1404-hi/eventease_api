-- =========================================================
-- EVENTEASE PHASE 9: DATABASE INTEGRITY & TEAM INVARIANT
-- Migration: 011_enforce_team_active_membership_unique.sql
-- =========================================================

-- Enforce the business invariant: A student can belong to at most ONE active team per event.
-- Uses a virtual generated column that computes '<event_id>:<user_id>' only when membership_status = 'active',
-- evaluating to NULL when membership_status is 'removed' or 'left' (allowing historical inactive records).
-- In MySQL 8.0 / InnoDB, UNIQUE constraints permit multiple NULL values while strictly enforcing uniqueness
-- for all non-NULL strings, preventing concurrent duplicate active memberships even under race conditions.

ALTER TABLE event_team_members
ADD COLUMN active_user_event VARCHAR(64) GENERATED ALWAYS AS (
    CASE WHEN membership_status = 'active' THEN CONCAT(event_id, ':', user_id) ELSE NULL END
) VIRTUAL,
ADD UNIQUE KEY uq_active_team_member (active_user_event);

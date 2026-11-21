-- =========================================================
-- EVENTEASE PHASE 9 ROLLBACK
-- Migration: rollback/011_rollback_team_active_membership_unique.sql
-- =========================================================

ALTER TABLE event_team_members
DROP KEY IF EXISTS uq_active_team_member,
DROP COLUMN IF EXISTS active_user_event;

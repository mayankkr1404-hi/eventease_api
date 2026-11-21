-- Rollback for Phase 8: Campus Treasure Hunt Tables
-- Migration 010 Rollback

DROP TABLE IF EXISTS `treasure_hunt_submissions`;
DROP TABLE IF EXISTS `treasure_hunt_participants`;
DROP TABLE IF EXISTS `treasure_hunt_clues`;
DROP TABLE IF EXISTS `treasure_hunts`;

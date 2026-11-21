-- EventEase Phase 3 Rollback 005
-- Rollback Digital Campus Passport, Digital Event Stamps, and Passport Shares

DROP TABLE IF EXISTS passport_shares;
DROP TABLE IF EXISTS passport_stamps;
DROP TABLE IF EXISTS campus_passports;
DELETE FROM achievements WHERE achievement_code IN ('category_explorer', 'campus_traveler');

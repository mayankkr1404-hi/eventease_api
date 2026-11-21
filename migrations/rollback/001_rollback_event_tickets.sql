-- EventEase Database Migration Rollback: 001_rollback_event_tickets.sql
-- Description: Rollback script dropping ticket_scan_logs and event_tickets tables.
-- Direction: DOWN (Rollback)

DROP TABLE IF EXISTS ticket_scan_logs;
DROP TABLE IF EXISTS event_tickets;

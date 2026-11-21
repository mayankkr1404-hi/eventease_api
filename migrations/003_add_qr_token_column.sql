-- EventEase Migration 003: Add persistent qr_token to event_tickets for retrieval stability
ALTER TABLE event_tickets 
ADD COLUMN qr_token TEXT NULL AFTER ticket_hash;

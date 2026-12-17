-- migrations/20261217_2230_contacts_location_changed_at.sql
-- Marks a client whose GPS pin was deleted or moved (modules/Clients/api/index.php), so the Rate Check's
-- "Check bookings" button (modules/Costing/) recalculates the km of that client's bookings and then clears the mark.
-- NULL = nothing to recheck. Additive only: one new nullable column. Safe to run more than once.
-- Until this has run, deleting or saving a pin works as before; only the mark is skipped (a warning in System Logs).
ALTER TABLE contacts
    ADD COLUMN IF NOT EXISTS location_changed_at DATETIME NULL;

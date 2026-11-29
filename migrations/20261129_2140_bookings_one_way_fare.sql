-- migrations/20261129_2140_bookings_one_way_fare.sql
-- Same-day round trip: keep the one-way fare the round-trip total was worked out from, so editing the booking
-- recalculates from the real fare instead of guessing. bookings.cost stays the total actually charged, so
-- invoices, Financials and WhatsApp messages are unchanged.
-- NULL for ordinary bookings, and for same-day round trips saved before this update (fare not known).
-- Purely additive. Safe to run twice.

ALTER TABLE bookings
    ADD COLUMN IF NOT EXISTS one_way_fare DECIMAL(10,2) NULL AFTER cost;

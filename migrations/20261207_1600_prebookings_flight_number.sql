-- migrations/20261207_1600_prebookings_flight_number.sql
-- Prebookings (tentative bookings) get a flight number, like a normal booking. It is carried over
-- to the booking when the prebooking is converted.
-- Additive only: one new empty column, nothing existing changes.
-- Run this BEFORE deploying the Prebookings add/edit pages, otherwise saving a prebooking shows an error.
-- Safe to run more than once.
ALTER TABLE prebookings
    ADD COLUMN IF NOT EXISTS flight_number VARCHAR(50) NULL DEFAULT NULL;

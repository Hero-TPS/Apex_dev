-- migrations/20261129_1930_destination_google_address.sql
-- Location Services → Destinations: keep the address Google matched each saved destination to, so a name that
-- sounds right but was found as a different place is visible on the page.
-- Purely additive: one new NULLable column, nothing existing is renamed or changed. Safe to run twice.
-- Filled by Check (the address Google found for the name) and by picking a Google suggestion (that place's address).

ALTER TABLE destinations
    ADD COLUMN IF NOT EXISTS google_address VARCHAR(255) NULL;

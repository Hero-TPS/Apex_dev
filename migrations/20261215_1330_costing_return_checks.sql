-- migrations/20261215_1330_costing_return_checks.sql
-- Rate Check (modules/Costing/): remembers the bookings you have looked at in "Possible return trips", so they leave
-- the list. verdict is 'return' (marked as a return trip there: round trip ticked, km doubled) or 'not_return'.
-- Nothing else reads this table. Additive only: one new table. Safe to run more than once.
-- Until this has run, the Rate Check shows a note in place of the list; the rest of the page works.
CREATE TABLE IF NOT EXISTS costing_return_checks (
    booking_id INT UNSIGNED NOT NULL PRIMARY KEY,
    verdict    VARCHAR(12) NOT NULL,
    checked_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

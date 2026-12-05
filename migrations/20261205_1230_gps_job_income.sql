-- migrations/20261205_1230_gps_job_income.sql
-- GPS Report: the income of one trip (a job from "Go to pickup" to "Drop off", for Uber or Apex), typed in by hand on
-- modules/GPS/report.php. It is used to work out profit per trip (income less fuel) and the day and week summaries.
-- go_event_id is the id of the job's "go to pickup" event in gps_events, which stays the same when times are corrected.
-- Nothing else reads this table. Additive only: one new table. Safe to run more than once.
-- Run this BEFORE deploying the new GPS Report, otherwise saving an income shows an error.
CREATE TABLE IF NOT EXISTS gps_job_income (
    go_event_id INT UNSIGNED NOT NULL PRIMARY KEY,
    amount      DECIMAL(10,2) NOT NULL,
    updated_at  DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

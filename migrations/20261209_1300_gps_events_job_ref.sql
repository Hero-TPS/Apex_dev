-- migrations/20261209_1300_gps_events_job_ref.sql
-- GPS log: pause and resume an Apex trip (modules/GPS/index.php).
-- A "pause_apex" or "resume_apex" event belongs to one Apex job. job_ref holds the id of that job's
-- go-to-pickup event, so several Apex trips can be paused at once and each one resumes as the same job.
-- Empty for every other event. Additive only: one new nullable column. Safe to run more than once.
-- Run this BEFORE deploying the pause buttons, otherwise Pause and Resume answer with an error.
ALTER TABLE gps_events
    ADD COLUMN IF NOT EXISTS job_ref INT UNSIGNED NULL DEFAULT NULL AFTER auto_for;

-- migrations/20261214_1400_gps_session_backups.sql
-- GPS: a backup of each session's buttons as they were logged, taken every time End logging is pressed (a later End,
-- after Undo, replaces it). The GPS Report's "Reset to backup" puts these buttons back, throwing away the corrections
-- made in the report. events holds the session's gps_events rows as JSON, with their own ids, so income typed for a
-- trip (gps_job_income, keyed by the go to pickup's id) still belongs to it after a reset.
-- Additive only: one new table. Safe to run more than once. Without it End logging still works, just without a backup.
CREATE TABLE IF NOT EXISTS gps_session_backups (
    session_id INT UNSIGNED NOT NULL PRIMARY KEY,
    started_at DATETIME NOT NULL,
    ended_at   DATETIME NOT NULL,
    events     MEDIUMTEXT NOT NULL,
    created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- migrations/20261203_1500_remove_traccar.sql
-- Removes the Traccar Client settings. GPS points now come only from GPSLogger CSV files (Services -> GPS inbox import
-- runs by itself on the GPS pages), so the "GPS Log" on/off switch and the "GPS Log Token" of the old Traccar endpoint
-- (services/api/gps_log.php, deleted) are no longer used. The gps_log table stays: it holds the imported points.
-- Only deletes two rows of system_variables. Safe to run more than once.
DELETE FROM system_variables WHERE name IN ('gps_log_enabled', 'gps_log_token');

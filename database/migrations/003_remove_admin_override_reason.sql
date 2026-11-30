-- Run after 002_add_admin_override_logs.sql to remove the retired reason field.
ALTER TABLE admin_override_logs
    DROP COLUMN reason;

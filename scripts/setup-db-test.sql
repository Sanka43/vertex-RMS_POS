-- Development only. Run after setup-db.sql (setup-db.ps1 does both). Safe to run again.
SELECT 'CREATE DATABASE rms_control_test OWNER rms_admin'
WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = 'rms_control_test') \gexec

REVOKE ALL ON DATABASE rms_control_test FROM PUBLIC;

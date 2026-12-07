-- Run as the PostgreSQL superuser through setup-db.ps1. Safe to run again.
SELECT format('CREATE ROLE rms_admin LOGIN CREATEDB CREATEROLE PASSWORD %L', :'pw')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'rms_admin') \gexec

ALTER ROLE rms_admin LOGIN CREATEDB CREATEROLE PASSWORD :'pw';

SELECT 'CREATE DATABASE rms_control OWNER rms_admin'
WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = 'rms_control') \gexec

SELECT 'CREATE DATABASE rms_control_test OWNER rms_admin'
WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = 'rms_control_test') \gexec

-- Tenant roles must not be able to reach the control plane.
REVOKE ALL ON DATABASE rms_control FROM PUBLIC;
REVOKE ALL ON DATABASE rms_control_test FROM PUBLIC;

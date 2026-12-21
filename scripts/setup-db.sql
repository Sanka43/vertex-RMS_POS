-- Run as the PostgreSQL superuser, through setup-db.ps1 (Windows) or deploy/postgres/init.sh (Docker).
-- Safe to run again. The test database is in setup-db-test.sql, so production never creates it.
SELECT format('CREATE ROLE rms_admin LOGIN CREATEDB CREATEROLE PASSWORD %L', :'pw')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'rms_admin') \gexec

ALTER ROLE rms_admin LOGIN CREATEDB CREATEROLE PASSWORD :'pw';

SELECT 'CREATE DATABASE rms_control OWNER rms_admin'
WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = 'rms_control') \gexec

-- Tenant roles must not be able to reach the control plane.
REVOKE ALL ON DATABASE rms_control FROM PUBLIC;

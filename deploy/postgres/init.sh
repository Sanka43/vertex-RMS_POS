#!/bin/bash
# Runs once, when the data volume is empty. Creates rms_admin (not a superuser) and rms_control.
# The password is read from the environment by psql, so it is never on a command line.
set -e
: "${RMS_DB_PASSWORD:?RMS_DB_PASSWORD is empty}"

psql -v ON_ERROR_STOP=1 --no-psqlrc --username "${POSTGRES_USER:-postgres}" --dbname postgres <<SQL
\getenv pw RMS_DB_PASSWORD
\i ${RMS_SETUP_SQL:-/rms/setup-db.sql}
SQL

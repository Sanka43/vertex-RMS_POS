#!/bin/sh
# Usage: rms-healthcheck fpm|reverb|db
set -eu

case "${1:-}" in
    fpm)
        SCRIPT_NAME=/fpm-ping SCRIPT_FILENAME=/fpm-ping REQUEST_METHOD=GET \
            cgi-fcgi -bind -connect 127.0.0.1:9000 | grep -q '^pong'
        ;;
    reverb)
        curl -fsS -o /dev/null --max-time 4 http://127.0.0.1:8080/up
        ;;
    db)
        # Worker and scheduler: Docker already watches the process; this proves it can reach its database.
        php -r 'new PDO(sprintf("pgsql:host=%s;port=%s;dbname=%s;connect_timeout=5", getenv("DB_HOST"), getenv("DB_PORT"), getenv("DB_DATABASE")), getenv("DB_USERNAME"), getenv("DB_PASSWORD"));'
        ;;
    *)
        echo 'Usage: rms-healthcheck fpm|reverb|db' >&2
        exit 2
        ;;
esac

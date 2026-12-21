#!/bin/sh
# Caches config and routes from this container's environment, then runs the command. Never migrates.
set -eu

cd /var/www/html

if [ -z "${APP_KEY:-}" ]; then
    echo 'APP_KEY is empty. Refusing to start.' >&2
    exit 1
fi

# To stderr, so commands such as rms:backup:status --json keep a clean stdout.
php artisan config:cache >&2
php artisan route:cache >&2

exec "$@"

#!/usr/bin/env bash
# First install on a new server. Usage: bash deploy/scripts/install.sh
set -Eeuo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

say 'Checking this server'
require_docker
command -v curl >/dev/null || die 'curl is not installed.'
require_env
take_lock
[ "$(stat -c %a "$ENV_FILE")" = 600 ] || die "Run: chmod 600 $ENV_FILE"

[ -z "$(docker ps -q --filter label=com.docker.compose.project=rms --filter label=com.docker.compose.service=api)" ] \
    || die 'RMS is already running here. Use upgrade.sh.'

version=$(env_get RMS_VERSION)
check_version "$version"
host=$(env_get PUBLIC_HOST)
[[ $host =~ ^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$ ]] || die 'PUBLIC_HOST must be a host name only, without https:// or a port.'
[ "$host" != rms.example.com ] || die 'PUBLIC_HOST still has the example value.'

for key in POSTGRES_SUPERUSER_PASSWORD DB_PASSWORD REVERB_APP_SECRET; do
    [[ $(env_get "$key") =~ ^[A-Za-z0-9]{32,}$ ]] || die "$key must be at least 32 letters and digits. Use: openssl rand -hex 32"
done
[[ $(env_get REVERB_APP_KEY) =~ ^[A-Za-z0-9]{16,}$ ]] || die 'REVERB_APP_KEY must be at least 16 letters and digits.'
[[ $(env_get REVERB_APP_ID) =~ ^[A-Za-z0-9_-]+$ ]] || die 'REVERB_APP_ID is empty or has unusual characters.'

backup_dir=$(env_get BACKUP_DIR)
copy_dir=$(env_get BACKUP_COPY_DIR)
[[ $backup_dir = /* && -d $backup_dir ]] || die 'BACKUP_DIR must be an existing absolute folder.'
[[ -z $copy_dir || ( $copy_dir = /* && -d $copy_dir ) ]] || die 'BACKUP_COPY_DIR must be empty or an existing absolute folder.'

if command -v ss >/dev/null; then
    for port in 80 443; do
        [ -z "$(ss -Hltn "sport = :$port")" ] || die "Port $port is already in use."
    done
fi
check_disk "$(docker info --format '{{.DockerRootDir}}')" 15
check_disk "$backup_dir" 5

# A new key on old data would lock every tenant out of its database.
new_key=0
if [ -z "$(env_get APP_KEY)" ]; then
    ! docker volume inspect rms_pgdata >/dev/null 2>&1 \
        || die 'APP_KEY is empty but the volume rms_pgdata exists. Put the ORIGINAL APP_KEY in .env.'
    env_set APP_KEY "base64:$(head -c 32 /dev/urandom | base64 | tr -d '\n')"
    new_key=1
fi
[[ $(env_get APP_KEY) =~ ^base64:[A-Za-z0-9+/]{43}=$ ]] || die 'APP_KEY is not a valid key.'
# Created only after APP_KEY is saved, so an interrupted install can be run again.
docker volume inspect rms_pgdata >/dev/null 2>&1 || docker volume create rms_pgdata >/dev/null

say "Building version $version"
dc build

say 'Checking certificates and folders from inside the containers'
dc run --rm --no-deps -T --entrypoint sh web -c 'test -r /etc/nginx/certs/fullchain.pem && test -r /etc/nginx/certs/privkey.pem' \
    || die 'fullchain.pem and privkey.pem must be in TLS_CERT_DIR and readable by group 101.'
dc run --rm --no-deps -T --entrypoint sh scheduler -c 'test -w /backups' || die 'BACKUP_DIR must be writable by uid 33.'
[ -z "$copy_dir" ] || dc run --rm --no-deps -T --entrypoint sh scheduler -c 'test -w /backups-copy' \
    || die 'BACKUP_COPY_DIR must be writable by uid 33.'

say 'Starting PostgreSQL'
dc up -d --wait --wait-timeout 180 postgres

say 'Preparing the control database'
artisan migrate --path=database/migrations/control --force
artisan db:seed --class=PlatformCatalogSeeder --force

say 'Starting services'
start_services

bash "$DEPLOY_DIR/scripts/smoke.sh"

cat <<TXT

Installed: https://$host  (version $version)

Next, in this order (commands are in deploy/README.md):
  1. Copy APP_KEY from deploy/.env to two offline places, apart from the backups.$([ "$new_key" = 1 ] && echo ' It was created just now.')
  2. Create the backup key pair on another computer and set RMS_BACKUP_PUBLIC_KEY here.
  3. Set BACKUP_COPY_DIR to storage on another machine.
  4. Create the platform operator, the first tenant and its owner.
  5. Run the first backup and check rms:backup:status.
TXT

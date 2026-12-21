# Shared by install.sh, upgrade.sh, rollback.sh and smoke.sh. Not run on its own.
# shellcheck shell=bash

DEPLOY_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
ENV_FILE=${RMS_ENV_FILE:-$DEPLOY_DIR/.env}

# A variable left in the operator's shell would silently win over .env.
if [ -f "$ENV_FILE" ]; then
    while read -r name; do unset "$name"; done < <(sed -n 's/^\([A-Za-z_][A-Za-z0-9_]*\)=.*/\1/p' "$ENV_FILE")
fi

say() { printf '\n==> %s\n' "$*"; }
die() { printf '\nERROR: %s\n' "$*" >&2; exit 1; }

# Read one value without executing the file.
env_get() { sed -n "s/^$1=//p" "$ENV_FILE" | tail -n 1 | tr -d '\r'; }

# Replace or add one value. Keeps the file's owner, mode and inode.
env_set() {
    local content
    content=$(KEY="$1" VALUE="$2" awk '
        BEGIN { k = ENVIRON["KEY"]; v = ENVIRON["VALUE"] }
        index($0, k "=") == 1 { if (!done) print k "=" v; done = 1; next }
        { print }
        END { if (!done) print k "=" v }' "$ENV_FILE")
    [ -n "$content" ] || die "Could not update $1 in $ENV_FILE."
    printf '%s\n' "$content" > "$ENV_FILE"
}

dc() {
    local files=(-f "$DEPLOY_DIR/compose.yml")
    [ -z "${RMS_COMPOSE_EXTRA:-}" ] || files+=(-f "$RMS_COMPOSE_EXTRA")
    docker compose --project-directory "$DEPLOY_DIR" "${files[@]}" --env-file "$ENV_FILE" "$@"
}

# One-off artisan commands. Backup commands use the scheduler service, which has the backup folders.
artisan() { dc run --rm --no-deps -T migrate php artisan "$@"; }
backup_artisan() { dc run --rm --no-deps -T scheduler php artisan "$@"; }

require_env() { [ -f "$ENV_FILE" ] || die "$ENV_FILE not found. Copy .env.example to .env and fill it in."; }

require_docker() {
    command -v docker >/dev/null || die 'Docker is not installed.'
    docker info >/dev/null 2>&1 || die 'Docker is not running, or this user may not use it.'
    local v
    v=$(docker compose version --short 2>/dev/null) || die 'The Docker Compose plugin is missing.'
    v=${v#v}
    [ "$(printf '2.24.0\n%s\n' "$v" | sort -V | head -n 1)" = 2.24.0 ] || die "Docker Compose 2.24 or newer is needed (found $v)."
}

# One install, upgrade or rollback at a time.
take_lock() {
    command -v flock >/dev/null || die 'flock is missing (package util-linux).'
    exec 9<"$ENV_FILE"
    flock -n 9 || die 'Another install, upgrade or rollback is running.'
}

check_version() { [[ $1 =~ ^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$ ]] || die "Bad version '$1'."; }

check_disk() {
    local free
    free=$(df -Pk "$1" | awk 'NR == 2 { print int($4 / 1048576) }')
    [ "$free" -ge "$2" ] || die "Only ${free} GB free at $1; $2 GB needed."
}

has_images() { docker image inspect "rms-api:$1" "rms-web:$1" >/dev/null 2>&1; }

start_services() { dc up -d --no-build --wait --wait-timeout 300 postgres api worker scheduler reverb web; }

#!/usr/bin/env bash
# Runs the whole server life on a throwaway GitHub runner: install, sell, back up, upgrade, roll back, restore, restart.
# Usage: bash deploy/ci/run.sh <step>     (steps and their order: .github/workflows/ci.yml)
set -Eeuo pipefail

# It deletes software, edits /etc/hosts and replaces deploy/.env, so it must never run on a real computer.
[ "${GITHUB_ACTIONS:-}" = true ] || { echo 'Only for the GitHub Actions job.' >&2; exit 1; }

ci=${RUNNER_TEMP:?}/rms
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
export RMS_COMPOSE_EXTRA=$root/deploy/compose.ci.yml SMOKE_CACERT=$ci/certs/fullchain.pem
. "$root/deploy/scripts/lib.sh"
step=${1:-}
trap 'echo "run.sh: step \"$step\" failed at line $LINENO" >&2' ERR

old=1.0.0 new=1.1.0 host=rms.ci.test

expect() { # <name> <expected> <actual>
    [ "$2" = "$3" ] || die "$1: expected '$2', got '$3'."
    printf '  ok    %s: %s\n' "$1" "$3"
}
db() { dc exec -T postgres psql -X -v ON_ERROR_STOP=1 -U postgres -d "$1" -Atc "$2"; }
control() { db rms_control "$1"; }
tenant_db() { control "select c.database_name from tenant_database_connections c join tenants t on t.id = c.tenant_id where t.slug = '$1'"; }
# The private key is mounted only for the command that needs it, as the README says.
with_key() { dc run --rm --no-deps -T -v "$ci/keys:/keys:ro" scheduler php artisan "$@" --private-key=/keys/backup.key; }
e2e() {
    E2E_BASE=https://$host E2E_REVERB_KEY=$(env_get REVERB_APP_KEY) E2E_PASSWORD=$(cat "$ci/password") \
        E2E_STATE=$ci/state.json NODE_EXTRA_CA_CERTS=$SMOKE_CACERT node "$root/deploy/ci/e2e.mjs" "$@"
}
running_version() {
    local s
    for s in api worker scheduler reverb; do expect "$s image" "rms-api:$1" "$(dc ps --format '{{.Image}}' "$s")"; done
    expect 'web image' "rms-web:$1" "$(dc ps --format '{{.Image}}' web)"
}
probe_table() { db "$1" "select count(*) from pg_tables where tablename = 'ci_upgrade_probe'"; }
both() { local t; for t in harbour cafe; do e2e "${1:?}" "$t" "${@:2}"; done; }

step_prepare() {
    umask 077
    mkdir -p "$ci"/{certs,keys,backups,backups-copy}

    say 'Free disk space'
    if [ "$(df -Pk "$(docker info --format '{{.DockerRootDir}}')" | awk 'NR == 2 { print int($4 / 1048576) }')" -lt 25 ]; then
        sudo rm -rf /usr/local/lib/android /usr/share/dotnet /opt/ghc
    fi
    df -h /

    say 'Throwaway certificate, secrets and folders'
    openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj "/CN=$host" -addext "subjectAltName=DNS:$host" \
        -keyout "$ci/certs/privkey.pem" -out "$ci/certs/fullchain.pem" 2>/dev/null
    chmod 755 "$ci/certs" && chmod 644 "$ci/certs/fullchain.pem" && chmod 640 "$ci/certs/privkey.pem"
    sudo chgrp 101 "$ci/certs/privkey.pem"
    sudo chown 33:33 "$ci"/{keys,backups,backups-copy}
    echo "127.0.0.1 $host" | sudo tee -a /etc/hosts >/dev/null

    cp "$root/deploy/.env.example" "$ENV_FILE" && chmod 600 "$ENV_FILE"
    local key value
    for key in POSTGRES_SUPERUSER_PASSWORD DB_PASSWORD REVERB_APP_KEY REVERB_APP_SECRET; do
        value=$(openssl rand -hex 32)
        echo "::add-mask::$value"
        env_set "$key" "$value"
    done
    value=Ci-$(openssl rand -hex 16)
    echo "::add-mask::$value"
    printf '%s' "$value" > "$ci/password"
    env_set PUBLIC_HOST "$host"
    env_set TLS_CERT_DIR "$ci/certs"
    env_set BACKUP_DIR "$ci/backups"
    env_set BACKUP_COPY_DIR "$ci/backups-copy"
    git -C "$root" check-ignore -q deploy/.env || die 'deploy/.env is not ignored by Git.'
}

step_install() {
    bash "$root/deploy/scripts/install.sh"
    echo "::add-mask::$(env_get APP_KEY)"
    running_version "$old"

    say 'Backup key pair'
    local out
    out=$(docker run --rm -v "$ci/keys:/keys" --entrypoint php "rms-api:$old" artisan rms:backup:keygen --private-out=/keys/backup.key)
    out=$(sed -n 's/.*RMS_BACKUP_PUBLIC_KEY=\([^[:space:]]*\).*/\1/p' <<<"$out")
    [ -n "$out" ] || die 'rms:backup:keygen printed no public key.'
    env_set RMS_BACKUP_PUBLIC_KEY "$out"
    start_services
}

step_sell() {
    say 'Tenant 1 with the commands from the README'
    dc exec -T api php artisan rms:tenant:create 'CI Harbour' --slug=harbour
    dc exec -T api php artisan rms:tenant:owner harbour owner@harbour.test < <(cat "$ci/password"; echo)

    say 'Tenant 2, and a sample menu for both'
    local t DEMO_PASSWORD
    DEMO_PASSWORD=$(cat "$ci/password")
    export DEMO_PASSWORD
    # rms:demo refuses to run in production, so only this one-off container says otherwise.
    for t in harbour cafe; do
        dc run --rm --no-deps -T -e APP_ENV=testing -e DEMO_PASSWORD scheduler php artisan rms:demo --slug="$t"
    done

    say 'Sign in, order, kitchen event over WebSocket, bill, payment'
    both sale before-backup
    SMOKE_TENANT=harbour SMOKE_EMAIL=owner@harbour.test SMOKE_PASSWORD=$DEMO_PASSWORD bash "$root/deploy/scripts/smoke.sh"
}

step_backup() {
    expect 'failed backups after creating tenants' 0 "$(control "select count(*) from platform_backup_records where status = 'failed'")"
    dc exec -T scheduler php artisan rms:backup:run
    dc exec -T scheduler php artisan rms:backup:status
    expect 'files in the second location' "$(sudo find "$ci/backups" -name '*.rmsb' | wc -l)" "$(sudo find "$ci/backups-copy" -name '*.rmsb' | wc -l)"

    local file
    for file in $(control "select distinct on (tenant_id) file_name from platform_backup_records where status = 'succeeded' order by tenant_id, finished_at desc"); do
        with_key rms:backup:verify "/backups/$file"
    done
    with_key rms:backup:drill
    both sale before-upgrade
}

step_upgrade() {
    say "Release $new: one new table in control and in every tenant"
    local scope
    for scope in control tenant; do
        cat > "$root/backend/database/migrations/$scope/2099_01_01_000001_ci_upgrade_probe.php" <<'PHP'
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ci_upgrade_probe', fn (Blueprint $t) => $t->id());
    }

    public function down(): void
    {
        Schema::drop('ci_upgrade_probe');
    }
};
PHP
    done

    bash "$root/deploy/scripts/upgrade.sh" "$new"
    running_version "$new"
    expect 'new table in control' 1 "$(probe_table rms_control)"
    local t
    for t in harbour cafe; do expect "new table in $t" 1 "$(probe_table "$(tenant_db "$t")")"; done
    both session valid
    both check before-backup present
    both check before-upgrade present
    both sale after-upgrade
}

step_rollback() {
    bash "$root/deploy/scripts/rollback.sh"
    running_version "$old"
    expect 'new table stays in control' 1 "$(probe_table rms_control)"
    both session valid
    both check before-backup present
    both check after-upgrade present
    both sale after-rollback
}

step_restore() {
    local before after file
    before=$(tenant_db cafe)
    file=$(control "select r.file_name from platform_backup_records r join tenants t on t.id = r.tenant_id where t.slug = 'cafe' and r.kind = 'pre_upgrade' and r.status = 'succeeded' order by r.finished_at desc limit 1")
    [ -n "$file" ] || die 'No pre-upgrade backup of cafe.'

    dc exec -T api php artisan rms:tenant:status cafe suspended --reason='CI restore'
    with_key rms:restore:tenant cafe "/backups/$file"
    dc exec -T api php artisan rms:tenant:status cafe active

    after=$(tenant_db cafe)
    [ "$before" != "$after" ] || die 'cafe still uses its old database.'
    expect 'old database is kept' 1 "$(control "select count(*) from pg_database where datname = '$before'")"

    say 'cafe is back at the backup'
    e2e session cafe ended
    e2e check cafe before-backup present
    e2e check cafe before-upgrade present
    e2e check cafe after-upgrade absent
    e2e check cafe after-rollback absent
    e2e sale cafe after-restore

    say 'harbour is untouched'
    e2e session harbour valid
    e2e check harbour after-upgrade present
    e2e check harbour after-rollback present
}

step_restart() {
    local how
    for how in restart recreate; do
        say "Data after: $how"
        if [ "$how" = restart ]; then dc restart; else dc down -v; fi
        start_services
        bash "$root/deploy/scripts/smoke.sh"
        both session valid
        both check before-backup present
        e2e check harbour after-rollback present
        e2e check cafe after-restore present
    done
    both sale after-restart
}

# QR table tokens stay out of the web access log; /q/* serves qr.html, not the staff app.
step_qrlog() {
    say 'QR tokens never reach the access log'
    bash "$root/deploy/ci/qr-log-check.sh" "https://$host" dc logs --no-color --since=2m web
}

# Never prints .env, `docker inspect` or `compose config`: they hold the secrets.
step_logs() {
    dc ps -a || true
    dc logs --no-color --timestamps --tail=200 || true
}

case "$step" in
    prepare | install | sell | backup | upgrade | rollback | restore | restart | qrlog | logs) "step_$step" ;;
    *) die 'Usage: run.sh prepare|install|sell|backup|upgrade|rollback|restore|restart|qrlog|logs' ;;
esac

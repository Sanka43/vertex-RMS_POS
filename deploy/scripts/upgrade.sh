#!/usr/bin/env bash
# Usage: bash deploy/scripts/upgrade.sh <new-version> [--no-build] [--ignore-backup-status]
# Check out the new source first. --no-build uses images that are already on this server.
set -Eeuo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

new='' build=1 ignore_status=0
for arg in "$@"; do
    case "$arg" in
        --no-build) build=0 ;;
        --ignore-backup-status) ignore_status=1 ;;
        -*) die "Unknown option $arg" ;;
        *) [ -z "$new" ] || die 'Give one version.'; new=$arg ;;
    esac
done
[ -n "$new" ] || die 'Usage: upgrade.sh <new-version> [--no-build] [--ignore-backup-status]'

require_docker
require_env
take_lock
check_version "$new"
old=$(env_get RMS_VERSION)
[ "$new" != "$old" ] || die "Version $old is already set. Every release needs its own version."
has_images "$old" || die "The images of the running version $old are missing, so a rollback would be impossible."
check_disk "$(docker info --format '{{.DockerRootDir}}')" 5

stage=before
on_exit() {
    local code=$?
    [ "$code" -ne 0 ] || return 0
    case "$stage" in
        before) printf '\nUpgrade stopped. Nothing was changed; %s is still running.\n' "$old" >&2 ;;
        maintenance) printf '\nUpgrade stopped IN MAINTENANCE MODE. Users are locked out; %s is still the active version.\nFix the problem and run the upgrade again, or go back with:\n  bash deploy/scripts/rollback.sh %s\n' "$old" "$old" >&2 ;;
        switched) printf '\nUpgrade FAILED after switching to %s. Go back with:\n  bash deploy/scripts/rollback.sh %s\n' "$new" "$old" >&2 ;;
    esac
}
trap on_exit EXIT

if [ "$build" = 1 ]; then
    say "Building version $new"
    RMS_VERSION=$new dc build
fi
has_images "$new" || die "Images for $new not found."

say 'Checking backups'
if ! backup_artisan rms:backup:status; then
    [ "$ignore_status" = 1 ] || die 'Backups are not healthy. Fix them, or add --ignore-backup-status (the backup below must still succeed).'
fi
say 'Backing up every database'
backup_artisan rms:backup:run --kind=pre_upgrade || die 'The pre-upgrade backup failed.'

say 'Maintenance mode on'
stage=maintenance
artisan down --retry=60
dc stop scheduler worker

say 'Migrating the control database'
RMS_VERSION=$new artisan migrate --path=database/migrations/control --force
RMS_VERSION=$new artisan db:seed --class=PlatformCatalogSeeder --force
say 'Migrating tenants'
RMS_VERSION=$new artisan rms:tenant:migrate || die 'The tenants listed above did not migrate.'

say "Starting version $new"
env_set RMS_PREVIOUS_VERSION "$old"
env_set RMS_VERSION "$new"
stage=switched
start_services

bash "$DEPLOY_DIR/scripts/smoke.sh" --maintenance
say 'Maintenance mode off'
artisan up
bash "$DEPLOY_DIR/scripts/smoke.sh"

say "Upgraded from $old to $new. Keep the $old images until you are sure."

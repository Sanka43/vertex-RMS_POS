#!/usr/bin/env bash
# Starts an earlier version's images. The database is not touched: migrations are expand-only within a release.
# Usage: bash deploy/scripts/rollback.sh [version]     (default: RMS_PREVIOUS_VERSION in .env)
set -Eeuo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

[ $# -le 1 ] || die 'Usage: rollback.sh [version]'
require_docker
require_env
take_lock

current=$(env_get RMS_VERSION)
target=${1:-$(env_get RMS_PREVIOUS_VERSION)}
[ -n "$target" ] || die 'No previous version is recorded. Give one: rollback.sh <version>'
check_version "$target"
has_images "$target" || die "Images for $target are not on this server. Check out that version and build them, see deploy/README.md."

trap '[ $? -eq 0 ] || printf "\nRollback did not finish. Maintenance mode may still be on. See \"Rollback\" in deploy/README.md.\n" >&2' EXIT

say "Going back from $current to $target"
# Uses the target image, because the current one may be what is broken.
RMS_VERSION=$target artisan down --retry=60
dc stop scheduler worker

if [ "$target" != "$current" ]; then
    env_set RMS_VERSION "$target"
    env_set RMS_PREVIOUS_VERSION "$current"
fi
start_services

bash "$DEPLOY_DIR/scripts/smoke.sh" --maintenance
artisan up
bash "$DEPLOY_DIR/scripts/smoke.sh"

say "Running $target."

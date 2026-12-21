#!/usr/bin/env bash
# Checks the running stack through Nginx on this server. Changes no business data.
# Usage: bash deploy/scripts/smoke.sh [--maintenance]
#   SMOKE_CACERT=file                                    trust a test certificate
#   SMOKE_TENANT, SMOKE_EMAIL, SMOKE_PASSWORD (all set)  also sign in, read the account, sign out
set -Eeuo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

maintenance=0
case "${1:-}" in
    '') ;;
    --maintenance) maintenance=1 ;;
    *) die 'Usage: smoke.sh [--maintenance]' ;;
esac
require_env
host=$(env_get PUBLIC_HOST)
key=$(env_get REVERB_APP_KEY)
base=https://$host
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

failed=0
pass() { printf '  ok    %s\n' "$1"; }
fail() { printf '  FAIL  %s\n' "$1" >&2; failed=1; }
check() { local name=$1; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }

opts=(-sS --http1.1 --max-time 20 --resolve "$host:443:127.0.0.1" --resolve "$host:80:127.0.0.1")
[ -z "${SMOKE_CACERT:-}" ] || opts+=(--cacert "$SMOKE_CACERT")

# get <url> [curl options]: sets $code, writes $tmp/head and $tmp/body.
get() {
    local url=$1; shift
    : > "$tmp/head"; : > "$tmp/body"
    code=$(curl "${opts[@]}" -D "$tmp/head" -o "$tmp/body" -w '%{http_code}' "$@" "$url") || code="${code:-000} (curl error)"
}
is() { [ "$code" = "$1" ] || { echo "        got $code, expected $1" >&2; return 1; }; }
header() { grep -qiE "^$1: .*$2" "$tmp/head"; }
body() { grep -q -- "$1" "$tmp/body"; }

say 'Smoke test: containers'
for s in postgres api worker scheduler reverb web; do
    state=$(dc ps --format '{{.State}}/{{.Health}}' "$s" 2>/dev/null || true)
    check "$s is healthy (${state:-not running})" test "$state" = running/healthy
done

say 'Smoke test: web'
get "http://$host/"
check 'HTTP redirects to HTTPS' is 301
get "$base/"
check 'app loads' is 200
check 'app shell is not cached' header cache-control no-cache
for h in strict-transport-security content-security-policy x-content-type-options referrer-policy; do
    check "header $h" header "$h" .
done
asset=$(grep -oE '/assets/[^"]+\.js' "$tmp/body" | head -n 1 || true)
get "$base${asset:-/assets/not-found-in-index}"
check 'script file loads' is 200
check 'script file is cached for a year' header cache-control immutable
get "$base/sw.js"
check 'service worker loads' is 200
check 'service worker is not cached' header cache-control no-cache
get "$base/assets/does-not-exist.js"
check 'missing file is 404' is 404
get "$base/pos"
check 'app page opens directly' is 200
get "$base/apps/x/events" -X POST
check 'Reverb publishing API is closed' is 404

say 'Smoke test: platform console'
if [ -z "$(env_get PLATFORM_ALLOWED_IPS)" ]; then
    for path in /platform /platform/login /api/v1/platform/tenants /api/v1//platform/tenants /api/v1/%70latform/tenants; do
        get "$base$path"
        check "$path is closed" is 403
    done
else
    echo '  skip  PLATFORM_ALLOWED_IPS is set: check from an address that is not on the list'
fi

say 'Smoke test: API'
get "$base/up"
check 'API answers' is 200
get "$base/api/v1/tenant" -H 'X-Tenant: smoke-no-such-tenant' -H 'Accept: application/json'
if [ "$maintenance" = 1 ]; then
    check 'API is in maintenance mode' is 503
else
    check 'API reads the control database' is 404
    check 'API error format' body tenant_not_found
fi

say 'Smoke test: WebSocket'
# curl keeps the socket open until --max-time, so its exit code is ignored.
socket() {
    curl "${opts[@]}" --max-time 4 -i -N -H 'Connection: Upgrade' -H 'Upgrade: websocket' \
        -H 'Sec-WebSocket-Version: 13' -H 'Sec-WebSocket-Key: c21va2UtdGVzdC1rZXktMQ==' -H "Origin: $1" \
        "$base/app/$key?protocol=7&client=smoke&version=1" > "$tmp/ws" 2>/dev/null || true
}
socket "$base"
check 'connects through Nginx' grep -qa 'pusher:connection_established' "$tmp/ws"
socket https://other-site.example
# Both parts matter: no answer at all must not count as a refusal.
check 'another site is refused' grep -qa 'pusher:error' "$tmp/ws"

if [ "$maintenance" = 0 ] && [ -n "${SMOKE_TENANT:-}" ] && [ -n "${SMOKE_EMAIL:-}" ] && [ -n "${SMOKE_PASSWORD:-}" ]; then
    say 'Smoke test: sign-in'
    esc() { printf '%s' "$1" | sed 's/[\\"]/\\&/g'; }
    json=(-H "X-Tenant: $SMOKE_TENANT" -H 'Accept: application/json' -H 'Content-Type: application/json')
    # Body and token go through files in a private folder, not the command line.
    printf '{"email":"%s","password":"%s"}' "$(esc "$SMOKE_EMAIL")" "$(esc "$SMOKE_PASSWORD")" > "$tmp/login"
    get "$base/api/v1/auth/login" "${json[@]}" --data-binary "@$tmp/login"
    check 'sign in' is 200
    token=$(sed -n 's/.*"token":"\([^"]*\)".*/\1/p' "$tmp/body")
    printf 'header = "Authorization: Bearer %s"\n' "$token" > "$tmp/auth"
    get "$base/api/v1/auth/me" "${json[@]}" -K "$tmp/auth"
    check 'read the account' is 200
    get "$base/api/v1/auth/logout" "${json[@]}" -K "$tmp/auth" -X POST
    check 'sign out' is 200
fi

[ "$failed" = 0 ] || die 'Smoke test failed.'
printf '\nSmoke test passed.\n'

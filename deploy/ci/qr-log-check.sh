#!/usr/bin/env bash
# QR table tokens must never reach the web access log (docs/m10b-security.md), and /q/* must serve qr.html.
# Usage: qr-log-check.sh <base-url> <command that prints the access log...>
# CI:    run.sh qrlog. Locally it runs against any Nginx serving the rendered template.
set -Euo pipefail
base=${1:?base url}; shift
[ $# -gt 0 ] || { echo 'qr-log-check: give the command that prints the access log' >&2; exit 2; }
marker=qrlogmarker$(od -An -N8 -tx1 /dev/urandom | tr -d ' \n')
curl_=(curl -sS -o /dev/null --max-time 15 ${SMOKE_CACERT:+--cacert "$SMOKE_CACERT"})
fail=0
check() { if [ "$2" = "$3" ]; then printf '  ok    %s: %s\n' "$1" "$3"; else printf '  FAIL  %s: expected %s, got %s\n' "$1" "$2" "$3"; fail=1; fi; }

body=$(curl -sS --max-time 15 ${SMOKE_CACERT:+--cacert "$SMOKE_CACERT"} -w '\n%{http_code}' "$base/q/$marker")
check '/q/<token> status' 200 "${body##*$'\n'}"
grep -q '<title>Order from your table</title>' <<<"$body" && check '/q/<token> is qr.html' yes yes || check '/q/<token> is qr.html' yes no
grep -q '<title>Universal RMS</title>' <<<"$body" && check '/q/<token> is not the staff index.html' yes no || check '/q/<token> is not the staff index.html' yes yes

# Status does not matter here (no seated table, or no API locally): only what is logged.
"${curl_[@]}" "$base/api/public/qr/$marker" || true
"${curl_[@]}" -X POST -H 'Content-Type: application/json' -d '{}' "$base/api/public/qr/$marker/orders" || true
sleep 1

log=$("$@" 2>&1)
check 'token absent from access log' 0 "$(grep -c "$marker" <<<"$log")"
grep -q '"GET /api/public/qr/:token"' <<<"$log" && check 'redacted GET logged' yes yes || check 'redacted GET logged' yes no
grep -q '"POST /api/public/qr/:token/orders"' <<<"$log" && check 'redacted POST logged' yes yes || check 'redacted POST logged' yes no
grep -q '"GET /qr.html"' <<<"$log" && check '/q/<token> logged as /qr.html' yes yes || check '/q/<token> logged as /qr.html' yes no

[ "$fail" = 0 ] || { echo 'qr-log-check: FAILED' >&2; exit 1; }
echo 'qr-log-check: passed'

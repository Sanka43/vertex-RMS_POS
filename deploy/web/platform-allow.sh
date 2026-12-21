#!/bin/sh
# Turns PLATFORM_ALLOWED_IPS into an Nginx geo block. Empty = nobody. A bad entry stops the container.
set -eu

out="${PLATFORM_ALLOW_FILE:-/etc/nginx/conf.d/00-platform-allow.conf}"
list=$(printf '%s' "${PLATFORM_ALLOWED_IPS:-}" | tr ',' ' ')

set -f
{
    echo 'geo $platform_allowed {'
    echo '    default 0;'
    for ip in $list; do
        case "$ip" in
            *[!0-9a-fA-F.:/]*)
                echo "PLATFORM_ALLOWED_IPS: '$ip' is not an IP address or CIDR range." >&2
                exit 1
                ;;
        esac
        echo "    $ip 1;"
    done
    echo '}'
} > "$out"

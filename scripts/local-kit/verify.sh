#!/bin/sh
# Check a local kit without opening Studio or changing an installed SDK.
set -eu
umask 077
kit="$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd -P)"
cd "$kit"
if [ -n "${SURFACE_VERIFY_REPORT:-}" ]; then
    case "$SURFACE_VERIFY_REPORT" in
        /*) ;;
        *) echo 'Use a fresh absolute path for SURFACE_VERIFY_REPORT.' >&2; exit 2 ;;
    esac
    if [ -e "$SURFACE_VERIFY_REPORT" ] || [ -L "$SURFACE_VERIFY_REPORT" ]; then
        echo 'The report directory already exists.' >&2
        exit 2
    fi
    report="$(realpath -m -- "$SURFACE_VERIFY_REPORT")" || exit 2
    case "$report" in
        "$kit"|"$kit"/*) echo 'Choose a report directory outside the kit.' >&2; exit 2 ;;
    esac
    if [ "$report" != "$SURFACE_VERIFY_REPORT" ]; then
        echo 'Use the canonical report path without links, .. or a trailing slash.' >&2
        exit 2
    fi
fi
sha256sum --quiet -c SHA256SUMS
work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT
export HOME="$work" COMPOSER_HOME="$work/composer" COMPOSER_DISABLE_NETWORK=1
export XDG_CACHE_HOME="$work/cache" XDG_DATA_HOME="$work/data" XDG_CONFIG_HOME="$work/config"
unset SURFACE_PLUGIN_CACHE SURFACE_LOCAL_RELEASE SURFACE_RELEASE_INDEX SURFACE_RUNTIME
unzip -q examples/device-linux-x64.zip -d "$work"
output="$("$work/Application/surface" --check)"
printf '%s\n' "$output" | grep -q 'Updated linux'
printf '%s\n' "$output" | grep -q 'Count: 2'
echo 'Standalone example: Updated linux, Count: 2'
if [ "$#" -eq 0 ]; then
    set -- --package device
fi
php checks/acceptance.php "$kit" --report "${SURFACE_VERIFY_REPORT:-$work/report}" --platform linux "$@"

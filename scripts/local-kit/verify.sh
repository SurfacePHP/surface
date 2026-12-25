#!/bin/sh
# Check a local kit without opening Studio or changing an installed SDK.
set -eu
umask 077
kit="$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd -P)"
cd "$kit"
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
python3 -B checks/acceptance.py "$kit" --report "$work/report" --platform linux "$@"

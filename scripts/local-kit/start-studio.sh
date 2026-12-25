#!/bin/sh
set -eu
umask 077
kit="$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd -P)"
read -r version sha < "$kit/install-linux-x64.txt"
base="${SURFACE_V1_HOME:-$HOME/SurfacePHP-$version}"
case "$base" in /*) ;; *) echo "Use an absolute SURFACE_V1_HOME" >&2; exit 2 ;; esac
case "${1:-}" in ''|--no-open|--install-only) ;; *) echo 'Usage: sh start-studio.sh [--no-open|--install-only]' >&2; exit 2 ;; esac
sdk="$base/sdk"
if [ ! -e "$sdk" ] && [ ! -L "$sdk" ]; then
    SURFACE_INSTALL_DIR="$sdk" sh "$kit/install.sh" --from "$kit"
    printf '%s\n' "$sha" > "$sdk/.local-kit-sha256"
fi
if [ ! -x "$sdk/surface" ] || [ "$(cat "$sdk/.local-kit-sha256" 2>/dev/null)" != "$sha" ] ||
   [ "$(cat "$sdk/release-index-url" 2>/dev/null)" != "$kit/release-index.json" ] ||
   [ "$(cat "$sdk/sdk-version" 2>/dev/null)" != "$version" ]; then
    echo "An existing installation is in $sdk. Choose a new directory with SURFACE_V1_HOME." >&2
    exit 1
fi
export COMPOSER_DISABLE_NETWORK=1 COMPOSER_HOME="$base/composer" SURFACE_STUDIO_DATA="$base/studio"
unset SURFACE_PLUGIN_CACHE
printf 'SDK: %s/surface\n' "$sdk"
if [ "${1:-}" = --install-only ]; then
    exec "$sdk/surface" --version
fi
cd "$base"
exec "$sdk/surface" studio "$@"

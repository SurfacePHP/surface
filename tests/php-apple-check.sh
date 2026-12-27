#!/usr/bin/env bash
# Repeat offline checks against a locally built feature profile.
set -euo pipefail
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)"
work="$(cd "${1:?Specify a built PHP profile}" && pwd -P)"
catalog="$(cd "${2:?Specify a catalog directory}" && pwd -P)"
: "${SURFACE_COMPOSER_PHAR:?Supply Composer 2.11.3}"
printf '%s  %s\n' 04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec \
    "$SURFACE_COMPOSER_PHAR" | shasum -a 256 -c -
source "$root/platform/macos/php-profile.sh"
php="$work/prefix/bin/php"
temp="$(mktemp -d "$work/verify.XXXXXX")"
trap 'rm -rf -- "$temp"' EXIT
export HOME="$temp/home" COMPOSER_DISABLE_NETWORK=1 TMPDIR="$temp/tmp"
mkdir "$HOME" "$TMPDIR"
check_surface_php "$php"
for binary in "$php" "$work/prefix/lib/libphp."*; do
    test -s "$binary"
    if [[ "$(uname -s)" == Darwin ]]; then
        libs="$(otool -L "$binary")"
    else
        libs="$(ldd "$binary")"
    fi
    if grep -E 'lib(ssl|crypto|zip)\.([0-9.]*dylib|so)|not found' <<<"$libs"; then
        echo "Unexpected dynamic dependency: $binary" >&2
        exit 1
    fi
done
sdk="$temp/SDK Ω"
mkdir -p "$sdk/Surface.app/Contents/MacOS"
cp "$php" "$sdk/Surface.app/Contents/MacOS/php"
install -m 755 "$root/platform/macos/surface.sh" "$sdk/surface"
cp "$root/scripts/"{cli,plugins,local-plugins}.php "$sdk/"
cp "$SURFACE_COMPOSER_PHAR" "$sdk/composer.phar"
cp -R "$root/templates" "$sdk/"
# Version consistency with Cargo is checked by component-versions.php. Keep
# this CLI test independent of the developer's rustup and global toolchain.
"$php" -n -r 'echo json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR)->sdk, PHP_EOL;' \
    "$root/scripts/component-versions.json" > "$sdk/sdk-version"
unset SURFACE_PLUGIN_CACHE SURFACE_LOCAL_RELEASE SURFACE_PLUGIN_CATALOG_SHA256
export SURFACE_PLUGIN_CATALOG="$catalog"
"$php" -n "$root/tests/local-plugins.php" "$sdk/surface"

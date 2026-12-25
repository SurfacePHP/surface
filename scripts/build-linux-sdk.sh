#!/usr/bin/env bash
set -euo pipefail
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
prefix="${SURFACE_PHP_PREFIX:-$root/.surface/runtime}"
profile="${SURFACE_PROFILE:-release}"
[[ "$profile" =~ ^[[:alnum:]_-]+$ ]] || { echo "Invalid SDK profile" >&2; exit 1; }
destination="${SURFACE_SDK_OUTPUT:-$root/dist/surface-sdk-$profile}"
if [[ -n "${SURFACE_SDK_OUTPUT:-}" && ( -e "$destination" || -L "$destination" ) ]]; then
    echo "Choose a new SURFACE_SDK_OUTPUT directory: $destination" >&2
    exit 1
fi

if [[ ! -x "$prefix/bin/php-config" || ! -x "$prefix/bin/php" || ! -f "$prefix/lib/libphp.so" ]]; then
    echo "Build embedded PHP first: bash scripts/build-linux-runtime.sh" >&2
    exit 1
fi
cd -- "$root"
# On glibc 2.36+ the loader can unpack relative relocations directly from
# a bitmap. Do not raise the floor for SDKs built against older PHP binaries.
if [[ -z "${SURFACE_PACK_RELR+x}" && "$profile" == release ]] &&
    LC_ALL=C readelf --version-info "$prefix/lib/libphp.so" 2>/dev/null |
    grep -E 'Name: GLIBC_2\.(3[6-9]|[4-9][0-9]|[1-9][0-9]{2,}) +Flags: none' > /dev/null; then
    export SURFACE_PACK_RELR=1
fi
PHP_CONFIG="$prefix/bin/php-config" PHP_LIB_DIR="$prefix/lib" \
    bash scripts/cargo-linux.sh build --locked --profile "$profile"

binary="${CARGO_TARGET_DIR:-$root/target}/$profile/surface"
if [[ "$profile" == dev ]]; then
    binary="${CARGO_TARGET_DIR:-$root/target}/debug/surface"
fi

mkdir -p "$(dirname -- "$destination")"
output="$destination"
destination="$(mktemp -d "$(dirname -- "$output")/.sdk.XXXXXXXX")"
trap 'rm -rf -- "$destination"' EXIT
mkdir -p "$destination/lib" "$destination/sdk"
install -m 755 "$binary" "$destination/surface.bin"
install -m 755 "$(dirname "$binary")/surface-web" "$destination/surface-web.bin"
PHP_CONFIG="$prefix/bin/php-config" PHP_LIB_DIR="$prefix/lib" \
    php scripts/build-desktop-core.php "$destination/surface-core.bin" --profile "$profile"
PHP_CONFIG="$prefix/bin/php-config" PHP_LIB_DIR="$prefix/lib" \
    php scripts/build-desktop-core.php "$destination/surface-native.bin" --profile "$profile" --without-webview
install -m 755 "$prefix/bin/php" "$destination/php.bin"
install -m 644 "$prefix/lib/libphp.so" "$destination/lib/libphp.so"
bash "$root/scripts/bundle-php-deps.sh" "$prefix/bin/php" "$destination/lib" php-cli-dependencies.txt
bash "$root/scripts/bundle-php-deps.sh" "$prefix/lib/libphp.so" "$destination/lib"
# A pure Web export runs the CLI server in a separate process. Some custom
# builds link their PHP CLI against libphp; keep its library in that case.
if web_deps="$(LD_LIBRARY_PATH="$destination/lib${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}" \
    LC_ALL=C ldd "$destination/surface-web.bin" "$destination/php.bin")" &&
    [[ "$web_deps" != *libphp* && "$web_deps" != *'not found'* ]]; then
    touch "$destination/web-cli-only"
fi
if [[ "$profile" == release ]]; then
    strip --strip-unneeded "$destination/surface.bin" "$destination/surface-core.bin" \
        "$destination/surface-native.bin" "$destination/surface-web.bin" "$destination/lib/libphp.so" \
        "$destination/php.bin"
fi
php "$root/scripts/stage-php-sdk.php" "$root" "$destination/sdk"
install -m 644 "$root/runtime/web-router.php" "$destination/sdk/web-router.php"
cp -a "$root/templates" "$destination/"
install -m 755 "$root/scripts/surface-cli.sh" "$destination/surface"
cc -std=c11 -Wall -Wextra -Os -s -o "$destination/surface-watch" "$root/platform/linux/watch.c"
install -m 644 "$root/scripts/"android-release.{sh,php} "$destination/"
install -m 755 "$root/scripts/app-launcher.sh" "$destination/app-launcher.sh"
install -m 644 "$root/scripts/"{cli,plugins,local-plugins,mobile,project,watch-project,update-sdk,studio,preview-server,preview-worker}.php "$destination/"
php "$root/scripts/stage-plugin-tool.php" "$destination"
if [[ -n "${SURFACE_COMPOSER_PHAR:-}" ]]; then
    printf '%s  %s\n' 04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec "$SURFACE_COMPOSER_PHAR" |
        sha256sum --check --status || { echo 'Expected Composer 2.11.3' >&2; exit 1; }
    install -m 644 "$SURFACE_COMPOSER_PHAR" "$destination/composer.phar"
fi
php "$root/scripts/build.php" > "$destination/sdk-version"
if [[ -d "$root/platform/linux" ]]; then
    cp -a "$root/platform/linux" "$destination/"
fi
install -m 644 "$root/LICENSE" "$destination/LICENSE"
install -m 644 "$root/NSH-LICENSE" "$destination/NSH-LICENSE"
php_license="${SURFACE_PHP_LICENSE:-$root/.surface/php-8.5.12/source/LICENSE}"
if [[ -f "$php_license" ]]; then
    install -m 644 "$php_license" "$destination/PHP-LICENSE"
fi
chmod 755 "$destination"
if [[ -z "${SURFACE_SDK_OUTPUT:-}" ]]; then
    rm -rf -- "$output"
fi
mv -T -- "$destination" "$output"
trap - EXIT
echo "SDK installed at $output/surface"

#!/usr/bin/env bash
set -euo pipefail
sdk="$(cd "$(dirname "$0")" && pwd -P)"
project="$(cd "$1" && pwd -P)"
target="${SURFACE_IOS_TARGET:-aarch64-apple-ios-sim}"
if [[ "${SURFACE_DEV_CLIENT:-0}" == 1 ]]; then
    [[ -f "$project/app.php" && ! -f "$project/surface.web.json" && "${SURFACE_APPLE_RELEASE:-0}" != 1 ]] ||
        { echo "Dev Client requires a non-release native project" >&2; exit 2; }
    export APPLE_APP_OUTPUT="${APPLE_APP_OUTPUT:-$project/dist/ios-dev/$target}"
fi
if [[ "${SURFACE_APPLE_RELEASE:-0}" == 1 ]]; then
    target=aarch64-apple-ios
    : "${SURFACE_APPLE_APP_ID:?Set SURFACE_APPLE_APP_ID}"
    : "${APPLE_SIGN_IDENTITY:?Set APPLE_SIGN_IDENTITY}"
    : "${APPLE_PROVISIONING_PROFILE:?Set APPLE_PROVISIONING_PROFILE}"
    : "${APPLE_ENTITLEMENTS:?Set APPLE_ENTITLEMENTS}"
    [[ "$APPLE_SIGN_IDENTITY" != - && -f "$APPLE_PROVISIONING_PROFILE" && -f "$APPLE_ENTITLEMENTS" ]] ||
        { echo "Expected device signing identity, provisioning profile and entitlements" >&2; exit 1; }
    APPLE_PROVISIONING_PROFILE="$(realpath "$APPLE_PROVISIONING_PROFILE")"
    APPLE_ENTITLEMENTS="$(realpath "$APPLE_ENTITLEMENTS")"
    export APPLE_PROVISIONING_PROFILE APPLE_ENTITLEMENTS
    [[ "$APPLE_PROVISIONING_PROFILE" != "$project/"* ]] ||
        { echo 'Keep the provisioning profile outside the project' >&2; exit 1; }
    /usr/bin/plutil -lint "$APPLE_ENTITLEMENTS"
fi
case "$target" in
    aarch64-apple-ios-sim|aarch64-apple-ios|x86_64-apple-ios) ;;
    *) echo "Unsupported iOS target: $target" >&2; exit 2 ;;
esac
"$sdk/Surface.app/Contents/MacOS/php" "$sdk/mobile.php" ios "$project"
runtime="$sdk/Surface.app/Contents/Resources/sdk"
[[ -f "$runtime/vendor/composer/autoload_real.php" && -f "$runtime/vendor/autoload.php" && -f "$runtime/autoload.php" ]] ||
    { echo "Missing SDK runtime dependencies; reinstall the SDK." >&2; exit 1; }
for tool in xcrun rustup cargo php; do
    command -v "$tool" >/dev/null || { echo "Missing iOS build tool: $tool" >&2; exit 1; }
done
rustup target list --toolchain "${RUSTUP_TOOLCHAIN:-stable}" --installed | grep -Fxq "$target" || {
    echo "Install the Rust target: rustup target add $target" >&2; exit 1
}
cache="${XDG_CACHE_HOME:-$HOME/Library/Caches}/surfacephp/ios"
digest="$(shasum -a 256 "$sdk/ios-builder.tar.gz")"
builder="$cache/${digest%% *}"
mkdir -p "$builder"
if [[ ! -f "$builder/.ready" ]]; then
    tar -xzf "$sdk/ios-builder.tar.gz" -C "$builder"
    touch "$builder/.ready"
fi
prefix="$builder/.surface/apple/php-8.5.12/$target/${APPLE_DEPLOYMENT_TARGET:-17.0}/install-path"
cached_php() {
    local file base
    [[ -s "$prefix" ]] || return 1
    base="$(cat "$prefix")"
    [[ "$base" = /* && -x "$base/bin/php-config" ]] || return 1
    for file in lib/lib{php,zip,ssl,crypto}.a share/surface/{cacert.crt,PHP-LICENSE,OPENSSL-LICENSE,LIBZIP-LICENSE,MOZILLA-CA-LICENSE}; do
        [[ -s "$base/$file" ]] || return 1
    done
}
if [[ -z "${APPLE_PHP_PREFIX:-}" ]] && ! cached_php; then
    export PHP_SOURCE_ARCHIVE="${PHP_SOURCE_ARCHIVE:-$cache/php-8.5.12.tar.xz}"
    if [[ ! -f "$PHP_SOURCE_ARCHIVE" ]]; then
        part="$(mktemp "$cache/php.XXXXXXXX")"
        trap 'rm -f "$part"' EXIT
        curl --proto '=https' -fsSL --retry 3 https://www.php.net/distributions/php-8.5.12.tar.xz -o "$part"
        echo "08bc2eba2a588654ade1357174aa646b761556c862dda0678345ee29ed481209  $part" | shasum -a 256 -c -
        mv "$part" "$PHP_SOURCE_ARCHIVE"
    fi
    bash "$builder/platform/apple/build-php.sh" "$target"
fi
export APPLE_APP_OUTPUT="${APPLE_APP_OUTPUT:-$project/dist/ios/$target}"
exec bash "$builder/platform/apple/build-app.sh" "$target" "$project" "$runtime"

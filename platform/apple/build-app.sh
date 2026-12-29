#!/usr/bin/env bash
set -euo pipefail

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)"
source "$root/platform/apple/target.sh"
if [[ "$family" == tvos ]]; then
    echo "NSH does not provide a tvOS runtime at the pinned revision." >&2
    exit 1
fi
project="${2:-}"
runtime="${3:-}"
if [[ -n "$runtime" ]]; then
    runtime="$(cd -- "$runtime" && pwd -P)"
fi
overlay_args=()
if [[ -n "$project" ]]; then
    project="$(cd -- "$project" && pwd)"
fi
work="${APPLE_PHP_WORK:-$root/.surface/apple/php-8.5.12/$target/$minimum}"
prefix="${APPLE_PHP_PREFIX:-}"
if [[ -z "$prefix" && -f "$work/install-path" ]]; then
    prefix="$(cat "$work/install-path")"
fi
[[ "$prefix" = /* && -x "$prefix/bin/php-config" && -s "$prefix/lib/libphp.a" ]] || {
    echo "Build PHP first: platform/apple/build-php.sh $target" >&2; exit 1;
}
prefix="$(cd -- "$prefix" && pwd -P)"
export PHP_CONFIG="$prefix/bin/php-config"
export PHP_LIB_DIR="$prefix/lib"
export PHP_LINK_KIND=static PHP_LINK_NAME=php
PHP_LINK_LIBS="$(php "$root/platform/apple/link-options.php" "$PHP_CONFIG" "$family")"
export PHP_LINK_LIBS
resources="$prefix/share/surface"
for file in cacert.crt {PHP,LIBZIP,OPENSSL,MOZILLA-CA}-LICENSE; do
    [[ -s "$resources/$file" ]] || { echo "Missing $resources/$file; rebuild iOS PHP" >&2; exit 1; }
done
export CARGO_TARGET_DIR="${CARGO_TARGET_DIR:-$root/target/apple}"
cd "$root"
unset SURFACE_APPLE_FRAMEWORKS SURFACE_APPLE_WEAK_FRAMEWORKS SURFACE_APPLE_SWIFT_LIBS

if [[ -n "$project" ]]; then
    selection="$(php "$root/platform/apple/plugins/select.php" "$project")"
    if [[ -n "$selection" ]]; then
        plugin_sources=()
        while IFS= read -r line; do plugin_sources+=("$line"); done <<< "$selection"
        plugin_build="$CARGO_TARGET_DIR/plugin-build/$target"
        source "$root/platform/apple/plugins/libraries.sh"
        bash "$root/platform/apple/plugins/build.sh" "$target" "$plugin_build" "${plugin_sources[@]}"
        export SURFACE_APPLE_PLUGIN_REGISTRY="$plugin_build/registry.c"
        export SURFACE_APPLE_PLUGIN_LIB_DIR="$plugin_build"
        PHP_LINK_LIBS+=" static=surface_apple_plugins framework=Foundation framework=UIKit"
        for plugin in "${plugin_sources[@]}"; do
            case "${plugin%%=*}" in
                secure_storage) PHP_LINK_LIBS+=" framework=Security" ;;
                network) PHP_LINK_LIBS+=" framework=Network" ;;
                files) PHP_LINK_LIBS+=" framework=UniformTypeIdentifiers" ;;
                biometrics) PHP_LINK_LIBS+=" framework=LocalAuthentication" ;;
                haptics) PHP_LINK_LIBS+=" framework=CoreHaptics" ;;
                notifications) PHP_LINK_LIBS+=" framework=UserNotifications" ;;
                qr_scanner) PHP_LINK_LIBS+=" framework=AVFoundation framework=QuartzCore" ;;
                camera|text_to_speech) PHP_LINK_LIBS+=" framework=AVFoundation" ;;
                permissions) PHP_LINK_LIBS+=" framework=AVFoundation framework=Contacts framework=UserNotifications" ;;
                contacts) PHP_LINK_LIBS+=" framework=Contacts framework=ContactsUI" ;;
                location) PHP_LINK_LIBS+=" framework=CoreLocation" ;;
                native_maps) PHP_LINK_LIBS+=" framework=MapKit framework=CoreLocation" ;;
                calendar) PHP_LINK_LIBS+=" framework=EventKit framework=EventKitUI" ;;
                ble) PHP_LINK_LIBS+=" framework=CoreBluetooth" ;;
                nfc) PHP_LINK_LIBS+=" framework=CoreNFC" ;;
                background_tasks) PHP_LINK_LIBS+=" framework=BackgroundTasks framework=UserNotifications" ;;
                shortcuts) overlay_args+=(--ios-shortcuts) ;;
            esac
        done
        export PHP_LINK_LIBS
    fi
fi

toolchain="${RUSTUP_TOOLCHAIN:-stable}"
cargo_args=()
if ! rustup target list --toolchain "$toolchain" --installed | grep -Fxq "$target"; then
    if [[ "$family" != tvos ]]; then
        echo "Rust target $target is not installed for $toolchain." >&2; exit 1
    fi
    # tvOS is tier 3 on toolchains that do not ship a prebuilt std.
    [[ "$toolchain" == nightly* ]] || {
        echo "Use RUSTUP_TOOLCHAIN=nightly with rust-src for tvOS build-std." >&2; exit 1;
    }
    cargo_args=(-Z build-std=std)
fi
if [[ -n "$project" && "${SURFACE_FULL_RUNTIME:-0}" != 1 ]]; then
    features="$(php "$root/scripts/plugins.php" features "$project")"
    overlay_args+=(--features "$features")
    cargo_args+=(--no-default-features --features "$features")
fi
if (( ${#overlay_args[@]} )); then
    overlay="$(php "$root/scripts/prepare-nsh.php" "${overlay_args[@]}")"
    cargo_args+=(--config "paths=$overlay")
fi
rustup run "$toolchain" cargo build --locked --release --target "$target" --bin surface ${cargo_args[@]+"${cargo_args[@]}"}

output="${APPLE_APP_OUTPUT:-$root/dist/apple/$target}"
mkdir -p "$output"
stage="$(mktemp -d "$output/build.XXXXXX")"
bundle="$stage/SurfacePHP.app"
mkdir "$bundle"
cp "$CARGO_TARGET_DIR/$target/release/surface" "$bundle/surface"
cp "$root/NSH-LICENSE" "$bundle/NSH-LICENSE"
cp "$resources/"{PHP,LIBZIP,OPENSSL,MOZILLA-CA}-LICENSE "$bundle/"
if [[ -n "${SURFACE_APPLE_FRAMEWORKS:-}" ]]; then
    for framework in "$SURFACE_APPLE_FRAMEWORKS"/*.framework; do
        name="$(basename "$framework" .framework)"
        privacy="$framework/PrivacyInfo.xcprivacy"
        if [[ -f "$privacy" ]]; then
            mkdir "$bundle/$name.bundle"
            cp "$privacy" "$bundle/$name.bundle/"
        fi
    done
fi
php "$root/platform/apple/prepare-app.php" "$root" "$bundle" "$project" "$platform" "$minimum" \
    "$(xcrun --sdk "$sdk" --show-sdk-version)" "$runtime" "$resources/cacert.crt"
plutil -lint "$bundle/Info.plist"
xcrun --sdk "$sdk" lipo "$bundle/surface" -verify_arch "$arch"
xcrun --sdk "$sdk" vtool -show-build "$bundle/surface"
check_static_php "$bundle/surface"
if [[ -n "$suffix" ]]; then
    codesign --force --sign - "$bundle"
else
    if [[ -n "${APPLE_SIGN_IDENTITY:-}" ]]; then
        : "${APPLE_PROVISIONING_PROFILE:?Specify a matching provisioning profile}"
        : "${APPLE_ENTITLEMENTS:?Specify entitlements matching the provisioning profile}"
        cp "$APPLE_PROVISIONING_PROFILE" "$bundle/embedded.mobileprovision"
        codesign --force --sign "$APPLE_SIGN_IDENTITY" --entitlements "$APPLE_ENTITLEMENTS" "$bundle"
    else
        echo "Device bundle is unsigned; sign before installation." >&2
    fi
fi
if [[ "${SURFACE_APPLE_RELEASE:-0}" == 1 ]]; then
    [[ "$target" == aarch64-apple-ios && -s "$bundle/embedded.mobileprovision" ]] || exit 1
    bash "$root/platform/apple/verify-device.sh" "$bundle"
    bash "$root/platform/apple/archive-ipa.sh" "$bundle" "$output/SurfacePHP.ipa"
    echo "$output/SurfacePHP.ipa"
else
    echo "$bundle"
fi

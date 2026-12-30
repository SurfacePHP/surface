#!/usr/bin/env bash
set -euo pipefail
sdk="$(cd "${1:?Expected macOS SDK directory}" && pwd -P)"
mode="${2:?Specify smoke, macos or ios}"
work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT
export SURFACE_APP_VERSION=1.2.3 SURFACE_APP_BUILD=42
app="$work/Test App.app"
check_version() {
    [[ "$(plutil -extract CFBundleVersion raw -o - "$1")" == 42 ]]
    [[ "$(plutil -extract CFBundleShortVersionString raw -o - "$1")" == 1.2.3 ]]
}
case "$mode" in
    smoke)
        export SURFACE_MACOS_APP_ID=dev.surfacephp.signingtest SURFACE_APPLE_APP_ID=dev.surfacephp.signingtest
        unset SURFACE_MACOS_SIGN_IDENTITY APPLE_SIGN_IDENTITY
        if "$sdk/surface" build templates "$app" --platform macos --release >"$work/log" 2>&1; then exit 1; fi
        grep -F SURFACE_MACOS_SIGN_IDENTITY "$work/log"
        [[ ! -e "$app" ]]
        if "$sdk/surface" build templates --platform ios --release >"$work/log" 2>&1; then exit 1; fi
        grep -F APPLE_SIGN_IDENTITY "$work/log"
        "$sdk/surface" build templates "$app" --platform macos
        codesign --verify --deep --strict "$app"
        export SURFACE_MACOS_LABEL='Test App'
        "$sdk/surface" build templates "$work/Install.dmg" --platform macos --format dmg
        hdiutil attach -readonly -nobrowse -mountpoint "$work/mount" "$work/Install.dmg"
        trap 'hdiutil detach "$work/mount" || exit 1; rm -rf -- "$work"' EXIT
        codesign --verify --deep --strict "$work/mount/Test App.app"
        check_version "$work/mount/Test App.app/Contents/Info.plist"
        [[ "$(readlink "$work/mount/Applications")" == /Applications ]]
        hdiutil detach "$work/mount"
        trap 'rm -rf -- "$work"' EXIT
        "$sdk/surface" build templates "$work/Install.pkg" --platform=macos --format=pkg
        pkgutil --payload-files "$work/Install.pkg" >"$work/files"
        grep -F 'Test App.app/Contents/MacOS/surface.bin' "$work/files"
        pkgutil --expand-full "$work/Install.pkg" "$work/expanded"
        payload="$work/expanded/Payload/Test App.app"
        codesign --verify --deep --strict "$payload"
        check_version "$payload/Contents/Info.plist"
        cmp "$app/Contents/MacOS/surface.bin" "$payload/Contents/MacOS/surface.bin"
        if "$sdk/surface" build templates "$work/Install.pkg" --format pkg; then exit 1; fi
        if "$sdk/surface" build templates --platform ios --format ipa; then exit 1; fi
        if "$sdk/surface" build templates --platform macos --format ipa; then exit 1; fi
        unset SURFACE_MACOS_LABEL
        root="$(cd "$(dirname "$0")/.." && pwd -P)"
        if [[ -n "${SURFACE_LOCAL_CATALOG:-}" ]]; then
            # Cover the RC.6 signing failure with real dylibs, both kinds of
            # public settings, and all three formats. Verify the sealed bytes.
            mkdir -p "$work/updates/vendor/composer"
            cp "$root/templates/app.php" "$work/updates/app.php"
            cat > "$work/updates/vendor/composer/installed.json" <<'JSON'
{"packages":[
  {"name":"surfacephp/force-update","extra":{"surfacephp":{"plugin":"force_update"}}},
  {"name":"surfacephp/device","extra":{"surfacephp":{"plugin":"device","desktopSettings":["origin"]}}}
]}
JSON
            verify_settings() {
                local code="$1/Contents/Frameworks/plugins" resources="$1/Contents/Resources/plugins"
                codesign --verify --deep --strict "$1"
                [[ -f "$code/libsurface_plugin_force_update.dylib" && -f "$code/libsurface_plugin_device.dylib" ]]
                [[ "$(find "$code" -type f | wc -l)" -eq 2 ]]
                [[ "$(plutil -extract build raw -o - "$resources/force-update.json")" == 42 ]]
                [[ "$(plutil -extract url raw -o - "$resources/force-update.json")" == https://example.org/update ]]
                [[ "$(plutil -extract origin raw -o - "$resources/device.settings.json")" == https://example.org ]]
            }
            for format in app dmg pkg; do
                SURFACE_PLUGIN_CACHE="$root/.surface/plugins" SURFACE_MACOS_LABEL=Updates \
                    SURFACE_UPDATE_URL=https://example.org/update SURFACE_DEVICE_ORIGIN=https://example.org \
                    "$sdk/surface" build "$work/updates" "$work/Updates.$format" --format "$format"
            done
            verify_settings "$work/Updates.app"
            hdiutil attach -readonly -nobrowse -mountpoint "$work/updates-mount" "$work/Updates.dmg"
            trap 'hdiutil detach "$work/updates-mount" || exit 1; rm -rf -- "$work"' EXIT
            verify_settings "$work/updates-mount/Updates.app"
            hdiutil detach "$work/updates-mount"
            trap 'rm -rf -- "$work"' EXIT
            pkgutil --expand-full "$work/Updates.pkg" "$work/updates-expanded"
            verify_settings "$work/updates-expanded/Payload/Updates.app"
            echo '{"build":"43"}' > "$work/Updates.app/Contents/Resources/plugins/force-update.json"
            if codesign --verify --deep --strict "$work/Updates.app"; then
                echo 'Tampered settings accepted' >&2
                exit 1
            fi
            echo 'PASS signed settings: APP, DMG, PKG, tampering rejected'
        fi
        mkdir -p "$work/project/vendor/composer"
        touch "$work/project/app.php"
        cat > "$work/project/vendor/composer/installed.json" <<'JSON'
{"packages":[
  {"name":"example/scanner","extra":{"surfacephp":{"plugin":"scanner","ios":{"infoPlist":{
    "NSCameraUsageDescription":"Scan a page",
    "NSLocationWhenInUseUsageDescription":"Select a place",
    "NSLocationAlwaysAndWhenInUseUsageDescription":"Notify on arrival"
  }}}}},
  {"name":"example/features","extra":{"surfacephp":{"features":["camera","location","push"]}}},
  {"name":"example/tasks","extra":{"surfacephp":{"plugin":"background_tasks"}}},
  {"name":"example/links","extra":{"surfacephp":{"plugin":"deep_links"}}},
  {"name":"example/messaging","extra":{"surfacephp":{"plugin":"firebase"}}}
]}
JSON
        SURFACE_APPLE_BACKGROUND_AUDIO=1 SURFACE_APPLE_NSCameraUsageDescription='Capture and scan' \
            SURFACE_APPLE_NSLocationWhenInUseUsageDescription='Locate and select' \
            php "$root/platform/apple/prepare-app.php" "$root" "$work/stage" "$work/project" iPhoneOS 17.0 18.0 \
                "$sdk/Surface.app/Contents/Resources/sdk"
        plist="$work/stage/Info.plist"
        [[ "$(plutil -extract CFBundleURLTypes.0.CFBundleURLSchemes.0 raw -o - "$plist")" == "$SURFACE_APPLE_APP_ID" ]]
        [[ "$(plutil -extract FirebaseMessagingAutoInitEnabled raw -o - "$plist")" == false ]]
        [[ "$(plutil -extract FirebaseAppDelegateProxyEnabled raw -o - "$plist")" == false ]]
        [[ "$(plutil -extract NSCameraUsageDescription raw -o - "$plist")" == 'Capture and scan' ]]
        [[ "$(plutil -extract NSLocationWhenInUseUsageDescription raw -o - "$plist")" == 'Locate and select' ]]
        [[ "$(plutil -extract NSLocationAlwaysAndWhenInUseUsageDescription raw -o - "$plist")" == 'Notify on arrival' ]]
        for mode in audio fetch remote-notification; do
            plutil -extract UIBackgroundModes json -o - "$plist" | grep -F "\"$mode\""
        done
        ;;
    macos)
        "$sdk/surface" build templates "$app" --platform macos --release
        check_version "$app/Contents/Info.plist"
        codesign --verify --deep --strict "$app"
        codesign -dv --verbose=4 "$app" 2>&1 | grep -F "Authority=$SURFACE_MACOS_SIGN_IDENTITY"
        ;;
    ios)
        export APPLE_APP_OUTPUT="$work/output"
        "$sdk/surface" build templates --platform ios --release --format ipa
        ditto -x -k "$APPLE_APP_OUTPUT/SurfacePHP.ipa" "$work/unpacked"
        device="$work/unpacked/Payload/SurfacePHP.app"
        check_version "$device/Info.plist"
        cmp "$APPLE_PROVISIONING_PROFILE" "$device/embedded.mobileprovision"
        bash platform/apple/verify-device.sh "$device"
        ;;
    *) exit 2 ;;
esac

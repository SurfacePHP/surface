#!/usr/bin/env bash
set -euo pipefail
[[ "$RUNNER_ENVIRONMENT" == github-hosted && "$GITHUB_REPOSITORY" == SurfacePHP/surface &&
    "$GITHUB_EVENT_NAME" == push && -z "${GH_TOKEN:-}${GITHUB_TOKEN:-}" && -s reports/media/input.json ]]
project="$(cd "$RUNNER_TEMP/mobile" && pwd -P)"
cmp tests/runtime/mobile-media/app.php "$project/app.php"
if [[ "$1" == ios ]]; then
    [[ "$APPLE_TARGET" == aarch64-apple-ios-sim && "$RUNNER_OS" == macOS ]]
    export SURFACE_APPLE_APP_ID=dev.surfacephp.mediachecks SURFACE_APPLE_LABEL="Media Checks"
    export APPLE_APP_OUTPUT="$RUNNER_TEMP/media-app"
    [[ ! -e "$APPLE_APP_OUTPUT" && ! -L "$APPLE_APP_OUTPUT" ]]
    bash platform/apple/build-app.sh "$APPLE_TARGET" "$project"
    bundle="$(find "$APPLE_APP_OUTPUT" -name SurfacePHP.app -type d -print -quit)"
    [[ "$(plutil -extract CFBundleIdentifier raw "$bundle/Info.plist")" == "$SURFACE_APPLE_APP_ID" ]]
    codesign --verify --strict --deep "$bundle"
    cmp "$project/app.php" "$bundle/surface-app/app/project/app.php"
    cmp "$project/sample.php" "$bundle/surface-app/app/project/sample.php"
    for file in image-cropper/src/ImageCropper.php printing/src/Printing.php audio-recorder/src/AudioRecorder.php; do
        cmp "$project/vendor/surfacephp/$file" "$bundle/surface-app/app/project/vendor/surfacephp/$file"
    done
    shasum -a 256 "$bundle/surface" "$bundle/surface-app/app/project/app.php"
    xcrun simctl list devices available -j > "$RUNNER_TEMP/devices.json"
    device="$(php tests/simulator.php "$RUNNER_TEMP/devices.json")"
    xcrun simctl bootstatus "$device" -b
    trap 'xcrun simctl shutdown "$device" || true' EXIT
    xcrun simctl install "$device" "$bundle"
    php tests/ios-simulator.php launch "$device" "$SURFACE_APPLE_APP_ID"
    data="$(xcrun simctl get_app_container "$device" "$SURFACE_APPLE_APP_ID" data)"
    result="$data/Library/Application Support/SurfacePHP/media.json"
    for attempt in {1..90}; do
        [[ -s "$result" ]] && break
        if [[ "$attempt" == 90 ]]; then echo "Missing crop results" >&2; exit 1; fi
        sleep 1
    done
    cp "$result" reports/media/media.json
    php tests/mobile-media.php ios
    xcrun simctl terminate "$device" "$SURFACE_APPLE_APP_ID"
    exit 0
fi

[[ "$1" == android && "$RUNNER_OS" == Linux ]]
export SURFACE_ANDROID_PROJECT="$project" SURFACE_ANDROID_OUTPUT="$PWD/dist/media.apk"
export SURFACE_ANDROID_APP_ID=dev.surfacephp.mediachecks SURFACE_ANDROID_LABEL="Media Checks"
export SURFACE_ANDROID_VERSION_NAME=2.3.1 SURFACE_ANDROID_VERSION_CODE=4060400
(
    # Only this disposable emulator build permits run-as to read its own files.
    manifest=platform/android/AndroidManifest.xml
    gradle=platform/android/libraries.gradle
    cp "$manifest" "$RUNNER_TEMP/original.xml"
    cp "$gradle" "$RUNNER_TEMP/original.gradle"
    trap 'cp "$RUNNER_TEMP/original.xml" "$manifest"; cp "$RUNNER_TEMP/original.gradle" "$gradle"' EXIT
    sed -i '/buildTypes.release.minifyEnabled/a\    buildTypes.release.debuggable = true' "$gradle"
    sed -i 's/<application android:label=/<application android:debuggable="true" android:label=/' "$manifest"
    grep -q 'android:debuggable="true"' "$manifest"
    bash platform/android/build-apk.sh x86_64
)
git diff --exit-code -- platform/android/AndroidManifest.xml platform/android/libraries.gradle
[[ -w /dev/kvm && -s .surface/android/avd/SurfacePHP_MVP.avd/config.ini ]]
export SURFACE_ANDROID_PARTITION_MB=2048 SURFACE_ANDROID_EPHEMERAL=1
export SURFACE_ANDROID_EMULATOR_SDK="$ANDROID_SDK_ROOT"
export SURFACE_ANDROID_TEST_WORK="$RUNNER_TEMP/media-emulator"
bash tests/run-android-emulator.sh suite php tests/android-media.php

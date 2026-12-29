#!/usr/bin/env bash
set -euo pipefail
[[ "$GITHUB_ACTIONS" == true && "$APPLE_TARGET" == aarch64-apple-ios-sim ]]
export SURFACE_APPLE_APP_ID=dev.surfacephp.probes
export SURFACE_APPLE_LABEL="Mobile Probes"
bash platform/apple/build-app.sh "$APPLE_TARGET" "$RUNNER_TEMP/mobile"
bundle="$(find "dist/apple/$APPLE_TARGET" -name SurfacePHP.app -type d -print -quit)"
codesign --verify --strict --deep "$bundle"
xcrun simctl list devices available -j > "$RUNNER_TEMP/devices.json"
device="$(php tests/simulator.php "$RUNNER_TEMP/devices.json")"
xcrun simctl bootstatus "$device" -b
trap 'xcrun simctl shutdown "$device" || true' EXIT
xcrun simctl install "$device" "$bundle"
for phase in 1 2; do
    php tests/ios-simulator.php launch "$device" "$SURFACE_APPLE_APP_ID"
    data="$(xcrun simctl get_app_container "$device" "$SURFACE_APPLE_APP_ID" data)"
    result="$data/Library/Application Support/SurfacePHP/probe-$phase.json"
    for attempt in {1..90}; do
        [[ -s "$result" ]] && break
        if [[ "$phase" == 2 && "$attempt" == 10 ]]; then
            php tests/ios-simulator.php launch "$device" "$SURFACE_APPLE_APP_ID"
        fi
        sleep 1
    done
    cp "$result" "reports/probe-$phase.json"
    php packages/mobile/check.php ios "$phase" "reports/probe-$phase.json"
    xcrun simctl terminate "$device" "$SURFACE_APPLE_APP_ID"
done

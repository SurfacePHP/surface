#!/usr/bin/env bash
set -euo pipefail
device="$1"
app="${SURFACE_APPLE_APP_ID:?}"
open -a "$DEVELOPER_DIR/Applications/Simulator.app" --args -CurrentDeviceUDID "$device"
tools="$RUNNER_TEMP/ads-tools"
mkdir -p "$tools"
curl -fsSL --retry 3 https://github.com/cameroncooke/AXe/releases/download/v2.3.0/AXe-macOS-v2.3.0-universal.tar.gz -o "$tools/axe.tgz"
echo "30ce35792b98bf65374383ff68c764a55241402b4948f8bf660b156ddcb0357a  $tools/axe.tgz" | shasum -a 256 -c -
tar -xzf "$tools/axe.tgz" -C "$tools"
data="$(xcrun simctl get_app_container "$device" "$app" data)"
failed=0
for format in banner interstitial rewarded; do
    result="$data/Library/Application Support/SurfacePHP/$format.json"
    SIMCTL_CHILD_AD_TEST_FORMAT="$format" xcrun simctl launch --terminate-running-process \
        --stderr="$PWD/artifacts/$format.log" "$device" "$app"
    for attempt in {1..100}; do
        [[ -s "$result" ]] && break
        sleep 1
        if [[ "$format" == banner ]]; then continue; fi
        if (( attempt == 8 )); then
            xcrun simctl io "$device" screenshot "artifacts/$format-show.png"
        fi
        if [[ "$format" == rewarded && "$attempt" -lt 45 ]]; then continue; fi
        if (( attempt % 5 == 0 )); then
            xcrun simctl io "$device" screenshot "artifacts/$format-close.png"
            tree="artifacts/$format-ui.json"
            "$tools/axe" describe-ui --udid "$device" > "$tree" || continue
            # Google's demo WebView exposes a disabled, sometimes mirrored AX button.
            # Use the visible X only on the verified test creative and device size.
            if jq -e 'any(..|objects; .AXLabel=="Test mode") and
                any(..|objects; .AXLabel=="Close Advertisement") and
                any(..|objects; .type=="Application" and .frame.width==402 and .frame.height==874)' "$tree" >/dev/null; then
                "$tools/axe" tap --udid "$device" -x 378 -y 86 || continue
            fi
        fi
    done
    xcrun simctl io "$device" screenshot "artifacts/$format.png"
    if [[ ! -s "$result" ]]; then
        echo "::error::No PHP result for $format"
        failed=1
        continue
    fi
    cp "$result" artifacts/
    jq -e '.error == null and (if .format == "rewarded" then
        .result.earned == true and .result.amount > 0 and (.result.type | length > 0)
        else .result == true end)' "$result" || failed=1
    cat "$result"
done
exit "$failed"

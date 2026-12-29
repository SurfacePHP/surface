#!/usr/bin/env bash
set -euo pipefail
[[ "$ANDROID_SERIAL" == emulator-5560 && "$SURFACE_ANDROID_EPHEMERAL" == 1 && "$GITHUB_ACTIONS" == true ]]
device=(adb -P 5038 -s "$ANDROID_SERIAL")
[[ "$("${device[@]}" shell getprop ro.kernel.qemu | tr -d '\r')" == 1 ]]
id=dev.surfacephp.probes
"${device[@]}" install dist/mobile-probes.apk
"${device[@]}" reverse tcp:18766 tcp:18766
trap '"${device[@]}" reverse --remove tcp:18766; "${device[@]}" shell dumpsys battery reset' EXIT
date -u
"${device[@]}" shell date -u
for phase in 1 2; do
    if [[ "$phase" == 1 ]]; then
        level=37 status=3
    else
        level=84 status=2
    fi
    "${device[@]}" shell dumpsys battery set level "$level"
    "${device[@]}" shell dumpsys battery set status "$status"
    "${device[@]}" shell am start -W -n "$id/dev.surfacephp.app.SurfaceActivity"
    result="reports/probe-$phase.json"
    for attempt in {1..90}; do
        if "${device[@]}" shell run-as "$id" test -s "files/probe-$phase.json"; then
            "${device[@]}" exec-out run-as "$id" cat "files/probe-$phase.json" > "$result"
            break
        fi
        if [[ "$phase" == 2 && "$attempt" == 10 ]]; then
            "${device[@]}" shell am start -W -n "$id/dev.surfacephp.app.SurfaceActivity"
        fi
        sleep 1
    done
    [[ -s "$result" ]] || { "${device[@]}" logcat -d -t 120; exit 1; }
    php packages/mobile/check.php android "$phase" "$result"
    "${device[@]}" shell am force-stop "$id"
done

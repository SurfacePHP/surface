#!/usr/bin/env bash
set -euo pipefail

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
work="${SURFACE_ANDROID_TEST_WORK:-$root/.surface/android}"
mkdir -p -- "$work"
if [[ "${1:-}" == window || "${1:-}" == adaptive ]]; then
    export SURFACE_ANDROID_EPHEMERAL=1
fi
if [[ "${1:-}" == providers || "${1:-}" == checks ]]; then
    export SURFACE_ANDROID_EPHEMERAL=1
    mkdir -p "$work"
    bash "$root/tests/android-provider/build.sh" "$work/fixture.apk"
fi
sdk="${SURFACE_ANDROID_EMULATOR_SDK:-$root/.surface/android/emulator-sdk}"
port=5038
serial=emulator-5560
[[ -x "$sdk/platform-tools/adb" ]] || {
    echo "Install platform-tools in the emulator SDK: $sdk" >&2
    exit 1
}
# Suite commands and PHP probes also invoke adb by name. Keep every
# client on the same SDK even when the caller has a minimal PATH.
export PATH="$sdk/platform-tools:$PATH"
export ANDROID_HOME="$sdk" ANDROID_SDK_ROOT="$sdk"
export ANDROID_AVD_HOME="$work/avd" ANDROID_USER_HOME="$work/user-home"
export ANDROID_ADB_SERVER_PORT="$port" ADB_SERVER_PORT="$port"
if [[ -n "${SURFACE_ANDROID_TEST_WORK:-}" ]]; then
    [[ "${SURFACE_ANDROID_EPHEMERAL:-0}" == 1 ]] || { echo 'Isolated tests require ephemeral storage' >&2; exit 1; }
    # Copy hardware settings only. Do not import an existing emulator's data,
    # snapshots, keys or lock files into an acceptance run.
    source_config="$root/.surface/android/avd/SurfacePHP_MVP.avd/config.ini"
    mkdir -p -- "$ANDROID_AVD_HOME/SurfacePHP_MVP.avd" "$ANDROID_USER_HOME" "$work/home"
    cp "$source_config" "$ANDROID_AVD_HOME/SurfacePHP_MVP.avd/config.ini"
    if [[ "${SURFACE_ANDROID_SMALL_DISPLAY:-0}" == 1 ]]; then
        # Keep the same logical size with smaller offscreen GPU buffers. Only
        # use this profile for tests without fixed physical pixel coordinates.
        sed -i -E 's/^hw.lcd.width *=.*/hw.lcd.width = 540/;s/^hw.lcd.height *=.*/hw.lcd.height = 1200/;s/^hw.lcd.density *=.*/hw.lcd.density = 210/' \
            "$ANDROID_AVD_HOME/SurfacePHP_MVP.avd/config.ini"
    fi
    printf 'avd.ini.encoding=UTF-8\npath=%s\ntarget=android-35\n' "$ANDROID_AVD_HOME/SurfacePHP_MVP.avd" > "$ANDROID_AVD_HOME/SurfacePHP_MVP.ini"
    export HOME="$work/home" ANDROID_EMULATOR_HOME="$work/user-home"
    unset ANDROID_SERIAL ADB_VENDOR_KEYS ADB_SERVER_SOCKET
    if (exec 4<>/dev/tcp/127.0.0.1/5038) 2>/dev/null; then
        echo "Refusing to reuse an active ADB server" >&2
        exit 1
    fi
fi

[[ -x "$sdk/emulator/emulator" && -f "$ANDROID_AVD_HOME/SurfacePHP_MVP.ini" ]] || {
    echo "Run bash tests/setup-android-emulator.sh first." >&2
    exit 1
}
adb -P "$port" start-server
if adb -P "$port" devices | grep -q "^$serial[[:space:]]"; then
    echo "Private emulator already exists; run tests/android-gui.php against it directly." >&2
    exit 1
fi

partition=()
radio=()
camera=()
if [[ "${1:-}" == go || "${1:-}" == suite || -n "${SURFACE_GO_TEST_APK:-}" ]]; then
    # Keep the scanner fixture independent of the runner's virtual scene and GPU.
    camera=(-camera-back emulated)
fi
if [[ -n "${SURFACE_ANDROID_CAMERA_IMAGE:-}" ]]; then
    [[ "${1:-}" == suite && -n "${SURFACE_ANDROID_TEST_WORK:-}" &&
        -f "$SURFACE_ANDROID_CAMERA_IMAGE" ]] || { echo 'Expected an isolated camera image fixture' >&2; exit 2; }
    camera=(-camera-back "imagefile:$(realpath -- "$SURFACE_ANDROID_CAMERA_IMAGE")")
fi
if [[ "${1:-counter}" == ble ]]; then
    export NETSIM_HCI_PORT=17307
    radio=(-netsim-args --no-test-beacons)
fi
if [[ -n "${SURFACE_ANDROID_PARTITION_MB:-}" ]]; then
    partition=(-partition-size "$SURFACE_ANDROID_PARTITION_MB")
fi
if [[ -n "${SURFACE_ANDROID_RAM_MB:-}" ]]; then
    [[ "$SURFACE_ANDROID_RAM_MB" =~ ^[1-9][0-9]{3}$ && "$SURFACE_ANDROID_RAM_MB" -ge 1536 ]] ||
        { echo 'Use at least 1536 MiB for the test AVD' >&2; exit 2; }
    partition+=(-memory "$SURFACE_ANDROID_RAM_MB")
fi
data=""
if [[ "${SURFACE_ANDROID_EPHEMERAL:-0}" == 1 ]]; then
    data="$(mktemp -d "$work/emulator-data.XXXXXXXX")"
    partition+=(-data "$data/userdata-qemu.img" -cache "$data/cache.img")
fi
"$sdk/emulator/emulator" -avd SurfacePHP_MVP -port 5560 -no-window \
    -no-audio -no-boot-anim -gpu swiftshader_indirect -accel on -no-snapshot \
    "${partition[@]}" -no-metrics "${radio[@]}" "${camera[@]}" \
    > "$work/emulator.log" 2>&1 &
pid=$!
cleanup() {
    if kill -0 "$pid" 2>/dev/null; then
        adb -P "$port" -s "$serial" emu kill >/dev/null 2>&1 || kill "$pid" 2>/dev/null || true
        wait "$pid" || true
    fi
    if [[ -n "${data:-}" && "$data" == "$work"/emulator-data.???????? ]]; then
        rm -rf -- "$data"
    fi
    if [[ -n "${SURFACE_ANDROID_TEST_WORK:-}" ]]; then
        adb -P "$port" kill-server || true
    fi
}
trap cleanup EXIT
if ! timeout "${SURFACE_ANDROID_BOOT_TIMEOUT:-300}s" bash -c '
    until [[ "$(adb -P 5038 -s emulator-5560 shell getprop sys.boot_completed | tr -d "\r")" == 1 ]]; do
        kill -0 "$1" 2>/dev/null || exit 1
        sleep 2
    done
' bash "$pid"; then
    tail -80 "$work/emulator.log" >&2
    exit 1
fi
adb -P "$port" -s "$serial" shell wm dismiss-keyguard
if [[ -n "$data" && "${1:-}" == suite ]]; then
    # Low-RAM images may report boot completion before telephony is registered.
    # Leave network isolation and all subsequent svc commands mandatory.
    device=(adb -P "$port" -s "$serial")
    deadline=$((SECONDS + 120))
    while :; do
        kill -0 "$pid" || exit 1
        missing=()
        for service in package wifi phone; do
            response="$(timeout 5 "${device[@]}" shell service check "$service" || true)"
            [[ "${response%$'\r'}" == "Service $service: found" ]] || missing+=("$service")
        done
        home="$(timeout 5 "${device[@]}" shell cmd package resolve-activity --brief \
            -a android.intent.action.MAIN -c android.intent.category.HOME || true)"
        [[ "$home" == */* ]] || missing+=(HOME)
        ((${#missing[@]})) || break
        if ((SECONDS >= deadline)); then
            echo "Android services unavailable after boot: ${missing[*]}" >&2
            exit 1
        fi
        sleep 2
    done
fi
if [[ -n "$data" && ( -n "${SURFACE_GO_TEST_APK:-}" || "${1:-}" == suite ) ]]; then
    # Avoid overlapping Android window transitions with camera surface creation on SwiftShader.
    for scale in window_animation_scale transition_animation_scale animator_duration_scale; do
        adb -P "$port" -s "$serial" shell settings put global "$scale" 0
    done
fi
case "${1:-counter}" in
    suite)
        [[ -n "$data" && -n "${SURFACE_ANDROID_TEST_WORK:-}" && $# -gt 1 ]] ||
            { echo 'Supply a command, SURFACE_ANDROID_TEST_WORK and SURFACE_ANDROID_EPHEMERAL=1' >&2; exit 2; }
        shift
        export ANDROID_SERIAL="$serial"
        "$@"
        ;;
    accessibility)
        php "$root/tests/android-accessibility.php" "$serial" "$port" "${2:?Pass the Window APK}"
        ;;
    web-app)
        php "$root/tests/android-web.php" "$serial" "$port" "${2:?Pass the Web Mode APK}" "$work" "${3:-symfony}"
        ;;
    web-probe)
        device=(adb -P "$port" -s "$serial")
        "${device[@]}" install -r "${2:?Pass the web probe APK}"
        "${device[@]}" logcat -c
        "${device[@]}" shell am start -W -n dev.surfacephp.webprobe/.ProbeActivity
        timeout 30 "${device[@]}" logcat -m 1 -e 'PROBE (PASS|FAIL)' -s SurfaceWebProbe > "$work/web-probe.log"
        grep 'PROBE PASS' "$work/web-probe.log"
        for attempt in {1..20}; do
            "${device[@]}" exec-out screencap -p > "$work/web-probe.png"
            if tesseract "$work/web-probe.png" stdout --psm 11 2>/dev/null | grep -i '8.5.12'; then
                exit 0
            fi
            sleep 0.5
        done
        exit 1
        ;;
    checks)
        php "$root/tests/android-checks.php" "${2:?Pass the checks APK}" "$work/fixture.apk"
        ;;
    providers)
        php "$root/tests/android-providers.php" "${2:?Pass the intents APK}" "$work/fixture.apk"
        ;;
    intents)
        [[ -n "$data" ]] || { echo "Use SURFACE_ANDROID_EPHEMERAL=1 for the contacts fixture" >&2; exit 1; }
        php "$root/tests/android-intents.php" "$serial" "$port" "${2:?Pass the intents probe APK}"
        ;;
    ble)
        php "$root/tests/android-ble.php" \
            "$serial" "$port" "${2:?Pass the Android radio probe APK}"
        ;;
    adaptive|window)
        php "$root/tests/android-adaptive.php" "$port" "$serial" "${2:?Pass the example APK}" "$1"
        ;;
    counter)
        php "$root/tests/android-gui.php" --serial "$serial" --port "$port" --lifecycle \
            --apk "${2:-$root/dist/surface-android.apk}" --package "${3:-dev.surfacephp.app}"
        if [[ -n "${SURFACE_GO_TEST_APK:-}" ]]; then
            adb -P "$port" -s "$serial" shell am force-stop "${3:-dev.surfacephp.app}"
            php "$root/tests/android-go.php" --serial "$serial" --port "$port" \
                --apk "$SURFACE_GO_TEST_APK" --artifacts "$work/go-api-test"
        fi
        ;;
    todo)
        [[ $# -ge 2 ]] || { echo "Usage: $0 todo <apk> [package]" >&2; exit 2; }
        php "$root/tests/android-todo.php" --serial "$serial" --port "$port" \
            --apk "$2" --package "${3:-dev.surfacephp.app}" --reset-data
        ;;
    device)
        [[ $# -ge 2 ]] || { echo "Usage: $0 device <apk> [package]" >&2; exit 2; }
        php "$root/tests/android-device.php" --serial "$serial" --port "$port" \
            --apk "$2" --package "${3:-dev.surfacephp.device}"
        ;;
    native)
        [[ $# -ge 2 ]] || { echo "Usage: $0 native <apk> [package]" >&2; exit 2; }
        php "$root/tests/android-native.php" --serial "$serial" --port "$port" \
            --apk "$2" --package "${3:-dev.surfacephp.nativeapi}" \
            --artifacts "$work/native-api-test"
        ;;
    go)
        [[ $# -ge 2 ]] || { echo "Usage: $0 go <apk>" >&2; exit 2; }
        php "$root/tests/android-go.php" --serial "$serial" --port "$port" \
            --apk "$2" --artifacts "$work/go-api-test"
        ;;
    prebuilt)
        php "$root/tests/android-gui.php" --serial "$serial" --port "$port" --lifecycle \
            --apk "$root/dist/surface-prebuilt-plain.apk" --package dev.surfacephp.prebuiltplain \
            --artifacts "$work/prebuilt-plain-test"
        php "$root/tests/android-device.php" --serial "$serial" --port "$port" \
            --apk "$root/dist/surface-prebuilt-device.apk" --package dev.surfacephp.prebuiltdevice
        ;;
    *)
        echo "Unknown Android GUI test: $1" >&2
        exit 2
        ;;
esac

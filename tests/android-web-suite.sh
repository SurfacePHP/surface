#!/usr/bin/env bash
# Called under run-android-emulator.sh suite, never on an attached phone.
set -euo pipefail
[[ "${ANDROID_SERIAL:-}" == emulator-5560 && "${ADB_SERVER_PORT:-}" == 5038 && "${SURFACE_ANDROID_EPHEMERAL:-}" == 1 ]]
root="$(cd -- "$(dirname -- "$0")/.." && pwd)"
evidence="${1:?Pass a fresh evidence directory}"
shift
mkdir -p -- "$evidence"
adb -P 5038 -s emulator-5560 shell svc wifi disable
adb -P 5038 -s emulator-5560 shell svc data disable
adb -P 5038 -s emulator-5560 shell getprop ro.build.version.sdk > "$evidence/api.txt"
failed=0
for pair in "$@"; do
    name="${pair%%=*}"
    apk="${pair#*=}"
    case "$name" in webplain|laravel|symfony) ;; *) exit 2;; esac
    export SURFACE_ANDROID_TEST_ARTIFACTS="$evidence/$name"
    mkdir -p "$SURFACE_ANDROID_TEST_ARTIFACTS"
    sha256sum "$apk"
    if ! php "$root/tests/android-web.php" emulator-5560 5038 "$apk" "$SURFACE_ANDROID_TEST_ARTIFACTS" "$name" \
        2>&1 | tee "$SURFACE_ANDROID_TEST_ARTIFACTS/probe.log"; then
        failed=1
        adb -P 5038 -s emulator-5560 exec-out screencap -p > "$SURFACE_ANDROID_TEST_ARTIFACTS/failure.png"
    fi
    adb -P 5038 -s emulator-5560 logcat -d -s SurfaceWeb AndroidRuntime > "$SURFACE_ANDROID_TEST_ARTIFACTS/runtime.log"
    if adb -P 5038 -s emulator-5560 shell ps -A -o ARGS | grep -F "dev.surfacephp.$name-" | grep -q 'libsurface_php_cli'; then
        echo "$name: PHP backend survived force-stop" >&2
        failed=1
    fi
done
exit "$failed"

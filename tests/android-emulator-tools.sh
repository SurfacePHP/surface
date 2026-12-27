#!/usr/bin/env bash
# Exercise the runner's preflight without starting a device or an ADB server.
set -euo pipefail
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT
export SURFACE_ANDROID_EMULATOR_SDK="$work/SDK Ω"
export SURFACE_ANDROID_TEST_WORK="$work/isolated" SURFACE_ANDROID_EPHEMERAL=1
sdk="$SURFACE_ANDROID_EMULATOR_SDK"
config="$work/.surface/android/avd/SurfacePHP_MVP.avd"
mkdir -p "$sdk/emulator" "$sdk/platform-tools" "$work/tests" "$config" "$work/other"
cp "$root/tests/run-android-emulator.sh" "$work/tests/"
touch "$config/config.ini"
printf '#!/bin/bash\nexit 98\n' > "$sdk/emulator/emulator"
printf '#!/bin/bash\nexit 97\n' > "$work/other/adb"
chmod +x "$sdk/emulator/emulator" "$work/other/adb"
export PATH="$work/other:/usr/bin:/bin"
run() {
    bash "$work/tests/run-android-emulator.sh" suite false >"$work/out" 2>&1 && return 1
    [[ $? == "$1" ]] || { cat "$work/out" >&2; return 1; }
}
run 1
grep -F 'Install platform-tools in the emulator SDK' "$work/out"
cat > "$sdk/platform-tools/adb" <<'SH'
#!/bin/bash
set -eu
[[ "$*" == '-P 5038 start-server' && "$ADB_SERVER_PORT" == 5038 ]]
[[ "$(bash -c 'command -v adb')" == "$ANDROID_HOME/platform-tools/adb" ]]
echo 'Selected SDK platform-tools and the private ADB port'
exit 42
SH
chmod +x "$sdk/platform-tools/adb"
run 42
grep -F 'Selected SDK platform-tools and the private ADB port' "$work/out"

# Simulate a low-RAM boot where Android reports completion before telephony.
cat > "$sdk/emulator/emulator" <<'SH'
#!/bin/bash
exec sleep 30
SH
cat > "$sdk/platform-tools/adb" <<'SH'
#!/bin/bash
set -eu
[[ "$1 $2" == '-P 5038' ]]
shift 2
case "$*" in
    start-server|devices|kill-server) exit 0 ;;
esac
[[ "$1 $2" == '-s emulator-5560' ]]
shift 2
case "$*" in
    'emu kill') exit 1 ;;
    'shell getprop sys.boot_completed') echo 1 ;;
    'shell wm dismiss-keyguard'|'shell settings put global '*) ;;
    'shell service check phone')
        if [[ -e "$SURFACE_ANDROID_TEST_WORK/late" ]]; then
            touch "$SURFACE_ANDROID_TEST_WORK/ready"
            echo 'Service phone: found'
        else
            touch "$SURFACE_ANDROID_TEST_WORK/late"
            echo 'Service phone: not found'
        fi ;;
    'shell service check wifi'|'shell service check package') echo "Service $4: found" ;;
    'shell cmd package resolve-activity '*) echo 'example.launcher/.Home' ;;
    *) exit 99 ;;
esac
SH
timeout 15 bash "$work/tests/run-android-emulator.sh" suite test -e "$SURFACE_ANDROID_TEST_WORK/ready"

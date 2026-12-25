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

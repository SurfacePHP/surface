#!/usr/bin/env bash
set -euo pipefail

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
source_sdk="${ANDROID_SDK_ROOT:-${ANDROID_HOME:-$HOME/Android/Sdk}}"
work="$root/.surface/android"
sdk="${SURFACE_ANDROID_EMULATOR_SDK:-$work/emulator-sdk}"
image='system-images;android-35;google_apis;x86_64'

mkdir -p "$sdk" "$work/avd" "$work/user-home"
if [[ "$sdk" != "$source_sdk" ]]; then
    for directory in licenses cmdline-tools platform-tools; do
        if [[ "$directory" == platform-tools && ! -x "$source_sdk/platform-tools/adb" ]]; then
            continue # sdkmanager will install it in the isolated SDK.
        fi
        if [[ ! -d "$sdk/$directory" ]]; then
            cp -a "$source_sdk/$directory" "$sdk/"
        fi
    done
fi

if [[ ! -x "$sdk/platform-tools/adb" || ! -x "$sdk/emulator/emulator" ||
      ! -f "$sdk/system-images/android-35/google_apis/x86_64/system.img" ]]; then
    "$sdk/cmdline-tools/latest/bin/sdkmanager" --sdk_root="$sdk" platform-tools emulator "$image"
fi
"$sdk/platform-tools/adb" version

export ANDROID_HOME="$sdk" ANDROID_SDK_ROOT="$sdk"
export ANDROID_AVD_HOME="$work/avd" ANDROID_USER_HOME="$work/user-home"
if [[ ! -f "$ANDROID_AVD_HOME/SurfacePHP_MVP.ini" ]]; then
    printf 'no\n' | "$sdk/cmdline-tools/latest/bin/avdmanager" create avd \
        -n SurfacePHP_MVP -k "$image" -d pixel_6
    if [[ -n "${SURFACE_ANDROID_PARTITION_MB:-}" ]]; then
        config="$ANDROID_AVD_HOME/SurfacePHP_MVP.avd/config.ini"
        sed -i '/^disk\.dataPartition\.size=/d' "$config"
        printf '\ndisk.dataPartition.size=%sM\n' "$SURFACE_ANDROID_PARTITION_MB" >> "$config"
    fi
fi
"$sdk/emulator/emulator" -accel-check

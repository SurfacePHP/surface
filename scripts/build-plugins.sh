#!/usr/bin/env bash
set -euo pipefail

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
cache="${SURFACE_PLUGIN_CACHE:-$root/.surface/plugins}"
cache="$(realpath -m -- "$cache")"
manifest="$root/plugins/device/Cargo.toml"
target_dir="${SURFACE_PLUGIN_TARGET:-$root/.surface/plugin-target}/device"
sdk="${ANDROID_SDK_ROOT:-${ANDROID_HOME:-$HOME/Android/Sdk}}"
ndk="${ANDROID_NDK_HOME:-$sdk/ndk/25.2.9519653}"
llvm="$ndk/toolchains/llvm/prebuilt/linux-x86_64/bin"
library=libsurface_plugin_device.so

if [[ "${1:-}" == --help ]]; then
    echo "Usage: bash scripts/build-plugins.sh [linux|arm64-v8a|x86_64 ...]"
    echo "Builds installed Linux native plugin sources and the Device plugin for both Android ABIs by default."
    echo "Java plugins are compiled by the Android APK builder when installed with Composer."
    echo "Outputs to SURFACE_PLUGIN_CACHE or .surface/plugins."
    exit 0
fi
if [[ $# -eq 0 ]]; then set -- linux arm64-v8a x86_64; fi
for platform in "$@"; do
    case "$platform" in
        linux)
            for plugin in "$root"/plugins/* "$root"/packages/*; do
                [[ -d "$plugin" ]] || continue
                slug="$(basename "$plugin")"
                if [[ "$slug" == device ]]; then
                    plugin_manifest="$manifest"
                else
                    plugin_manifest="$plugin/native/linux/Cargo.toml"
                fi
                [[ -f "$plugin_manifest" ]] || continue
                plugin_target="${SURFACE_PLUGIN_TARGET:-$root/.surface/plugin-target}/linux"
                plugin_library="libsurface_plugin_${slug//-/_}.so"
                cargo build --locked --manifest-path "$plugin_manifest" --target-dir "$plugin_target" --release
                install -D -m 644 "$plugin_target/release/$plugin_library" "$cache/linux/$plugin_library"
                echo "Built $cache/linux/$plugin_library"
            done
            continue
            ;;
        arm64-v8a|x86_64)
            case "$platform" in
                arm64-v8a) target=aarch64-linux-android ;;
                x86_64) target=x86_64-linux-android ;;
            esac
            compiler="$llvm/${target}33-clang"
            [[ -x "$compiler" ]] || { echo "Missing Android NDK compiler: $compiler" >&2; exit 1; }
            key="${target//-/_}"
            env "CC_$key=$compiler" "AR_$key=$llvm/llvm-ar" "CARGO_TARGET_${key^^}_LINKER=$compiler" \
                cargo build --locked --manifest-path "$manifest" --target-dir "$target_dir" \
                --release --target "$target"
            destination="$cache/android/$platform"
            source="$target_dir/$target/release/$library"
            ;;
        *) echo "Unsupported plugin build platform: $platform" >&2; exit 1 ;;
    esac
    install -D -m 644 "$source" "$destination/$library"
    echo "Built $destination/$library"
done

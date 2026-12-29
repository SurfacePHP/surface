#!/usr/bin/env bash
set -euo pipefail
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)"
[[ "$(uname -s)" == Darwin ]] || { echo "Run on macOS with Xcode tools" >&2; exit 1; }
arch="$(uname -m)"
cache="${SURFACE_PLUGIN_CACHE:-$root/.surface/plugins}/macos/$arch"
mkdir -p "$cache"
cache="$(cd "$cache" && pwd)"
for plugin in "$root"/plugins/* "$root"/packages/*; do
    [[ -d "$plugin" ]] || continue
    slug="$(basename "$plugin")"
    library="$cache/libsurface_plugin_${slug//-/_}.dylib"
    if [[ "$slug" == device ]]; then
        target_dir="$root/.surface/plugin-target/device/macos"
        cargo build --locked --manifest-path "$plugin/Cargo.toml" --target-dir "$target_dir" --release
        install -m 644 "$target_dir/release/libsurface_plugin_device.dylib" "$library"
    elif [[ -f "$plugin/native/macos/build.sh" ]]; then
        bash "$plugin/native/macos/build.sh" "$library"
    else
        continue
    fi
    codesign --force --sign - "$library"
    echo "Built $library"
done

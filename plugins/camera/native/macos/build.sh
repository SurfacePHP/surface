#!/bin/bash
set -euo pipefail
source_dir="$(cd "$(dirname "$0")" && pwd)"
caller_dir="$PWD"
cd "$source_dir"
slug="$(basename "$(cd ../.. && pwd)")"
id="${slug//-/_}"
output="${1:-$PWD/libsurface_plugin_${id}.dylib}"
[[ "$output" = /* ]] || output="$caller_dir/$output"
mkdir -p "$(dirname "$output")"
xcrun --sdk macosx clang -fobjc-arc -fblocks -fvisibility=hidden \
    -mmacosx-version-min=11.0 -dynamiclib -arch "${SURFACE_MACOS_ARCH:-$(uname -m)}" \
    -framework Foundation -framework AppKit -framework Security -framework Quartz -framework ImageIO -framework CoreGraphics \
    -framework UniformTypeIdentifiers -framework SystemConfiguration \
    -framework LocalAuthentication -framework UserNotifications \
    -framework AVFoundation -framework CoreLocation -framework Network \
    plugin.m -o "$output"

#!/bin/bash
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
out="${1:-$here/libsurface_plugin_battery.dylib}"
mkdir -p "$(dirname "$out")"
xcrun --sdk macosx clang -fobjc-arc -fblocks -fvisibility=hidden \
    -mmacosx-version-min=11.0 -dynamiclib -arch "${SURFACE_MACOS_ARCH:-$(uname -m)}" \
    -framework Foundation -framework IOKit "$here/plugin.m" -o "$out"

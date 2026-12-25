#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
mkdir -p ios
for spec in '60@2x 120' '60@3x 180' '76@2x 152' '83.5@2x 167'; do
    read -r name size <<<"$spec"
    rsvg-convert -w "$size" -h "$size" icon.svg -o "ios/SurfaceDev$name.png"
done

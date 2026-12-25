#!/usr/bin/env bash
set -euo pipefail
if ! command -v magick >/dev/null; then
    # Ubuntu 24.04 ships ImageMagick 6. Keep the compatibility name job-local.
    mkdir -p "$RUNNER_TEMP/image-tools"
    ln -s "$(command -v convert)" "$RUNNER_TEMP/image-tools/magick"
    echo "$RUNNER_TEMP/image-tools" >> "$GITHUB_PATH"
fi

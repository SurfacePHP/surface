#!/usr/bin/env bash
set -euo pipefail
work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT
for level in L M Q H; do
    for text in 'SurfacePHP QR 42' 'Проверка QR — 東京' 'https://example.org/app?code=token%20with%20spaces&source=surface'; do
        printf '%s' "$text" | php "$(dirname "$0")/pgm.php" "$level" > "$work/code.pgm"
        zbarimg --nodbus --quiet --raw "$work/code.pgm" > "$work/out"
        printf '%s\n' "$text" | cmp - "$work/out"
    done
done
echo 'QR: 12 symbols decoded independently by ZBar'

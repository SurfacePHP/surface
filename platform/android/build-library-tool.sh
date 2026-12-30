#!/usr/bin/env bash
set -euo pipefail
dir="$(cd "$(dirname "$0")" && pwd)"
NSH_SOURCE="$(cd "$1" && pwd)"
export NSH_SOURCE
[[ "$(git -C "$NSH_SOURCE" rev-parse HEAD)" == 7b4d3a743925613d6b709ed111032741c7f49383 ]] || {
    echo 'Unexpected NSH revision for Android library tool' >&2
    exit 1
}
target="$dir/libraries/target"
cargo build --locked --release --manifest-path "$dir/libraries/Cargo.toml" --target-dir "$target" >&2
echo "$target/release/surface-android-libraries"

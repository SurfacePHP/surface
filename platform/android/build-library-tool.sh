#!/usr/bin/env bash
set -euo pipefail
dir="$(cd "$(dirname "$0")" && pwd)"
export NSH_SOURCE="$(cd "$1" && pwd)"
[[ "$(git -C "$NSH_SOURCE" rev-parse HEAD)" == 9b9260cd8ce04e797729e424c6188f79715bce85 ]] || {
    echo 'Unexpected NSH revision for Android library tool' >&2
    exit 1
}
target="$dir/libraries/target"
cargo build --locked --release --manifest-path "$dir/libraries/Cargo.toml" --target-dir "$target" >&2
echo "$target/release/surface-android-libraries"

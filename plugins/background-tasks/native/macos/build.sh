#!/bin/bash
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
target="${CARGO_TARGET_DIR:-$here/target}"
cargo build --release --manifest-path "$here/Cargo.toml" --target-dir "$target"
install -m 644 "$target/release/libsurface_plugin_background_tasks.dylib" "$1"

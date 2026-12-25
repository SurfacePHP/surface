#!/bin/bash
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
target="${CARGO_TARGET_DIR:-$here/target}"
cargo build --release --manifest-path "$here/Cargo.toml" --target-dir "$target"
install -m 644 "$target/release/libsurface_plugin_text_to_speech.dylib" "$1"

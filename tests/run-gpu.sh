#!/usr/bin/env bash
set -euo pipefail
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"
prefix="${SURFACE_PHP_PREFIX:-$root/.surface/runtime}"
export PHP_CONFIG="$prefix/bin/php-config"
export PHP_LIB_DIR="$prefix/lib"
export CARGO_BUILD_JOBS="${CARGO_BUILD_JOBS:-1}"
export LD_LIBRARY_PATH="$prefix/lib${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"
bash scripts/cargo-linux.sh build --locked --example nsh-gpu-probe
export SURFACE_RUNTIME="${CARGO_TARGET_DIR:-$root/target}/debug/examples/nsh-gpu-probe"
export SURFACE_GPU_ONLY=1
php tests/gui.php "${1:-$root/.surface/gpu-test}"

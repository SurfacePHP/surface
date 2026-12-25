#!/usr/bin/env bash
set -euo pipefail
go="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
root="${SURFACE_SOURCE_ROOT:-$(cd "$go/../.." && pwd)}"
target="${1:-aarch64-apple-ios-sim}"
scratch="$(mktemp -d)"
trap 'rm -rf -- "$scratch"' EXIT
project="$scratch/go"
python3 "$go/prepare.py" "$project"
export SURFACE_APPLE_APP_ID=dev.surfacephp.go
export SURFACE_APPLE_LABEL="Surface Go" SURFACE_APPLE_GO=1 SURFACE_FULL_RUNTIME=1
source "$go/version.sh"
export SURFACE_GO_VERSION="${version%%-*}" SURFACE_GO_BUILD="$code"
export APPLE_APP_OUTPUT="${APPLE_APP_OUTPUT:-$root/dist/apple/go/$target}"
bash "$root/platform/apple/build-app.sh" "$target" "$project"

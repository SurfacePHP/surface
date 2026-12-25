#!/usr/bin/env bash
set -euo pipefail
go="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
root="${SURFACE_SOURCE_ROOT:-$(cd "$go/../.." && pwd)}"
scratch="$(mktemp -d)"
trap 'rm -rf -- "$scratch"' EXIT
project="$scratch/go"
python3 "$go/prepare.py" "$project"
export SURFACE_ANDROID_PROJECT="$project" SURFACE_ANDROID_APP_ID=dev.surfacephp.go
export SURFACE_ANDROID_LABEL="Surface Go"
export SURFACE_ANDROID_GO=1
export SURFACE_FULL_RUNTIME=1
source "$go/version.sh"
export SURFACE_ANDROID_VERSION_NAME="$version" SURFACE_ANDROID_VERSION_CODE="$code"
export SURFACE_ANDROID_OUTPUT="${SURFACE_ANDROID_OUTPUT:-$root/dist/surface-go.apk}"
bash "$root/platform/android/build-apk.sh" "$@"

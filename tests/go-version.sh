#!/usr/bin/env bash
set -euo pipefail
source_file="$(cd "$(dirname "$0")/.." && pwd)/apps/surface-go/version.sh"
root="$(mktemp -d)"
trap 'rm -rf -- "$root"' EXIT
project="$root/test app"
mkdir -p "$root/scripts" "$project/vendor"
version_code() {
    printf '{"go":"%s"}\n' "$1" > "$root/scripts/component-versions.json"
    source "$source_file"
    [[ "$(cat "$project/vendor/surface-version.txt")" == "$1" ]] || return 1
    echo "$code"
}
last=601
for value in 1.0.0-beta.1 1.0.0-beta.99 1.0.0-rc.1 1.0.0-rc.2 1.0.0-rc.99 1.0.0 1.0.1-beta.1 1.0.1 999.99.99; do
    next="$(version_code "$value")"
    [[ "$next" -gt "$last" && "$next" -le 2100000000 ]]
    echo "$value $next"
    last="$next"
done
for value in 1.00.0 1.0.0-rc.100 1.0.0-rc.0 1.0.0-dev 1.100.0 1000.0.0; do
    if (version_code "$value"); then exit 1; fi
done

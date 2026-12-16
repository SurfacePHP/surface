#!/usr/bin/env bash
set -euo pipefail
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../../.." && pwd)"
source "$root/platform/apple/target.sh"
output="${2:?Specify output directory}"
shift 2
mkdir -p "$output"
output="$(cd "$output" && pwd)"
common="$root/platform/apple/plugins"
ids=()
objects=()
compile() {
    xcrun --sdk "$sdk" clang -target "$clang_target" -isysroot "$SDKROOT" \
        -fobjc-arc -fblocks -I "$common" ${SURFACE_ADMOB_FRAMEWORKS:+-F"$SURFACE_ADMOB_FRAMEWORKS"} -c "$1" -o "$2"
    objects+=("$2")
}
compile "$common/SurfaceApplePlugin.m" "$output/common.o"
for selection in "$@"; do
    id="${selection%%=*}"
    source_file="${selection#*=}"
    [[ "$id" =~ ^[a-z][a-z0-9_]{0,63}$ && "$selection" == *=* && -f "$source_file" ]] || {
        echo "Expected plugin_id=/path/to/Plugin.m: $selection" >&2; exit 1;
    }
    ids+=("$id")
    compile "$source_file" "$output/$id.o"
done
php "$common/generate-registry.php" "${ids[@]}" > "$output/registry.c"
compile "$output/registry.c" "$output/registry.o"
xcrun --sdk "$sdk" libtool -static -o "$output/libsurface_apple_plugins.a" "${objects[@]}"

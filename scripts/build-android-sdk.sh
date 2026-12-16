#!/usr/bin/env bash
set -euo pipefail

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
if [[ $# -lt 1 || $# -gt 2 ]]; then
    echo "Usage: bash scripts/build-android-sdk.sh <source-built dual-ABI.apk> [SDK directory]" >&2
    exit 1
fi
apk="$(realpath -- "$1")"
sdk_root="$(realpath -m -- "${2:-$root/dist/surface-sdk-release}")"
destination="$sdk_root/android"
sdk="${ANDROID_SDK_ROOT:-${ANDROID_HOME:-$HOME/Android/Sdk}}"
ndk="${ANDROID_NDK_HOME:-$sdk/ndk/25.2.9519653}"
tools="$sdk/build-tools/36.0.0"
nsh="${NSH_SOURCE:-$root/.surface/nsh-24aaed6}"
nsh_rev=24aaed6cad66d4456cbaae5145694dd9c1aafae0

[[ ! -e "$destination" && ! -L "$destination" ]] || {
    echo "Android template already exists: $destination (choose a fresh SDK directory)" >&2
    exit 1
}
[[ "$(git -C "$nsh" rev-parse HEAD)" == "$nsh_rev" ]] || {
    echo "NSH_SOURCE must be NSH $nsh_rev" >&2
    exit 1
}
"$tools/apksigner" verify --verbose "$apk"
"$tools/zipalign" -c 4 "$apk"
ANDROID_NDK_HOME="$ndk" php "$root/platform/android/verify-apk.php" "$apk"

mkdir -p -- "$sdk_root"
staging="$(mktemp -d "$sdk_root/.android-template.XXXXXX")"
trap 'rm -rf -- "$staging"' EXIT
php "$root/platform/android/export-template.php" "$apk" "$staging" \
    "${NSH_ANDROID_RES:-}" "$root/platform/android/AndroidManifest.xml"
install -m 755 "$root/platform/android/build-prebuilt-apk.sh" "$staging/build-apk.sh"
install -m 644 "$root/platform/android/"{prepare-app,apk-payload}.php "$staging/"
install -m 644 "$root/platform/android/"{build-admob.sh,admob.gradle} "$staging/"
mv -T -- "$staging" "$destination"
trap - EXIT
echo "Android template installed at $destination"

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
nsh="${NSH_SOURCE:-$root/.surface/nsh-b799cb0}"
nsh_rev=b799cb02bf7b01ffec81b2d2df6b42fee56f9b74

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
helper="$(bash "$root/platform/android/build-library-tool.sh" "$nsh")"
install -m 755 "$helper" "$staging/"
php "$root/platform/android/export-template.php" "$apk" "$staging" \
    "${NSH_ANDROID_RES:-}" "$root/platform/android/AndroidManifest.xml" "$staging/surface-android-libraries"
if [[ -f "$staging/SurfacePlugin.java" ]]; then
    # The interface is identical for every project. Compile it once for
    # javac, D8 and Gradle; the implementation already ships in host DEX.
    mkdir "$staging/api"
    javac -proc:none --release 8 -classpath "$sdk/platforms/android-36/android.jar" \
        -d "$staging/api" "$staging/SurfacePlugin.java"
    jar cMf "$staging/host-api.jar" -C "$staging/api" .
    rm -r -- "$staging/api"
fi
install -m 755 "$root/platform/android/build-prebuilt-apk.sh" "$staging/build-apk.sh"
install -m 644 "$root/platform/android/"{prepare-app,apk-payload}.php "$staging/"
install -m 644 "$root/platform/android/"{build-libraries.sh,libraries.gradle} "$staging/"
if [[ -n "${SURFACE_ZXING_JAR:-}" ]]; then
    # The QR plugin is optional; keep this compile-time dependency out of plain apps.
    printf '%s  %s\n' 8d8064c1636fdaef7189dd9055c7d59950a8940a12f2293956446ec3c109fd82 "$SURFACE_ZXING_JAR" |
        sha256sum --check --status || { echo 'Expected ZXing Core 3.5.3' >&2; exit 1; }
    install -m 644 "$SURFACE_ZXING_JAR" "$staging/zxing-core-3.5.3.jar"
    install -m 644 "${SURFACE_ZXING_LICENSE:?Supply the ZXing license}" "$staging/ZXing-LICENSE"
fi
mv -T -- "$staging" "$destination"
trap - EXIT
echo "Android template installed at $destination"

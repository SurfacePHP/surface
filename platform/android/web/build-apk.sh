#!/usr/bin/env bash
set -euo pipefail
here="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
root="$(cd "$here/../../.." && pwd)"
project="$(realpath -- "${1:?Usage: build-apk.sh <project> <output.apk> [ABI ...]}")"
output="$(realpath -m -- "${2:?Supply output APK}")"
shift 2
: "${SURFACE_ANDROID_APP_ID:?Supply Android application ID}"
: "${SURFACE_ANDROID_LABEL:?Supply Android application label}"
sdk="${ANDROID_SDK_ROOT:-${ANDROID_HOME:-$HOME/Android/Sdk}}"
tools="$sdk/build-tools/36.0.0"
jar="$sdk/platforms/android-36/android.jar"
ndk="${ANDROID_NDK_HOME:-$sdk/ndk/25.2.9519653}"
cli_root="${SURFACE_ANDROID_WEB_CLI_ROOT:-$root/.surface/android/web-php}"
sdk_root="$(cd "$here/../.." && pwd)"
prebuilt=0
router="$root/runtime/web-router.php"
if [[ -f "$here/dex/classes.dex" && -x "$sdk_root/php.bin" ]]; then
    prebuilt=1
    router="$sdk_root/sdk/web-router.php"
fi
host_php() {
    if [[ "$prebuilt" == 1 ]]; then
        LD_LIBRARY_PATH="$sdk_root/lib${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}" "$sdk_root/php.bin" "$@"
    else
        php "$@"
    fi
}
stage="$(mktemp -d)"
trap 'rm -rf -- "$stage"' EXIT
mkdir -p "$stage"/{assets,classes,dex,lib}
host_php "$here/stage-project.php" "$project" "$output" "$stage" "$SURFACE_ANDROID_APP_ID" "$SURFACE_ANDROID_LABEL"
cp "${SURFACE_ANDROID_WEB_ROUTER:-$router}" "$stage/assets/web-router.php"
cp "$here/router.php" "$stage/assets/router.php"
if [[ "${SURFACE_ANDROID_WEB_ALLOW_EVAL:-0}" == 1 ]]; then
    # Livewire 3's bundled Alpine compiles directive expressions at runtime.
    sed -i "s/script-src 'self' 'unsafe-inline'/script-src 'self' 'unsafe-inline' 'unsafe-eval'/" "$stage/assets/router.php"
fi
abis=("$@")
if [[ ${#abis[@]} -eq 0 ]]; then abis=(arm64-v8a x86_64); fi
for abi in "${abis[@]}"; do
    case "$abi" in arm64-v8a|x86_64) ;; *) echo "Unsupported ABI: $abi" >&2; exit 1;; esac
    if [[ "$prebuilt" == 1 ]]; then
        install -Dm755 "$here/lib/$abi/libsurface_php_cli.so" "$stage/lib/$abi/libsurface_php_cli.so"
        cp "$here/licenses/$abi/"*.txt "$stage/assets/"
        continue
    fi
    binary="$cli_root/$abi/install/lib/libsurface_php_cli.so"
    for license in "$cli_root/$abi/install/licenses/"*.txt; do
        if [[ -f "$license" ]]; then cp "$license" "$stage/assets/"; fi
    done
    ANDROID_NDK_HOME="$ndk" php "${SURFACE_ANDROID_WEB_VERIFY:-$root/platform/android/verify-php-symbols.php}" "$abi" "$binary"
    install -Dm755 "$binary" "$stage/lib/$abi/libsurface_php_cli.so"
    "$ndk/toolchains/llvm/prebuilt/linux-x86_64/bin/llvm-strip" --strip-unneeded "$stage/lib/$abi/libsurface_php_cli.so"
done
if [[ "$prebuilt" == 1 ]]; then
    cp "$here/dex/"classes*.dex "$stage/dex/"
else
    javac --release 8 -classpath "$jar" -d "$stage/classes" "$here/WebActivity.java"
    mapfile -d '' classes < <(find "$stage/classes" -name '*.class' -print0)
    "$tools/d8" --lib "$jar" --min-api 33 --output "$stage/dex" "${classes[@]}"
fi
"$tools/aapt" package -f -I "$jar" -S "$here/res" -M "$stage/AndroidManifest.xml" -A "$stage/assets" -F "$stage/unaligned.apk"
host_php "$here/../apk-payload.php" append "$stage" "$stage/dex"
if [[ "${SURFACE_ANDROID_UNSIGNED:-0}" == 1 ]]; then
    cp "$stage/unaligned.apk" "$output"
    exit 0
fi
keystore="${SURFACE_ANDROID_KEYSTORE:-${XDG_CACHE_HOME:-$HOME/.cache}/surfacephp/android/debug.keystore}"
keystore="$(realpath -m -- "$keystore")"
[[ "$keystore" != "$project/"* && "$keystore" != "$output" && "$keystore" != "$sdk_root/"* ]] ||
    { echo 'Keep the debug key outside the SDK, project and output' >&2; exit 1; }
if [[ ! -f "$keystore" ]]; then
    umask 077
    mkdir -p "$(dirname "$keystore")"
    key_stage="$(mktemp -d "$(dirname "$keystore")/.key.XXXXXXXX")"
    trap 'rm -rf -- "$stage" "$key_stage"' EXIT
    keytool -genkeypair -keystore "$key_stage/key" -storepass android -keypass android -alias androiddebugkey -keyalg RSA -keysize 2048 -validity 10000 -dname 'CN=SurfacePHP Debug'
    ln "$key_stage/key" "$keystore" || [[ -f "$keystore" ]]
    umask 022
fi
mkdir -p "$(dirname "$output")"
"$tools/zipalign" -f 4 "$stage/unaligned.apk" "$stage/aligned.apk"
"$tools/apksigner" sign --ks "$keystore" --ks-pass pass:android --key-pass pass:android --ks-key-alias androiddebugkey --out "$output" "$stage/aligned.apk"
"$tools/apksigner" verify --verbose "$output"
echo "APK: $output"

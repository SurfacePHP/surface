#!/usr/bin/env bash
# Export verified PHP CLI binaries and the WebView host to the installed SDK.
set -euo pipefail
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
source="$root/platform/android/web"
sdk_root="$(realpath -- "${1:?Pass the Linux SDK directory}")"
dest="$sdk_root/android/web"
[[ -f "$sdk_root/sdk/web-router.php" && -x "$sdk_root/php.bin" ]] ||
    { echo 'Expected an SDK with the Web router' >&2; exit 1; }
[[ ! -e "$dest" && ! -L "$dest" ]] || { echo 'Choose a fresh SDK' >&2; exit 1; }
sdk="${ANDROID_SDK_ROOT:-${ANDROID_HOME:-$HOME/Android/Sdk}}"
tools="$sdk/build-tools/36.0.0"
jar="$sdk/platforms/android-36/android.jar"
ndk="${ANDROID_NDK_HOME:-$sdk/ndk/25.2.9519653}"
cli="${SURFACE_ANDROID_WEB_CLI_ROOT:-$root/.surface/android/web-php}"
mkdir -p -- "$(dirname "$dest")"
work="$(mktemp -d "$(dirname "$dest")/.web.XXXXXXXX")"
trap 'rm -rf -- "$work"' EXIT
mkdir -p "$work/classes" "$work/web/dex"
javac --release 8 -classpath "$jar" -d "$work/classes" "$source/WebActivity.java"
mapfile -d '' classes < <(find "$work/classes" -name '*.class' -print0)
"$tools/d8" --lib "$jar" --min-api 33 --output "$work/web/dex" "${classes[@]}"
for abi in arm64-v8a x86_64; do
    binary="$cli/$abi/install/lib/libsurface_php_cli.so"
    output="$work/web/lib/$abi/libsurface_php_cli.so"
    install -Dm755 "$binary" "$output"
    "$ndk/toolchains/llvm/prebuilt/linux-x86_64/bin/llvm-strip" --strip-unneeded "$output"
    ANDROID_NDK_HOME="$ndk" php "$source/../verify-php-symbols.php" "$abi" "$output"
    install -Dm644 -t "$work/web/licenses/$abi" "$cli/$abi/install/licenses/"*.txt
done
install -m 755 "$source/build-apk.sh" "$work/web/"
install -m 644 "$source/"{router,stage-project}.php "$work/web/"
cp -a "$source/res" "$work/web/"
install -m 644 "$source/../apk-payload.php" "$(dirname "$dest")/"
mv -T -- "$work/web" "$dest"
echo "Android Web template installed at $dest"

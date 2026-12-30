#!/usr/bin/env bash
set -euo pipefail

# Android packaging on the NSH backend.
#
# Native runtime requirements:
#   * SurfacePHP runtime built as a cdylib that links nsh-platform-android.
#   * libnsh.so per ABI providing NSH's com.longbridge.nsh.Native JNI AND
#     SurfacePHP's own JNI:
#       Java_dev_surfacephp_app_SurfaceActivity_nativeInstallPluginHost
#       Java_dev_surfacephp_app_SurfaceActivity_startSurface
#     (SurfacePHP root Cargo.toml + runtime are owned elsewhere; NOT patched here.)
#   * libphp.so per ABI (built by platform/android/build-php.sh).
# Symbols are verified with readelf; the script fails explicitly if missing.

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)"
project="${SURFACE_ANDROID_PROJECT:-}"
if [[ -n "$project" ]]; then
    [[ -f "$project/app.php" ]] || { echo "Expected project containing app.php: $project" >&2; exit 1; }
    project="$(cd -- "$project" && pwd -P)"
    : "${SURFACE_ANDROID_APP_ID:?Set SURFACE_ANDROID_APP_ID to a unique application ID}"
    : "${SURFACE_ANDROID_LABEL:?Set SURFACE_ANDROID_LABEL to the application label}"
fi
output="${SURFACE_ANDROID_OUTPUT:-$root/dist/surface-android.apk}"
output="$(realpath -m -- "$output")"
if [[ -n "${SURFACE_PLUGIN_CACHE:-}" ]]; then
    SURFACE_PLUGIN_CACHE="$(realpath -m -- "$SURFACE_PLUGIN_CACHE")"
    export SURFACE_PLUGIN_CACHE
fi
if [[ -n "$project" && "$output" == "$project/"* ]]; then
    echo "APK output must be outside the project directory" >&2
    exit 1
fi
cd "$root"
sdk="${ANDROID_SDK_ROOT:-${ANDROID_HOME:-$HOME/Android/Sdk}}"
ndk="${ANDROID_NDK_HOME:-$sdk/ndk/25.2.9519653}"
tools="$sdk/build-tools/36.0.0"
jar="$sdk/platforms/android-36/android.jar"
llvm="$ndk/toolchains/llvm/prebuilt/linux-x86_64/bin"
work="$(realpath -m -- "${SURFACE_ANDROID_WORK:-$root/.surface/android/apk}")"
php_root="${SURFACE_ANDROID_PHP_ROOT:-$root/.surface/android/php-8.5.12}"
[[ -z "$project" || ( "$work" != "$project" && "$work" != "$project/"* ) ]] || {
    echo "Keep Android build files and signing keys outside the project" >&2
    exit 1
}
profile="${SURFACE_PROFILE:-release}"
case "$profile" in
    dev) profile_dir=debug ;;
    release) profile_dir=release ;;
    *) echo "Unsupported Android build profile: $profile" >&2; exit 1 ;;
esac

# Pinned to the same NSH revision SurfacePHP builds against.
nsh="${NSH_SOURCE:-$root/.surface/nsh-7b4d3a7}"
nsh_rev=7b4d3a743925613d6b709ed111032741c7f49383
if [[ ! -d "$nsh" ]]; then
    git clone --depth 1 --no-checkout https://github.com/longbridge/nsh.git "$nsh"
    git -C "$nsh" fetch --depth 1 origin "$nsh_rev"
    git -C "$nsh" checkout "$nsh_rev"
fi
[[ "$(git -C "$nsh" rev-parse HEAD)" == "$nsh_rev" ]] || {
    echo "NSH_SOURCE must be NSH $nsh_rev (got $(git -C "$nsh" rev-parse HEAD 2>/dev/null || echo 'unknown'))" >&2
    exit 1
}
upstream="$nsh/crates/nsh-platform-android"
[[ -d "$upstream/java/com/longbridge/nsh" ]] || {
    echo "NSH Android Java runtime not found at $upstream/java (NSH_SOURCE=$nsh)" >&2
    exit 1
}
nsh_java="$upstream/java/com/longbridge/nsh"

for tool in "$tools/aapt" "$tools/d8" "$tools/zipalign" "$tools/apksigner" "$llvm/llvm-strip" "$llvm/llvm-readelf"; do
    [[ -x "$tool" ]] || { echo "Missing tool: $tool" >&2; exit 1; }
done
[[ -f "$jar" ]] || { echo "Missing Android 36 platform: $jar" >&2; exit 1; }

# A fresh staging directory avoids stale native libraries/assets when changing ABI.
mkdir -p "$work"
stage="$(mktemp -d "$work/stage.XXXXXX")"
trap 'rm -rf -- "$stage"' EXIT
mkdir -p "$stage"/{assets/surface-app/app,classes,dex,lib}
manifest="$stage/AndroidManifest.xml"
runtime_args=()
features=full
if [[ "${SURFACE_FULL_RUNTIME:-0}" != 1 ]]; then
    features=""
    if [[ -n "$project" ]]; then
        features="$(php "$root/scripts/plugins.php" features "$project")"
    fi
    overlay="$(php "$root/scripts/prepare-nsh.php" --features "$features")"
    runtime_args=(--config "paths=$overlay" --no-default-features --features "$features")
fi
printf '%s\n' "$features" > "$stage/assets/surface-runtime-features"

cp "$root/LICENSE" "$stage/assets/SurfacePHP-LICENSE"
# Carry NSH's license if present.
if [[ -f "$nsh/LICENSE-APACHE" ]]; then cp "$nsh/LICENSE-APACHE" "$stage/assets/NSH-LICENSE"; fi

abis=("$@")
if [[ ${#abis[@]} -eq 0 ]]; then abis=(arm64-v8a x86_64); fi
# Reject stale installations before building Rust. The APK has one copy of the
# CA bundle and notices, so all requested ABI builds must agree byte for byte.
for abi in "${abis[@]}"; do
    [[ "$abi" == arm64-v8a || "$abi" == x86_64 ]] || { echo "Unsupported ABI: $abi" >&2; exit 1; }
    prefix="$php_root/$abi/install"
    [[ -x "$prefix/bin/php-config" && -s "$prefix/lib/libphp.so" &&
        "$("$prefix/bin/php-config" --version)" == 8.5.12 ]] || {
        echo "Build PHP first: bash platform/android/build-php.sh $abi" >&2
        exit 1
    }
    ANDROID_NDK_HOME="$ndk" php "$root/platform/android/verify-php-symbols.php" "$abi" "$prefix/lib/libphp.so"
    for name in PHP-LICENSE OPENSSL-LICENSE LIBZIP-LICENSE MOZILLA-CA-LICENSE cacert.crt; do
        file="$prefix/share/surface/$name"
        dest="$stage/assets/$name"
        if [[ "$name" == cacert.crt ]]; then dest="$stage/assets/surface-app/$name"; fi
        [[ -s "$file" ]] || { echo "Missing $file; rebuild PHP for $abi" >&2; exit 1; }
        if [[ -f "$dest" ]]; then
            cmp "$file" "$dest"
        else
            install -m 644 "$file" "$dest"
        fi
    done
done
php "$root/platform/android/prepare-app.php" "$root" "$stage" "$project"

for abi in "${abis[@]}"; do
    case "$abi" in
        arm64-v8a) target=aarch64-linux-android ;;
        x86_64) target=x86_64-linux-android ;;
        *) echo "Unsupported ABI: $abi" >&2; exit 1 ;;
    esac
    mkdir -p "$stage/lib/$abi"
    php "$root/scripts/plugins.php" stage "$project" "android/$abi" "$stage/lib/$abi" \
        "${SURFACE_PLUGIN_SDK_CACHE:-$root/.surface/plugins}"
    prefix="$php_root/$abi/install"
    compiler="$llvm/${target}33-clang"
    key="${target//-/_}"
    # Keep symbols in Cargo's cdylib for crash analysis. Only strip the APK copy below.
    env CARGO_PROFILE_RELEASE_STRIP=none PHP_CONFIG="$prefix/bin/php-config" PHP_LIB_DIR="$prefix/lib" \
        "CC_$key=$compiler" "AR_$key=$llvm/llvm-ar" "CARGO_TARGET_${key^^}_LINKER=$compiler" \
        CARGO_TARGET_DIR="${CARGO_TARGET_DIR:-$root/target}" \
        cargo rustc --locked --manifest-path "$root/Cargo.toml" --lib --profile "$profile" --target "$target" --crate-type cdylib "${runtime_args[@]}"
    built="${CARGO_TARGET_DIR:-$root/target}/$target/$profile_dir/libsurface.so"
    [[ -f "$built" ]] || { echo "Runtime cdylib not produced: $built" >&2; exit 1; }
    # NSH Android loads System.loadLibrary(\"nsh\"); the app runtime ships as libnsh.so.
    install -m 644 "$built" "$stage/lib/$abi/libnsh.so"
    install -m 644 "$prefix/lib/libphp.so" "$stage/lib/$abi/libphp.so"
    "$llvm/llvm-strip" --strip-unneeded "$stage/lib/$abi/"*.so
    # Fail explicitly if the migrated runtime does not provide the NSH + SurfacePHP JNI.
    info="$("$llvm/llvm-readelf" --dyn-syms --wide "$stage/lib/$abi/libnsh.so")"
    for symbol in \
        Java_com_longbridge_nsh_Native_create \
        Java_dev_surfacephp_app_SurfaceActivity_nativeInstallPluginHost \
        Java_dev_surfacephp_app_SurfaceActivity_startSurface \
        JNI_OnLoad; do
        if ! grep -q "$symbol" <<<"$info"; then
            echo "libnsh.so ($abi) is missing required JNI symbol: $symbol" >&2
            echo "SurfacePHP runtime must link nsh-platform-android and export SurfacePHP NSH JNI" >&2
            exit 1
        fi
    done
    if ! grep -q 'libphp.so' <<<"$("$llvm/llvm-readelf" -d "$stage/lib/$abi/libnsh.so")"; then
        echo "libnsh.so ($abi) does not depend on libphp.so" >&2; exit 1
    fi
done

if [[ -d "$stage/libraries" ]]; then
    bash "$root/platform/android/build-libraries.sh" "$stage" "$sdk" "$root/platform/android" "$nsh_java" "$nsh"
else
plugin_sources=()
if [[ -d "$stage/plugin-java" ]]; then
    mapfile -d '' plugin_sources < <(find "$stage/plugin-java" -type f -name '*.java' -print0)
fi
extra_jars=()
classpath="$jar"
for library in "$stage"/plugin-jars/*.jar; do
    [[ -f "$library" ]] || continue
    extra_jars+=("$library")
    classpath+=":$library"
done
javac --release 11 -classpath "$classpath" -d "$stage/classes" \
    "$nsh_java"/*.java \
    "$root/platform/android/SurfaceActivity.java" \
    "$root/platform/android/SurfaceFolds.java" \
    "$root/platform/android/SurfacePlugin.java" \
    "$root/platform/android/SurfaceBridge.java" "${plugin_sources[@]}"
mapfile -d '' classes < <(find "$stage/classes" -type f -name '*.class' -print0)
"$tools/d8" --lib "$jar" --min-api 33 --output "$stage/dex" "${classes[@]}" "${extra_jars[@]}"
resources=(-S "$root/platform/android/res")
if [[ -d "$stage/dev-res" ]]; then resources+=(-S "$stage/dev-res"); fi
"$tools/aapt" package -f -I "$jar" -M "$manifest" "${resources[@]}" \
    --ignore-assets "__surface_unused_aapt_ignore_pattern__" -A "$stage/assets" -F "$stage/unaligned.apk"
fi
php "$root/platform/android/apk-payload.php" append "$stage" "$stage/dex"
if [[ "${SURFACE_ANDROID_UNSIGNED:-0}" == 1 ]]; then
    php "$root/platform/android/apk-payload.php" verify "$stage" "$stage/dex" "$stage/unaligned.apk" "$tools/aapt"
    cp "$stage/unaligned.apk" "$output"
    exit 0
fi

# Local development signing only; never use this key for production distribution.
keystore="$work/debug.keystore"
if [[ ! -f "$keystore" ]]; then
    (umask 077
    keytool -genkeypair -keystore "$keystore" -storepass android -keypass android \
        -alias androiddebugkey -keyalg RSA -keysize 3072 -validity 10000 \
        -dname "CN=SurfacePHP Debug,O=SurfacePHP,C=US")
fi
mkdir -p "$(dirname -- "$output")"
"$tools/zipalign" -f 4 "$stage/unaligned.apk" "$stage/aligned.apk"
"$tools/apksigner" sign --ks "$keystore" --ks-pass pass:android \
    --key-pass pass:android --ks-key-alias androiddebugkey \
    --out "$output" "$stage/aligned.apk"
"$tools/apksigner" verify --verbose "$output"
"$tools/zipalign" -c 4 "$output"
ANDROID_NDK_HOME="$ndk" php "$root/platform/android/verify-apk.php" "$output" "$stage"
echo "APK: $output"

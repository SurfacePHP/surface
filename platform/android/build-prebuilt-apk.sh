#!/usr/bin/env bash
set -euo pipefail

template="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)"
sdk_root="$(dirname -- "$template")"
project="$(cd -- "${SURFACE_ANDROID_PROJECT:?Set SURFACE_ANDROID_PROJECT}" && pwd -P)"
[[ -f "$project/app.php" ]] || { echo "Expected project containing app.php: $project" >&2; exit 1; }
: "${SURFACE_ANDROID_APP_ID:?Set SURFACE_ANDROID_APP_ID to a unique application ID}"
: "${SURFACE_ANDROID_LABEL:?Set SURFACE_ANDROID_LABEL to the application label}"
output="$(realpath -m -- "${SURFACE_ANDROID_OUTPUT:?Set SURFACE_ANDROID_OUTPUT}")"
[[ "$output" != "$project/"* ]] || { echo "APK output must be outside the project directory" >&2; exit 1; }
sdk="${ANDROID_SDK_ROOT:-${ANDROID_HOME:-$HOME/Android/Sdk}}"
tools="$sdk/build-tools/36.0.0"
jar="$sdk/platforms/android-36/android.jar"
for tool in "$tools/aapt" "$tools/zipalign" "$tools/apksigner"; do
    [[ -x "$tool" ]] || { echo "Missing tool: $tool" >&2; exit 1; }
done
[[ -f "$jar" ]] || { echo "Missing Android 36 platform: $jar" >&2; exit 1; }
command -v keytool >/dev/null || { echo "Missing JDK keytool" >&2; exit 1; }
sdk_php() {
    LD_LIBRARY_PATH="$sdk_root/lib${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}" "$sdk_root/php.bin" "$@"
}

# Keep the development signing key outside both packagable trees.
key_dir="$(realpath -m -- "${XDG_CACHE_HOME:-$HOME/.cache}/surfacephp/android")"
[[ "$key_dir" != "$project" && "$key_dir" != "$project/"* &&
   "$key_dir" != "$sdk_root" && "$key_dir" != "$sdk_root/"* ]] || {
    echo "Android debug key cache must be outside the project and SDK directories" >&2
    exit 1
}
keystore="$key_dir/debug.keystore"

stage="$(mktemp -d)"
trap 'rm -rf -- "$stage"' EXIT
mkdir -p "$stage/assets/surface-app/app" "$stage/lib"
for name in PHP-LICENSE OPENSSL-LICENSE LIBZIP-LICENSE MOZILLA-CA-LICENSE surface-app/cacert.crt; do
    [[ -s "$template/assets/$name" ]] || {
        echo "Missing $name; update the Android SDK template with ZIP and OpenSSL support" >&2
        exit 1
    }
done
cp -a -- "$template/assets/." "$stage/assets/"
sdk_php "$template/prepare-app.php" "$sdk_root/sdk" "$stage" "$project" "$template/AndroidManifest.xml"
if [[ -d "$stage/plugin-java" && ! -d "$stage/libraries" ]]; then
    [[ -f "$template/SurfacePlugin.java" ]] || {
        echo "Java plugins require a newer Android SDK template or a source APK build: bash platform/android/build-apk.sh" >&2
        exit 1
    }
    command -v javac >/dev/null || { echo "Java plugins require JDK javac" >&2; exit 1; }
    [[ -x "$tools/d8" ]] || { echo "Missing tool: $tools/d8" >&2; exit 1; }
    mkdir -p "$stage/classes" "$stage/dex"
    host_api="$template/host-api.jar"
    if [[ ! -f "$host_api" ]]; then
        host_api="$stage/host-api"
        mkdir "$host_api"
        javac -proc:none --release 8 -classpath "$jar" -d "$host_api" "$template/SurfacePlugin.java"
    fi
    mapfile -d '' plugin_sources < <(find "$stage/plugin-java" -type f -name '*.java' -print0)
    extra_jars=()
    classpath="$jar:$host_api"
    for library in "$stage"/plugin-jars/*.jar; do
        [[ -f "$library" ]] || continue
        extra_jars+=("$library")
        classpath+=":$library"
    done
    javac -proc:none --release 8 -classpath "$classpath" -d "$stage/classes" "${plugin_sources[@]}"
    mapfile -d '' classes < <(find "$stage/classes" -type f -name '*.class' -print0)
    "$tools/d8" --lib "$jar" --classpath "$host_api" --min-api 33 --output "$stage/dex" "${classes[@]}" "${extra_jars[@]}"
fi
for abi in arm64-v8a x86_64; do
    mkdir -p "$stage/lib/$abi"
    if [[ ! -f "$template/runtime.json" && ! -f "$template/runtime.zip" ]]; then
        for library in libnsh.so libphp.so; do
            install -m 644 "$template/lib/$abi/$library" "$stage/lib/$abi/$library"
        done
    fi
    sdk_php "$sdk_root/plugins.php" stage "$project" "android/$abi" "$stage/lib/$abi" "$sdk_root/plugins"
done

if [[ -d "$stage/libraries" ]]; then
    bash "$template/build-libraries.sh" "$stage" "$sdk" "$template"
else
res_args=()
if [[ -d "$template/res" ]]; then res_args=(-S "$template/res"); fi
if [[ -d "$stage/dev-res" ]]; then res_args+=(-S "$stage/dev-res"); fi
"$tools/aapt" package -f -I "$jar" "${res_args[@]+"${res_args[@]}"}" -M "$stage/AndroidManifest.xml" \
    --ignore-assets "__surface_unused_aapt_ignore_pattern__" -A "$stage/assets" -F "$stage/unaligned.apk"
fi
sdk_php "$template/apk-payload.php" append "$stage" "$template"
if [[ "${SURFACE_ANDROID_UNSIGNED:-0}" == 1 ]]; then
    sdk_php "$template/apk-payload.php" verify "$stage" "$template" "$stage/unaligned.apk" "$tools/aapt"
    cp "$stage/unaligned.apk" "$output"
    exit 0
fi

# Keep the development signing key local and private.
umask 077
mkdir -p -- "$key_dir"
if [[ ! -f "$keystore" ]]; then
    key_stage="$(mktemp -d "$key_dir/.key.XXXXXX")"
    trap 'rm -rf -- "$stage" "$key_stage"' EXIT
    keytool -genkeypair -keystore "$key_stage/debug.keystore" -storepass android -keypass android \
        -alias androiddebugkey -keyalg RSA -keysize 2048 -validity 10000 \
        -dname "CN=SurfacePHP Debug,O=SurfacePHP,C=US"
    # Link atomically: another concurrent build may already have created the key.
    ln "$key_stage/debug.keystore" "$keystore" || [[ -f "$keystore" ]]
    rm -rf -- "$key_stage"
    trap 'rm -rf -- "$stage"' EXIT
fi
umask 022

mkdir -p -- "$(dirname -- "$output")"
"$tools/zipalign" -f 4 "$stage/unaligned.apk" "$stage/aligned.apk"
"$tools/apksigner" sign --ks "$keystore" --ks-pass pass:android \
    --key-pass pass:android --ks-key-alias androiddebugkey --out "$output" "$stage/aligned.apk"
"$tools/apksigner" verify --verbose "$output"
"$tools/zipalign" -c 4 "$output"
sdk_php "$template/apk-payload.php" verify "$stage" "$template" "$output" "$tools/aapt"
echo "APK: $output"

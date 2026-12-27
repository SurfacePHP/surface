#!/usr/bin/env bash
# Sourced by surface-cli.sh. Keep passwords out of Gradle, project hooks and argv.
set -euo pipefail
: "${SURFACE_ANDROID_KEYSTORE:?Set SURFACE_ANDROID_KEYSTORE to an existing upload keystore}"
: "${SURFACE_ANDROID_KEY_ALIAS:?Set SURFACE_ANDROID_KEY_ALIAS}"
: "${SURFACE_ANDROID_STORE_PASSWORD:?Set SURFACE_ANDROID_STORE_PASSWORD}"
: "${SURFACE_ANDROID_VERSION_NAME:?Set SURFACE_ANDROID_VERSION_NAME}"
: "${SURFACE_ANDROID_VERSION_CODE:?Set SURFACE_ANDROID_VERSION_CODE}"
[[ "$SURFACE_ANDROID_VERSION_CODE" =~ ^[1-9][0-9]{0,9}$ && "$SURFACE_ANDROID_VERSION_CODE" -le 2100000000 ]] ||
    fail "Expected Android version code 1..2100000000"
alias_name="$SURFACE_ANDROID_KEY_ALIAS"
[[ "$alias_name" != -* && "${alias_name,,}" != androiddebugkey ]] || fail "Supply a non-debug key alias"
keystore="$(realpath -e -- "$SURFACE_ANDROID_KEYSTORE")"
[[ -f "$keystore" && "$keystore" != "$project/"* ]] || fail "Keep the signing keystore outside the project"
[[ ! -L "$output" && ! -e "$output" ]] || fail "Destination already exists: $output"
output="$(realpath -m -- "$output")"
[[ "$output" == *."$format" && "$output" != "$project/"* && "$output" != "$keystore" && ! -d "$output" ]] ||
    fail "Expected .$format output outside the project, separate from the keystore"
tools="${ANDROID_SDK_ROOT:-${ANDROID_HOME:-$HOME/Android/Sdk}}/build-tools/36.0.0"
mkdir -p -- "$(dirname -- "$output")"
work="$(mktemp -d "$(dirname -- "$output")/.surface-release.XXXXXXXX")"
trap 'rm -rf -- "$work"' EXIT
if [[ "$format" == aab ]]; then
    bundletool="${SURFACE_BUNDLETOOL:-${XDG_CACHE_HOME:-$HOME/.cache}/surfacephp/android/bundletool-all-1.18.3.jar}"
    if [[ ! -f "$bundletool" && -z "${SURFACE_BUNDLETOOL:-}" ]]; then
        mkdir -p -- "$(dirname -- "$bundletool")"
        curl --proto '=https' -fsSL --retry 2 \
            https://github.com/google/bundletool/releases/download/1.18.3/bundletool-all-1.18.3.jar \
            -o "$work/download.jar"
        bundletool="$work/download.jar"
    fi
    cp -- "$bundletool" "$work/tool.jar"
    printf '%s  %s\n' a099cfa1543f55593bc2ed16a70a7c67fe54b1747bb7301f37fdfd6d91028e29 "$work/tool.jar" |
        sha256sum --check --status || fail "Expected Google bundletool 1.18.3 (SHA-256 mismatch)"
    if [[ "$bundletool" == "$work/download.jar" ]]; then
        install -m 600 "$work/tool.jar" "${XDG_CACHE_HOME:-$HOME/.cache}/surfacephp/android/bundletool-all-1.18.3.jar"
    fi
fi
SURFACE_ANDROID_UNSIGNED=1 SURFACE_PROFILE=release "$root/surface" build "$project" "$work/input.apk" --platform android
"$tools/aapt" dump badging "$work/input.apk" > "$work/badging"
grep -qx "targetSdkVersion:'36'" "$work/badging" || fail "Release requires Android target SDK 36"
grep -q "^package: .*versionCode='$SURFACE_ANDROID_VERSION_CODE' " "$work/badging" || fail "Incorrect version code"
grep '^package: ' "$work/badging" | grep -F " versionName='$SURFACE_ANDROID_VERSION_NAME'" >/dev/null ||
    fail "Incorrect version name"
if grep -q '^application-debuggable' "$work/badging"; then fail "Refusing to sign a debuggable app"; fi
sign() {
    SURFACE_ANDROID_STORE_PASSWORD="$SURFACE_ANDROID_STORE_PASSWORD" \
    SURFACE_ANDROID_KEY_PASSWORD="${SURFACE_ANDROID_KEY_PASSWORD:-$SURFACE_ANDROID_STORE_PASSWORD}" "$@"
}
if [[ "$format" == apk ]]; then
    "$tools/zipalign" -P 16 -f 4 "$work/input.apk" "$work/aligned.apk"
    sign "$tools/apksigner" sign --ks "$keystore" --ks-key-alias "$alias_name" \
        --ks-pass env:SURFACE_ANDROID_STORE_PASSWORD --key-pass env:SURFACE_ANDROID_KEY_PASSWORD \
        --out "$work/app.apk" "$work/aligned.apk"
    "$tools/apksigner" verify "$work/app.apk"
    "$tools/zipalign" -c -P 16 4 "$work/app.apk"
else
    "$tools/aapt2" convert --output-format proto -o "$work/base.zip" "$work/input.apk"
    LD_LIBRARY_PATH="$root/lib${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}" \
        "$root/php.bin" "$root/android-release.php" "$work/base.zip"
    java -jar "$work/tool.jar" build-bundle --modules="$work/base.zip" --output="$work/unsigned.aab"
    sign jarsigner -keystore "$keystore" -storepass:env SURFACE_ANDROID_STORE_PASSWORD \
        -keypass:env SURFACE_ANDROID_KEY_PASSWORD -signedjar "$work/app.aab" "$work/unsigned.aab" "$alias_name"
    sign jarsigner -verify -strict -keystore "$keystore" -storepass:env SURFACE_ANDROID_STORE_PASSWORD \
        "$work/app.aab" "$alias_name" > "$work/verification.log" ||
        { tail -20 "$work/verification.log" >&2; fail "Invalid JAR signature"; }
    java -jar "$work/tool.jar" validate --bundle="$work/app.aab" > "$work/validation.log" ||
        { tail -20 "$work/validation.log" >&2; fail "Invalid Android App Bundle"; }
fi
mv -nT -- "$work/app.$format" "$output"
[[ ! -e "$work/app.$format" ]] || fail "Destination already exists: $output"
echo "Signed ${format^^}: $output"

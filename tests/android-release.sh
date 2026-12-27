#!/usr/bin/env bash
set -euo pipefail
cli="$(realpath "${1:?Supply the installed Surface CLI}")"
tmp="$(mktemp -d)"
trap 'rm -rf -- "$tmp"' EXIT
cd "$tmp"
mkdir app
echo '<?php require getenv("SURFACE_AUTOLOAD");' > app/app.php
export SURFACE_ANDROID_APP_ID=dev.surfacephp.releaseprobe SURFACE_ANDROID_LABEL=Probe
export SURFACE_ANDROID_VERSION_CODE=42 SURFACE_ANDROID_VERSION_NAME=1.2.3
export SURFACE_ANDROID_KEY_ALIAS=upload SURFACE_ANDROID_KEYSTORE="$tmp/upload.jks"
export SURFACE_ANDROID_STORE_PASSWORD="$(openssl rand -hex 16)"
unset SURFACE_ANDROID_KEY_PASSWORD
build() { "$cli" build app --platform android --release "$@"; }
if build --format apk 2>/dev/null; then exit 1; fi
[[ ! -e app.apk && ! -e "$SURFACE_ANDROID_KEYSTORE" ]]
keytool -genkeypair -alias upload -keyalg RSA -keysize 2048 -validity 30 -dname 'CN=Release test' \
    -keystore "$SURFACE_ANDROID_KEYSTORE" -storepass:env SURFACE_ANDROID_STORE_PASSWORD
cp upload.jks app/leak.jks
if SURFACE_ANDROID_KEYSTORE="$tmp/app/leak.jks" build 2>/dev/null; then exit 1; fi
if SURFACE_ANDROID_KEY_ALIAS=androiddebugkey build 2>/dev/null; then exit 1; fi
build --format aab
build --format apk
sha256sum app.aab app.apk > sums
if build --format apk; then exit 1; fi
if build; then exit 1; fi
sha256sum --check sums
tools="${ANDROID_SDK_ROOT:-${ANDROID_HOME:-$HOME/Android/Sdk}}/build-tools/36.0.0"
"$tools/apksigner" verify --print-certs app.apk | grep -F 'CN=Release test'
keytool -printcert -jarfile app.aab | grep -F 'CN=Release test'
unzip -Z1 app.aab > entries
for entry in base/manifest/AndroidManifest.xml base/dex/classes.dex base/resources.pb base/lib/arm64-v8a/libnsh.so; do
    grep -Fx "$entry" entries
done
if grep -F 'leak.jks' entries; then exit 1; fi

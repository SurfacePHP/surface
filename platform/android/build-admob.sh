#!/usr/bin/env bash
# Use the Android Gradle plugin only when the app needs Google's AARs,
# resources, transitive dependencies and manifest merger.
set -euo pipefail
stage="$1"
sdk="$2"
base="$3"
dir="$(cd "$(dirname "$0")" && pwd)"
command -v "${GRADLE:-gradle}" >/dev/null || {
    echo 'AdMob requires Gradle 8.14.5. Set GRADLE to the gradle executable.' >&2
    exit 1
}
cd "$stage"
if [[ -n "${4:-}" ]]; then
    mkdir host-java
    cp "$4"/*.java "$base"/Surface{Activity,Bridge,Folds,Plugin}.java host-java/
else
    mkdir host-api
    javac --release 8 -classpath "$sdk/platforms/android-36/android.jar" -d host-api "$base/SurfacePlugin.java"
    jar cf host-api.jar -C host-api .
    if [[ -d "$base/res" ]]; then cp -R "$base/res" res; fi
fi
cp "$dir/admob.gradle" build.gradle
echo "rootProject.name = 'surface'" > settings.gradle
echo 'android.useAndroidX=true' > gradle.properties
mkdir -p dex
ANDROID_HOME="$sdk" "${GRADLE:-gradle}" --max-workers=3 -PsurfaceId="$(cat application-id)" assembleRelease
cp build/outputs/apk/release/surface-release-unsigned.apk unaligned.apk
unzip -q unaligned.apk 'classes*.dex' -d dex
zip -qd unaligned.apk 'classes*.dex'
cp build/intermediates/merged_manifests/release/processReleaseManifest/AndroidManifest.xml AndroidManifest.xml

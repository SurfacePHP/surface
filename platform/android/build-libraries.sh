#!/usr/bin/env bash
# Compile local libraries with NSH. Maven graphs require the Android Gradle
# plugin for transitive dependencies and the full manifest merger.
set -euo pipefail
stage="$1"
sdk="$2"
base="$3"
dir="$(cd "$(dirname "$0")" && pwd)"
cd "$stage"
shopt -s nullglob
mkdir -p dex classes
if [[ -n "${4:-}" ]]; then
    mkdir host-java
    cp "$4"/*.java "$base"/Surface{Activity,Bridge,Folds,Plugin}.java host-java/
elif [[ -f "$base/host-api.jar" ]]; then
    cp "$base/host-api.jar" host-api.jar
else
    mkdir host-api
    javac -proc:none --release 8 -classpath "$sdk/platforms/android-36/android.jar" -d host-api "$base/SurfacePlugin.java"
    jar cf host-api.jar -C host-api .
fi
if [[ -d "$base/res" ]]; then cp -R "$base/res" res; fi
if [[ -d dev-res ]]; then mkdir -p res; cp -R dev-res/. res/; fi
if [[ ! -f maven.json ]]; then
    helper="$dir/surface-android-libraries"
    if [[ -n "${4:-}" ]]; then
        helper="$(bash "$dir/build-library-tool.sh" "$5")"
    fi
    [[ -x "$helper" ]] || { echo "Missing NSH library tool; update the Android SDK template" >&2; exit 1; }
    classpath="$sdk/platforms/android-36/android.jar"
    if [[ -f host-api.jar ]]; then classpath+=":host-api.jar"; fi
    for jar in plugin-jars/*.jar libraries/*.jar; do classpath+=":$jar"; done
    for aar in libraries/*.aar; do
        while IFS= read -r member; do
            [[ "$member" == classes.jar || "$member" =~ ^libs/[a-zA-Z0-9._-]+\.jar$ ]] || continue
            jar="$aar-${member//\//-}.classpath"
            unzip -p "$aar" "$member" > "$jar"
            classpath+=":$jar"
        done < <(unzip -Z1 "$aar")
    done
    dirs=(plugin-java)
    if [[ -d host-java ]]; then dirs+=(host-java); fi
    mapfile -d '' sources < <(find "${dirs[@]}" -name '*.java' -type f -print0)
    javac -proc:none --release 11 -classpath "$classpath" -d classes "${sources[@]}"
    jar cf plugin.jar -C classes .
    exec "$helper" "$sdk" "${XDG_CACHE_HOME:-$HOME/.cache}/surfacephp/android/nsh" \
        plugin.jar plugin-jars/*.jar libraries/*.{jar,aar,dex}
fi
command -v "${GRADLE:-gradle}" >/dev/null || {
    echo 'Maven dependencies require Gradle 8.14.5. Set GRADLE to the gradle executable.' >&2
    exit 1
}
cp "$dir/libraries.gradle" build.gradle
echo "rootProject.name = 'surface'" > settings.gradle
echo 'android.useAndroidX=true' > gradle.properties
workers="${SURFACE_GRADLE_WORKERS:-1}"
[[ "$workers" =~ ^[1-9][0-9]?$ ]] || { echo "Invalid SURFACE_GRADLE_WORKERS (expected 1..99)" >&2; exit 1; }
options=("--max-workers=$workers")
if [[ "${SURFACE_GRADLE_OFFLINE:-0}" == 1 ]]; then options+=(--offline); fi
ANDROID_HOME="$sdk" "${GRADLE:-gradle}" "${options[@]}" -PsurfaceId="$(cat application-id)" assembleRelease
cp build/outputs/apk/release/surface-release-unsigned.apk unaligned.apk
unzip -q unaligned.apk 'classes*.dex' -d dex
zip -qd unaligned.apk 'classes*.dex'
files=(dex/classes*.dex)
index=${#files[@]}
for file in libraries/*.dex; do
    index=$((index+1))
    cp "$file" "dex/classes$index.dex"
done
cp build/intermediates/merged_manifests/release/processReleaseManifest/AndroidManifest.xml AndroidManifest.xml

#!/usr/bin/env bash
set -euo pipefail
[[ "$RUNNER_ENVIRONMENT" == github-hosted && "$GITHUB_REPOSITORY" == SurfacePHP/surface &&
   "$GITHUB_EVENT_NAME" == workflow_dispatch && "$(uname -sm)" == "Darwin arm64" && "$UID" != 0 &&
   "$KIT_NAME" == SurfacePHP-*-macos-arm64 && -z "${GH_TOKEN:-}${GITHUB_TOKEN:-}" ]]
[[ "$GITHUB_REF" == refs/heads/ci/v1-integration || "$GITHUB_REF" == "refs/heads/ci/rc/$KIT_VERSION" ||
   ( "$GITHUB_REF" == refs/heads/release/1.0.0 && "$KIT_VERSION" == 1.0.0 ) ]]
out="$RUNNER_TEMP/rehearsal"
kit="$out/clean/$KIT_NAME"
sdk="$out/sdk"
project="$out/Counter"
work="$(mktemp -d "$out/installer-XXXXXXXX")"
uuid="$(uuidgen | tr '[:upper:]' '[:lower:]')"
[[ "$uuid" =~ ^[0-9a-f-]{36}$ ]]
export SURFACE_MACOS_APP_ID="dev.surfacephp.probe.$uuid" SURFACE_MACOS_LABEL="Surface Probe $uuid"
export SURFACE_APP_BUILD=42 COMPOSER_HOME="$work/composer"
id="$SURFACE_MACOS_APP_ID"
app="/Applications/$SURFACE_MACOS_LABEL.app"
[[ ! -e "$app" && ! -L "$app" ]]
if pkgutil --pkg-info "$id" >/dev/null 2>&1; then exit 1; fi
cleanup() {
    if [[ -e "$app" ]]; then
        [[ -d "$app" && ! -L "$app" && "$(plutil -extract CFBundleIdentifier raw -o - "$app/Contents/Info.plist")" == "$id" ]] || return 1
        sudo -n /bin/rm -rf -- "$app"
    fi
    if pkgutil --pkg-info "$id" >/dev/null 2>&1; then sudo -n /usr/sbin/pkgutil --forget "$id"; fi
}
trap cleanup EXIT
SURFACE_INSTALL_DIR="$sdk" sh "$kit/install.sh" --from "$kit"
"$sdk/surface" new "$project"
cmp templates/app.php "$project/app.php"
for version in 1.2.3 1.2.4; do
    pkg="$work/$version.pkg"
    sed "s/Hello, SurfacePHP!/Installed $version/" templates/app.php > "$project/app.php"
    SURFACE_APP_VERSION="$version" "$sdk/surface" build "$project" "$pkg" --platform macos --format pkg
    pkgutil --expand "$pkg" "$work/expanded"
    info="$work/expanded/PackageInfo"
    [[ "$(xmllint --xpath 'string(/pkg-info/@identifier)' "$info")" == "$id" &&
       "$(xmllint --xpath 'string(/pkg-info/@install-location)' "$info")" == /Applications &&
       "$(xmllint --xpath 'count(//scripts/*)' "$info")" == 0 && ! -e "$work/expanded/Scripts" ]]
    pkgutil --payload-files "$pkg" > "$work/files"
    awk -v name="$SURFACE_MACOS_LABEL.app" '
        {sub(/^\.\//,"")}
        $0=="" || $0=="." || $0==name {next}
        index($0,name "/")!=1 || /(^|\/)\.\.(\/|$)/ {exit 1}
        $0==name "/Contents/MacOS/surface.bin" {found=1}
        END {if (!found) exit 1}
    ' "$work/files"
    mv "$work/expanded" "$work/expanded-$version"
done
mv "$project" "$project-moved"
mv "$sdk" "$sdk-moved"
mv "$kit" "$kit-moved"
for version in 1.2.3 1.2.4; do
    pkg="$work/$version.pkg"
    sudo -n /usr/sbin/installer -pkg "$pkg" -target /
    pkgutil --pkg-info "$id" | grep -Fx "version: $version.42"
    codesign --verify --strict --deep "$app"
    plist="$app/Contents/Info.plist"
    [[ "$(plutil -extract CFBundleIdentifier raw -o - "$plist")" == "$id" &&
        "$(plutil -extract CFBundleShortVersionString raw -o - "$plist")" == "$version" &&
        "$(plutil -extract CFBundleVersion raw -o - "$plist")" == 42 ]]
    jq -e --arg id "$id" --arg version "$version" --arg appname "$SURFACE_MACOS_LABEL" \
        '. == {id:$id, name:$appname, version:$version, build:42, development:true}' "$app/Contents/Resources/app-info.json"
    "$app/Contents/MacOS/surface" --check > "$work/snapshot"
    grep -Fq "Installed $version" "$work/snapshot"
    grep -Fq 'Count: 2' "$work/snapshot"
    digest="$(shasum -a 256 "$pkg" | cut -d' ' -f1)"
    jq -n --arg version "$version" --arg sha256 "$digest" \
        '{version:$version,sha256:$sha256,receipt:true,count:2}' >> "$work/events"
    echo "PASS installed PKG $version.42: Count: 2, SHA-256 $digest"
done
cleanup
trap - EXIT
[[ ! -e "$app" && ! -L "$app" ]]
if pkgutil --pkg-info "$id" >/dev/null 2>&1; then exit 1; fi
jq -s --arg id "$id" '{format:"pkg",id:$id,builds:.,cleanup:true,signing:"ad hoc app, unsigned installer"}' \
    "$work/events" > "$out/deployment.json"
echo 'PASS macOS Installer: install, upgrade, runtime and cleanup'

#!/usr/bin/env bash
set -euo pipefail
[[ $# == 2 && $(uname -m) == x86_64 ]] || { echo 'Usage: build.sh RELEASE_DIR NEW_OUTPUT_DIR (Linux x86_64)' >&2; exit 2; }
here="$(cd "$(dirname "$0")" && pwd)"
release="$(realpath "$1")"
out="$(realpath -m "$2")"
archive=surface-sdk-linux-x64.zip
manifest=install-linux-x64.txt
read -r version digest < "$release/$manifest"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-(beta|rc)\.[1-9][0-9]*)?$ && "$digest" =~ ^[0-9a-f]{64}$ ]]
[[ "$(sha256sum < "$release/$archive" | cut -d' ' -f1)" == "$digest" ]]
[[ "$(unzip -p "$release/$archive" studio/studio-version)" == "$version" ]]
[[ "$(unzip -p "$release/$archive" studio/studio-revision)" == "$(cat "$here/../../../scripts/studio-revision")" ]]
runtime="${APPIMAGE_RUNTIME:?Set APPIMAGE_RUNTIME to the verified x86_64 type 2 runtime}"
runtime="$(realpath "$runtime")"
mkdir -m700 "$out"
work="$(mktemp -d "$out/.build.XXXXXXXX")"
trap 'rm -rf "$work"' EXIT
cd "$work"
umask 022
id=dev.surfacephp.Studio
icon="share/icons/hicolor/scalable/apps/$id.svg"
desktop="share/applications/$id.desktop"
mkdir -p usr/share/surfacephp
install -Dm755 "$here/surface" usr/bin/surface
install -Dm644 "$here/$id.desktop" "usr/$desktop"
install -Dm644 "$here/../../../resources/branding/mark.svg" "usr/$icon"
install -m644 "$release/$archive" "$release/$manifest" usr/share/surfacephp/
if unzip -Z1 "$release/$archive" | grep -Fx catalog.sha256 >/dev/null; then
    # The ZIP and its pinned offline catalog remain independent artifacts.
    python3 "$here/offline.py" "$release" "$work/offline.zip"
    unzip -q offline.zip -d usr/share/surfacephp
fi
mkdir -p usr/share/licenses/surfacephp
unzip -p "$release/$archive" LICENSE > usr/share/licenses/surfacephp/LICENSE
base="surfacephp-$version-x86_64"
native_version="${version/-/\~}"
cat > nfpm.yaml <<EOF
name: surfacephp
arch: amd64
platform: linux
version: "$native_version"
version_schema: none
release: "1"
maintainer: SurfacePHP <noreply@github.com>
description: SurfacePHP SDK and Surface Studio
homepage: https://github.com/SurfacePHP/surface
license: MIT
contents:
  - src: usr/
    dst: /usr
    type: tree
overrides:
  deb:
    depends: [bash, coreutils, util-linux, unzip, libwebkitgtk-6.0-4, gstreamer1.0-plugins-base, xdg-utils]
    recommends: [zenity]
  rpm:
    depends: [bash, coreutils, util-linux, unzip, webkitgtk6.0, gstreamer1-plugins-base, xdg-utils]
deb:
  compression: gzip
rpm:
  compression: gzip
EOF
for kind in deb rpm; do
    nfpm package -p "$kind" -t "$out/$base.$kind"
done

# Only recipe files go to the AUR. Supply the verified ZIP locally for beta builds.
mkdir "$out/aur" arch
cp usr/bin/surface "usr/$desktop" "usr/$icon" "$out/aur/"
(
    cd "$out/aur"
    sums="$(sha256sum surface "$id.desktop" "$id.svg" | cut -d' ' -f1 | paste -sd' ')"
    arch_version="${version/-beta./beta}"
    sed -e "s/@ARCH_VERSION@/${arch_version/-rc./rc}/g" -e "s/@VERSION@/$version/g" \
        -e "s/@SUMS@/$digest $sums/" "$here/PKGBUILD.in" > PKGBUILD
    if [[ -f "$work/offline.zip" ]]; then
        cp "$work/offline.zip" "surface-offline-$version.zip"
        printf '\nsource+=(surface-offline-%s.zip)\nnoextract+=(surface-offline-%s.zip)\nsha256sums+=(%s)\n' \
            "$version" "$version" "$(sha256sum < "$work/offline.zip" | cut -d' ' -f1)" >> PKGBUILD
    fi
    makepkg --printsrcinfo > .SRCINFO
)
cp "$out/aur/"* arch/
ln usr/share/surfacephp/"$archive" "arch/surface-sdk-$version.zip"
(cd arch && PKGDEST="$out" PKGEXT=.pkg.tar.zst makepkg --nodeps --nosign --noconfirm)

mkdir AppDir
mv usr AppDir/
ln -s "usr/$desktop" "AppDir/$id.desktop"
ln -s "usr/$icon" "AppDir/$id.svg"
rsvg-convert -w 256 -h 256 "AppDir/$id.svg" -o "AppDir/$id.png"
ln -s "$id.png" AppDir/.DirIcon
cat > AppDir/AppRun <<'EOF'
#!/bin/bash
if [[ $# == 0 ]]; then set -- studio; fi
exec "$APPDIR/usr/bin/surface" "$@"
EOF
chmod 755 AppDir/AppRun
mksquashfs AppDir app.squashfs -noappend \
    -all-root -no-progress -processors 1 -comp zstd -noD
cat "$runtime" app.squashfs > "$out/$base.AppImage"
chmod 755 "$out/$base.AppImage"

flatpak build-init build "$id" org.gnome.Platform org.gnome.Platform 51
cp -a AppDir/usr/. build/files/
sed -i '2i if [[ $# == 0 ]]; then set -- studio; fi' build/files/bin/surface
flatpak build-finish --command=surface --share=ipc --share=network --socket=wayland \
    --socket=fallback-x11 --device=dri --filesystem='~/SurfaceProjects:create' build
branch=stable
if [[ "$version" == *-beta.* || "$version" == *-rc.* ]]; then branch=beta; fi
flatpak build-export repo build "$branch"
flatpak build-bundle --runtime-repo=https://flathub.org/repo/flathub.flatpakrepo repo "$out/$base.flatpak" "$id" "$branch"
(cd "$out" && sha256sum ./*.deb ./*.rpm ./*.pkg.tar.zst ./*.AppImage ./*.flatpak > SHA256SUMS)

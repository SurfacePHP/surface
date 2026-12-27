#!/usr/bin/env bash
set -euo pipefail

[[ $# -eq 5 ]] || { echo "Usage: package.sh <bundle> <output> <app-id> <version> <label>" >&2; exit 2; }
bundle="$(realpath "$1")"
output="$(realpath -m "$2")"
app_id="$3"
version="$4"
label="$5"
if [[ $version =~ ^([0-9]+\.[0-9]+\.[0-9]+)-(beta|rc)\.([1-9][0-9]*)$ ]]; then
    version="${BASH_REMATCH[1]}${BASH_REMATCH[2]}${BASH_REMATCH[3]}"
fi
[[ -x "$bundle/surface" && -d "$bundle/app" ]] || { echo "Invalid application bundle" >&2; exit 1; }
[[ "$app_id" =~ ^[a-z0-9][a-z0-9._-]*$ && "$version" =~ ^[0-9][0-9a-zA-Z._+]*$ && -n "$label" && "$label" != *$'\n'* && "$label" != *$'\r'* ]] \
    || { echo "Invalid package metadata" >&2; exit 1; }
[[ ! -e "$output" && ! -L "$output" ]] || { echo "Output already exists: $output" >&2; exit 1; }
command -v makepkg >/dev/null || { echo "makepkg is required" >&2; exit 1; }

work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT
export SURFACE_PACKAGE_BUNDLE="$bundle" SURFACE_PACKAGE_ID="$app_id" \
    SURFACE_PACKAGE_VERSION="$version" SURFACE_PACKAGE_LABEL="$label"
export PKGDEST="$work/output"
mkdir "$PKGDEST"
cat > "$work/PKGBUILD" <<'EOF'
pkgname="$SURFACE_PACKAGE_ID"
pkgver="$SURFACE_PACKAGE_VERSION"
pkgrel=1
pkgdesc="$SURFACE_PACKAGE_LABEL"
arch=('x86_64')
license=('custom')
depends=('bash' 'coreutils' 'glibc' 'gcc-libs')
if [[ -f "$SURFACE_PACKAGE_BUNDLE/app/surface.web.json" ]]; then
    depends+=('webkit2gtk-4.1' 'gtk3')
else
    depends+=('gtk4' 'gstreamer' 'gst-plugins-base' 'libgl')
    if [[ ! -f "$SURFACE_PACKAGE_BUNDLE/without-webview" ]]; then
        depends+=('webkitgtk-6.0')
    fi
fi
options=('!strip' '!debug' '!lto')
package() {
    install -d "$pkgdir/opt/$pkgname" "$pkgdir/usr/bin" "$pkgdir/usr/share/applications"
    # Let fakeroot assign package ownership, including inside a user namespace.
    cp -a --no-preserve=ownership "$SURFACE_PACKAGE_BUNDLE/." "$pkgdir/opt/$pkgname/"
    chmod -R a+rX,go-w "$pkgdir/opt/$pkgname"
    printf '#!/bin/sh\nexec /opt/%s/surface "$@"\n' "$pkgname" > "$pkgdir/usr/bin/$pkgname"
    chmod 755 "$pkgdir/usr/bin/$pkgname"
    printf '[Desktop Entry]\nType=Application\nName=%s\nExec=%s\nTerminal=false\nCategories=Utility;\n' \
        "$SURFACE_PACKAGE_LABEL" "$pkgname" > "$pkgdir/usr/share/applications/$pkgname.desktop"
}
EOF
(cd "$work" && PKGEXT='.pkg.tar.zst' makepkg --nodeps --noconfirm --nosign)
shopt -s nullglob
packages=("$PKGDEST"/*.pkg.tar.zst)
[[ "${#packages[@]}" == 1 ]] || { echo "Expected one package from makepkg" >&2; exit 1; }
mkdir -p "$(dirname "$output")"
mv -nT -- "${packages[0]}" "$output"
[[ ! -e "${packages[0]}" ]] || { echo "Output already exists: $output" >&2; exit 1; }
echo "Package: $output"

#!/usr/bin/env bash
set -euo pipefail

fail() { echo "$*" >&2; exit 1; }

[[ $# == 6 ]] || fail "Usage: package.sh <appimage|flatpak> <bundle> <output-file> <app-id> <version> <label>"
format="$1"
[[ "$format" == appimage || "$format" == flatpak ]] || fail "Unknown format: $format"
bundle="$(realpath -- "$2")"
output="$(realpath -m -- "$3")"
id="$4"
version="$5"
label="$6"
[[ "$id" =~ ^[a-zA-Z_][a-zA-Z0-9_]*(\.[a-zA-Z_][a-zA-Z0-9_]*){2,}$ ]] ||
    fail "Expected a reverse-DNS application ID (e.g. org.example.App)"
[[ -n "$version" && -n "$label" && "$version$label" != *$'\n'* && "$version$label" != *$'\r'* ]] ||
    fail "Version and label must be nonempty single-line values"
[[ -x "$bundle/surface" && -d "$bundle/app" && -d "$bundle/lib" && -d "$bundle/sdk" ]] ||
    fail "Expected a standalone Surface application directory: $bundle"
[[ ! -e "$output" && ! -L "$output" ]] || fail "Destination already exists: $output"
[[ "$output" != "$bundle" && "$output" != "$bundle/"* ]] || fail "Output must be outside the application bundle"
[[ -d "$(dirname -- "$output")" ]] || fail "Output parent directory does not exist"

case "$(uname -m)" in
    x86_64|aarch64) arch="$(uname -m)" ;;
    *) fail "Unsupported Linux architecture: $(uname -m)" ;;
esac

staging="$(mktemp -d "$(dirname -- "$output")/.surface-package.XXXXXX")"
trap 'rm -rf -- "$staging"' EXIT
here="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"

# Desktop entry strings use backslash escaping; percent codes only apply to Exec.
desktop_label="${label//\\/\\\\}"
desktop_label="${desktop_label//	/\\t}"
desktop_version="${version//\\/\\\\}"
desktop_version="${desktop_version//	/\\t}"
cat > "$staging/$id.desktop" <<EOF
[Desktop Entry]
Type=Application
Name=$desktop_label
Exec=surface
Icon=$id
Terminal=false
Categories=Utility;
X-AppImage-Version=$desktop_version
EOF

if [[ "$format" == appimage ]]; then
    tool="${SURFACE_APPIMAGETOOL:-appimagetool}"
    tool="$(command -v -- "$tool")" || fail "Install appimagetool locally or set SURFACE_APPIMAGETOOL to its executable"
    tool="$(realpath -- "$tool")"
    appdir="$staging/Application.AppDir"
    mkdir -p "$appdir/usr/bin" "$appdir/usr/share/surface" \
        "$appdir/usr/share/applications" "$appdir/usr/share/icons/hicolor/scalable/apps"
    cp -a -- "$bundle/." "$appdir/usr/share/surface/"
    install -m 755 "$here/apprun.sh" "$appdir/AppRun"
    ln -s ../../AppRun "$appdir/usr/bin/surface"
    install -m 644 "$staging/$id.desktop" "$appdir/usr/share/applications/$id.desktop"
    install -m 644 "$here/surface.svg" "$appdir/usr/share/icons/hicolor/scalable/apps/$id.svg"
    ln -s "usr/share/applications/$id.desktop" "$appdir/$id.desktop"
    ln -s "usr/share/icons/hicolor/scalable/apps/$id.svg" "$appdir/$id.svg"
    if command -v rsvg-convert >/dev/null; then
        rsvg-convert -w 256 -h 256 "$here/surface.svg" -o "$appdir/$id.png"
        ln -s "$id.png" "$appdir/.DirIcon"
    elif command -v magick >/dev/null; then
        magick -background none "$here/surface.svg" -resize 256x256 "$appdir/$id.png"
        ln -s "$id.png" "$appdir/.DirIcon"
    else
        fail "Install rsvg-convert or ImageMagick to generate the AppImage PNG icon"
    fi
    # The private staging parent stays 0700; installed content is read-only
    # to users other than the packager, even when the source umask was 077.
    chmod -R a+rX,go-w "$appdir"
    runtime=()
    if [[ -n "${APPIMAGE_RUNTIME:-}" ]]; then
        [[ -f "$APPIMAGE_RUNTIME" ]] || fail "APPIMAGE_RUNTIME must point to the verified runtime for $arch"
        runtime=(--runtime-file "$(realpath -- "$APPIMAGE_RUNTIME")")
    fi
    # The official AppImage tool can run without FUSE.
    ARCH="$arch" APPIMAGE_EXTRACT_AND_RUN=1 "$tool" --no-appstream "${runtime[@]}" "$appdir" "$staging/result.AppImage"
    chmod 755 "$staging/result.AppImage"
    mv -nT -- "$staging/result.AppImage" "$output"
    [[ ! -e "$staging/result.AppImage" ]] || fail "Destination already exists: $output"
else
    command -v flatpak >/dev/null || fail "Flatpak is required"
    runtime_family=org.gnome.Platform
    runtime="${SURFACE_FLATPAK_RUNTIME:-}"
    if [[ -z "$runtime" ]]; then
        branch="$(flatpak list --runtime --arch="$arch" --columns=application,branch |
            awk -v family="$runtime_family" '$1 == family {print $2}' | sort -V | tail -n 1)"
        [[ -n "$branch" ]] || fail "Install a compatible $runtime_family runtime or set SURFACE_FLATPAK_RUNTIME"
        runtime="$runtime_family//$branch"
    fi
    [[ "$runtime" =~ ^([a-zA-Z0-9_.-]+)//([a-zA-Z0-9_.-]+)$ ]] ||
        fail "SURFACE_FLATPAK_RUNTIME must use runtime-id//branch"
    runtime_family="${BASH_REMATCH[1]}"
    branch="${BASH_REMATCH[2]}"
    flatpak info --arch="$arch" "$runtime" >/dev/null ||
        fail "Flatpak runtime is not installed: $runtime"
    build="$staging/build"
    # No SDK is needed: this is already a built application.
    flatpak build-init --arch="$arch" "$build" "$id" "$runtime_family" "$runtime_family" "$branch"
    mkdir -p "$build/files/bin" "$build/files/share/surface" \
        "$build/files/share/applications" "$build/files/share/icons/hicolor/scalable/apps"
    cp -a -- "$bundle/." "$build/files/share/surface/"
    install -m 755 "$here/flatpak-launcher.sh" "$build/files/bin/surface"
    install -m 644 "$staging/$id.desktop" "$build/files/share/applications/$id.desktop"
    install -m 644 "$here/surface.svg" "$build/files/share/icons/hicolor/scalable/apps/$id.svg"
    chmod -R a+rX,go-w "$build/files"
    flatpak build-finish --command=surface --share=ipc --share=network \
        --socket=x11 --socket=wayland --socket=pulseaudio --device=dri "$build"
    flatpak build-export "$staging/repo" "$build" stable
    flatpak build-bundle --arch="$arch" "$staging/repo" "$staging/result.flatpak" "$id" stable
    mv -nT -- "$staging/result.flatpak" "$output"
    [[ ! -e "$staging/result.flatpak" ]] || fail "Destination already exists: $output"
fi
echo "Built $output"

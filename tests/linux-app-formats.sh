#!/usr/bin/env bash
# Exercise the release CLI, source filters and actual packaging tools with a
# small launcher fixture. No installer or package manager modifies the host.
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd -P)"
work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT
sdk="$work/SDK"
project="$work/Test Project"
mkdir -p "$sdk/sdk" "$sdk/lib" "$project"
install -m755 "$root/scripts/surface-cli.sh" "$sdk/surface"
cp "$root/scripts/"{plugins.php,cli.php,app-launcher.sh} "$sdk/"
ln -s "$(command -v php)" "$sdk/php.bin"
ln -s "$root/platform/linux" "$sdk/linux"
cat >"$sdk/surface-core.bin" <<'SH'
#!/usr/bin/env bash
set -eu
[[ "$1" == --check && -f "$2" && ! -e .env && ! -e signing.pfx ]]
printf '%s\n' "$SURFACE_APP_ID"
SH
chmod +x "$sdk/surface-core.bin"
touch "$project/app.php" "$project/.env" "$project/signing.pfx"
export SURFACE_APP_ID=dev.example.hello SURFACE_APP_LABEL='Hello & Friends' SURFACE_APP_VERSION=1.2.3
unset SURFACE_SOURCE_ROOT SURFACE_FULL_RUNTIME
[[ $# -gt 0 ]] || exit 2
for format in "$@"; do
    path="$work/Hello App.$format"
    build=("$sdk/surface" build "$project" "$path" --platform linux --format "$format")
    "${build[@]}"
    [[ -s "$path" ]]
    before="$(sha256sum "$path")"
    if "${build[@]}"; then exit 1; fi
    [[ "$(sha256sum "$path")" == "$before" ]]
    extract="$work/extract-$format"
    mkdir "$extract"
    case "$format" in
        appimage)
            [[ "$(APPIMAGE_EXTRACT_AND_RUN=1 "$path" --check)" == "$SURFACE_APP_ID" ]]
            ;;
        flatpak)
            ostree init --repo="$extract/repo" --mode=archive-z2
            flatpak build-import-bundle "$extract/repo" "$path"
            ostree checkout -U --repo="$extract/repo" "app/$SURFACE_APP_ID/$(uname -m)/stable" "$extract/export"
            grep -Fx 'command=surface' "$extract/export/metadata"
            [[ "$("$extract/export/files/share/surface/surface" --check)" == "$SURFACE_APP_ID" ]]
            ;;
        deb|rpm|pacman)
            if [[ "$format" == deb ]]; then
                dpkg-deb -x "$path" "$extract"
            else
                bsdtar -xf "$path" -C "$extract"
            fi
            grep -Fx "Name=$SURFACE_APP_LABEL" "$extract/usr/share/applications/$SURFACE_APP_ID.desktop"
            [[ "$("$extract/opt/$SURFACE_APP_ID/surface" --check)" == "$SURFACE_APP_ID" ]]
            ;;
        *) exit 2 ;;
    esac
    echo "PASS $format: launcher fixture, metadata and no overwrite"
done

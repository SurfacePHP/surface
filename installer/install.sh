#!/bin/sh
set -eu

fail() {
    printf 'surface: %s\n' "$*" >&2
    exit 1
}

case "$(uname -s)" in
    Linux) system=linux ;;
    Darwin) system=macos ;;
    MINGW*|MSYS*|CYGWIN*) system=windows ;;
    *) fail "Unsupported operating system" ;;
esac
case "$(uname -m)" in
    x86_64|amd64|AMD64) arch=x64 ;;
    aarch64|arm64|ARM64) arch=arm64 ;;
    *) fail "Unsupported architecture" ;;
esac
target="$system-$arch"

for command in unzip awk grep mktemp; do
    command -v "$command" >/dev/null 2>&1 || fail "Missing required tool: $command"
done
if command -v sha256sum >/dev/null 2>&1; then
    checksum() { sha256sum "$1" | awk '{print $1}'; }
elif command -v shasum >/dev/null 2>&1; then
    checksum() { shasum -a 256 "$1" | awk '{print $1}'; }
else
    fail "A SHA-256 checksum tool is required"
fi

private=false
local_dir=''
case "${1:-}" in
    --from)
        [ "$#" -eq 2 ] && [ -d "$2" ] || fail "Expected a local release directory"
        local_dir="$(CDPATH='' cd -- "$2" && pwd -P)"
        ;;
    --private)
        [ "$#" -eq 1 ] || fail "Unexpected arguments"
        command -v gh >/dev/null 2>&1 || fail "Private previews require GitHub CLI. Run gh auth login first."
        private=true
        ;;
    '') ;;
    *) fail "Usage: install.sh [--from <directory> | --private]" ;;
esac
base="${SURFACE_RELEASE_BASE:-https://github.com/surfacephp/surface/releases/latest/download}"
base="${base%/}"
if [ -n "$local_dir" ]; then
    base="$local_dir"
else
case "$base" in
    https://*) protocol='=https' ;;
    file:///*) protocol='=file' ;;
    *) fail "Release URLs must use HTTPS" ;;
esac
command -v curl >/dev/null 2>&1 || fail "Missing required tool: curl"
fi
fetch() {
    if [ -n "$local_dir" ]; then
        cp "$1" "$2"
        return
    fi
    if [ "$private" = true ]; then
        gh release download v0.1.1 -R SurfacePHP/surface -p "${1##*/}" -O "$2"
        return
    fi
    curl -fsSL --proto "$protocol" --proto-redir "$protocol" "$1" -o "$2"
}

destination="${SURFACE_INSTALL_DIR:-$HOME/.surfacephp/sdk}"
parent="$(dirname "$destination")"
mkdir -p "$parent"
parent="$(cd "$parent" && pwd -P)"
destination="$parent/$(basename "$destination")"
lock="$parent/.surface-install-lock"
mkdir "$lock" 2>/dev/null || fail "Another installation is in progress"
temporary=''
cleanup() {
    if [ -n "$temporary" ]; then
        rm -rf "$temporary"
    fi
    rmdir "$lock"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM
[ ! -e "$destination" ] && [ ! -L "$destination" ] || fail "SDK directory already exists; use surface update"
temporary="$(mktemp -d "$parent/.surface-install.XXXXXX")"

fetch "$base/install-$target.txt" "$temporary/manifest"
IFS=' ' read -r version expected extra < "$temporary/manifest"
[ -z "$extra" ] || fail "Invalid release manifest"
printf '%s\n' "$version" | grep -Eq '^[0-9]+\.[0-9]+\.[0-9]+(-[A-Za-z0-9.-]+)?$' || fail "Invalid release version"
printf '%s\n' "$expected" | grep -Eq '^[a-f0-9]{64}$' || fail "Invalid release checksum"

printf 'Installing SurfacePHP %s for %s...\n' "$version" "$target"
fetch "$base/surface-sdk-$target.zip" "$temporary/sdk.zip"
[ "$(checksum "$temporary/sdk.zip")" = "$expected" ] || fail "SDK archive SHA-256 mismatch"

unzip -Z1 "$temporary/sdk.zip" > "$temporary/entries"
awk '
    /^\// || /[\\:]/ || seen[$0]++ { exit 1 }
    {
        count = split($0, parts, "/")
        for (i = 1; i <= count; i++) {
            if (parts[i] == ".." || parts[i] == "." || (parts[i] == "" && i != count)) exit 1
        }
    }
' "$temporary/entries" || fail "Unsafe SDK archive path"
unzip -Z -l "$temporary/sdk.zip" > "$temporary/attributes"
if grep -Eq '^[lbcps][rwx-]{9}[[:space:]]' "$temporary/attributes"; then
    fail "SDK archive contains links or special files"
fi
mkdir "$temporary/extracted"
unzip -qn "$temporary/sdk.zip" -d "$temporary/extracted" </dev/null

sdk="$temporary/extracted"
if [ ! -f "$sdk/sdk-version" ]; then
    set -- "$sdk"/*
    [ "$#" -eq 1 ] && [ -d "$1" ] || fail "Invalid SDK archive layout"
    sdk="$1"
fi
case "$system" in
    windows) launcher=surface.cmd; runtime=surface-native.exe; php=php.exe ;;
    macos) launcher=surface; runtime=Surface.app/Contents/MacOS/surface.bin; php=Surface.app/Contents/MacOS/php ;;
    linux) launcher=surface; runtime=surface.bin; php=php.bin ;;
esac
for file in "$launcher" "$runtime" "$php" sdk-version cli.php update-sdk.php plugins.php templates/app.php templates/composer.json; do
    [ -f "$sdk/$file" ] && [ ! -L "$sdk/$file" ] || fail "Incomplete SDK archive: $file"
done
if [ "$system" != windows ]; then
    for file in "$launcher" "$runtime" "$php"; do
        [ -x "$sdk/$file" ] || fail "SDK executable is missing permissions: $file"
    done
fi
[ "$(cat "$sdk/sdk-version")" = "$version" ] || fail "SDK version mismatch"
if [ -d "$sdk/studio" ]; then
    [ "$(cat "$sdk/studio/studio-version")" = "$version" ] || fail "Studio version mismatch"
    for file in start.php mcp.php public/index.php vendor/autoload.php public/build/app.js public/build/app.css templates/surface-build.yml; do
        [ -f "$sdk/studio/$file" ] || fail "Incomplete Studio: $file"
    done
fi
if [ "$private" = true ]; then
    fetch "$base/release-index.json" "$temporary/release-index.json"
    cache="$(mktemp -d "$parent/preview-$version.XXXXXX")"
    mv "$temporary/sdk.zip" "$cache/surface-sdk-$target.zip"
    mv "$temporary/release-index.json" "$cache/"
    printf '%s\n' "$cache/release-index.json" > "$sdk/release-index-url"
else
    printf '%s\n' "$base/release-index.json" > "$sdk/release-index-url"
fi
[ ! -e "$destination" ] && [ ! -L "$destination" ] || fail "SDK directory already exists"
mv "$sdk" "$destination"
printf 'Installed SurfacePHP %s at %s\n' "$version" "$destination"
[ "${SURFACE_COMPOSER_LAUNCHER:-}" != 1 ] || exit 0
if [ -z "${SURFACE_INSTALL_DIR:-}" ] && [ "$system" != windows ]; then
    bin="$HOME/.local/bin"
    mkdir -p "$bin"
    # The SDK launcher resolves its resources relative to its own file.
    wrapper="$temporary/surface"
    printf '%s\n' '#!/bin/sh' 'exec "$HOME/.surfacephp/sdk/surface" "$@"' > "$wrapper"
    chmod 755 "$wrapper"
    if ln "$wrapper" "$bin/surface" 2>/dev/null || cmp -s "$wrapper" "$bin/surface"; then
        case ":$PATH:" in
            *":$bin:"*) ;;
            *) printf 'Add %s to PATH to use surface from any directory.\n' "$bin" ;;
        esac
        "$bin/surface" --version
        exit 0
    fi
fi
printf 'Add %s to PATH, then run surface --version.\n' "$destination"

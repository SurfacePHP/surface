#!/usr/bin/env bash
set -euo pipefail
[[ "$RUNNER_ENVIRONMENT" == github-hosted && "$GITHUB_REPOSITORY" == SurfacePHP/surface && "$UID" != 0 &&
   -z "${GH_TOKEN:-}${GITHUB_TOKEN:-}" && "$KIT_NAME" == SurfacePHP-*-linux-x64 ]]
format="${1:?Specify a format}"
case "$format" in
    appimage) suffix=AppImage ;;
    pacman) suffix=pkg.tar.zst ;;
    deb|rpm|flatpak) suffix="$format" ;;
    *) exit 2 ;;
esac
out="$RUNNER_TEMP/formats"
kit="$RUNNER_TEMP/rehearsal/clean/$KIT_NAME"
work="$(mktemp -d)"
export GNUPGHOME="$work/keys" COMPOSER_DISABLE_NETWORK=1
export SURFACE_APPIMAGETOOL="$RUNNER_TEMP/appimagetool" APPIMAGE_RUNTIME="$RUNNER_TEMP/runtime-x86_64"
export SURFACE_FLATPAK_RUNTIME=org.gnome.Platform//50
mkdir -m 700 "$GNUPGHOME"
trap 'gpgconf --kill gpg-agent || true; rm -rf -- "$work"' EXIT
sdk="$work/SDK"
cli="$sdk/surface"
SURFACE_INSTALL_DIR="$sdk" sh "$kit/install.sh" --from "$kit"
[[ "$("$cli" --version)" == "SurfacePHP $KIT_VERSION" ]]
cmp scripts/surface-cli.sh "$cli"
cmp scripts/app-launcher.sh "$sdk/app-launcher.sh"
cd "$work"
export SURFACE_APP_ID=dev.surfacephp.packaging SURFACE_APP_VERSION=1.2.3 SURFACE_APP_LABEL='Example Ω' SURFACE_APP_BUILD=42
input="$work/Input Ω"
file="$work/Example Ω.$suffix"
"$cli" new "$input"
cp "$input/app.php" original.php
touch "$input/.env" "$input/signing.pfx"
build=("$cli" build "$input" "$file" --platform linux --format "$format" --release)
reject() {
    if "${build[@]}" > rejection 2>&1; then exit 1; fi
    grep -F "$1" rejection
}
unset SURFACE_LINUX_GPG_KEY
reject 'Set SURFACE_LINUX_GPG_KEY'
[[ ! -e "$file" && ! -e "$file.sig" ]]
gpg --batch --passphrase '' --quick-generate-key 'Package test <test@example.invalid>' ed25519 sign 1d
key="$(gpg --batch --with-colons --list-secret-keys | awk -F: '$1=="fpr"{print $10;exit}')"
[[ "$key" =~ ^[0-9A-F]{40,64}$ ]]
export SURFACE_LINUX_GPG_KEY="$key"
echo reserved > "$file.sig"
reject 'Signature already exists'
[[ ! -e "$file" && "$(cat "$file.sig")" == reserved ]]
rm "$file.sig"
"${build[@]}" 2>&1 | tee build.log
if grep -F 'failed to initialize alpm library' build.log; then exit 1; fi
sha256sum "$file" "$file.sig" > hashes
reject 'Destination already exists'
sha256sum -c hashes
gpg --batch --status-fd 1 --verify "$file.sig" "$file" > status
grep -F "[GNUPG:] VALIDSIG $key " status
mv "$input" "$work/moved"
mv "$sdk" "$work/moved-sdk"
case "$format" in
    pacman|deb|rpm)
        mkdir extract
        if [[ "$format" == deb ]]; then dpkg-deb -x "$file" extract; else bsdtar -xf "$file" -C extract; fi
        if [[ "$format" == pacman ]]; then
            grep -Fx "pkgname = $SURFACE_APP_ID" extract/.PKGINFO
            grep -Fx 'pkgver = 1.2.3-1' extract/.PKGINFO
            grep -Fx "pkgname = $SURFACE_APP_ID" extract/.BUILDINFO
            grep -Fx 'pkgver = 1.2.3-1' extract/.BUILDINFO
            pacman -Qp "$file" | grep -Fx "$SURFACE_APP_ID 1.2.3-1"
        fi
        root="$work/extract/opt/$SURFACE_APP_ID"
        share="$work/extract/usr/share"
        ;;
    flatpak)
        ostree init --repo=repo --mode=archive-z2
        flatpak build-import-bundle repo "$file"
        ostree checkout -U --repo=repo "app/$SURFACE_APP_ID/$(uname -m)/stable" extract
        grep -Fx 'command=surface' extract/metadata
        cmp moved-sdk/linux/appimage-flatpak/flatpak-launcher.sh extract/files/bin/surface
        share="$work/extract/files/share"
        root="$share/surface"
        ;;
    appimage)
        APPIMAGE_EXTRACT_AND_RUN=1 "$file" --check > appimage.log
        grep -Fq 'Count: 2' appimage.log
        "$file" --appimage-extract > files
        share="$work/squashfs-root/usr/share"
        root="$share/surface"
        ;;
esac
grep -Fx "Name=$SURFACE_APP_LABEL" "$share/applications/$SURFACE_APP_ID.desktop"
cmp original.php "$root/app/app.php"
cmp moved-sdk/surface-core.bin "$root/surface.bin"
jq -e '. == {id:"dev.surfacephp.packaging", name:"Example Ω", version:"1.2.3", build:42, development:false}' "$root/app-info.json"
[[ ! -e "$root/app/.env" && ! -e "$root/app/signing.pfx" && "$(cat "$root/app-id")" == "$SURFACE_APP_ID" ]]
env -i HOME="$HOME" PATH="$PATH" LANG=C.UTF-8 "$root/surface" --check > snapshot
grep -Fq 'Count: 2' snapshot
echo "PASS $format extracted runtime: Count: 2"
digest="$(sha256sum "$file" | cut -d' ' -f1)"
cp "$file" altered
echo modified >> altered
if gpg --batch --status-fd 1 --verify "$file.sig" altered > status; then exit 1; fi
grep -F "[GNUPG:] BADSIG ${key: -16} " status
receipt() {
    jq -n --arg format "$format" --arg digest "$digest" --arg runtime "$(sha256sum "$root/surface.bin" | cut -d' ' -f1)" \
        --arg sandbox "$1" --arg signer "$key" \
        '{format:$format,sha256:$digest,runtime:$runtime,extract:"PASS",signature:"PASS",tamper:"PASS",sandbox:$sandbox,signer:$signer}' > "$out/$format.json"
}
if [[ "$format" == flatpak ]]; then
    receipt NOT_RUN
    flatpak install --user -y --noninteractive --no-deps --bundle "$file"
    timeout 60 flatpak run --user --unshare=network "$SURFACE_APP_ID" --check > sandbox
    grep -Fq 'Count: 2' sandbox
    receipt PASS
    echo 'PASS Flatpak sandbox: Count: 2'
else
    receipt N/A
fi

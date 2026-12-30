#!/usr/bin/env bash
set -euo pipefail
cli="$(realpath "${1:?Expected Linux SDK surface executable}")"
work="$(mktemp -d)"
export GNUPGHOME="$work/gnupg"
mkdir -m 700 "$GNUPGHOME" "$work/demo"
trap 'gpgconf --kill gpg-agent || true; rm -rf -- "$work"' EXIT
echo '<?php' > "$work/demo/app.php"
format="${2:-pacman}"
case "$format" in
    deb|rpm) suffix="$format" ;;
    pacman) suffix=pkg.tar.zst ;;
    *) exit 2 ;;
esac
out="$work/my app.$suffix"
build=("$cli" build "$work/demo" "$out" --platform linux --format "$format" --release)
unset SURFACE_LINUX_GPG_KEY
if "${build[@]}"; then exit 1; fi
gpg --batch --passphrase '' --quick-generate-key 'Surface Test <test@example.invalid>' ed25519 sign 1d
SURFACE_LINUX_GPG_KEY="$(gpg --with-colons --list-secret-keys | awk -F: '$1=="fpr"{print $10;exit}')"
export SURFACE_LINUX_GPG_KEY
export SURFACE_APP_ID=dev.surfacephp.demo SURFACE_APP_BUILD=42 SURFACE_APP_LABEL='Test App' SURFACE_APP_VERSION=1.2.3
touch "$out.sig"
if "${build[@]}"; then exit 1; fi
[[ ! -e "$out" && ! -s "$out.sig" ]]
rm "$out.sig"
"${build[@]}"
gpg --batch --verify "$out.sig" "$out"
mkdir "$work/payload"
if [[ $format == deb ]]; then
    dpkg-deb -x "$out" "$work/payload"
else
    bsdtar -xf "$out" -C "$work/payload"
fi
php -r '
$info = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
if ($info !== ["id"=>"dev.surfacephp.demo", "name"=>"Test App", "version"=>"1.2.3", "build"=>42, "development"=>false]) {
    throw new RuntimeException("Wrong Linux release metadata");
}' "$work/payload/opt/$SURFACE_APP_ID/app-info.json"
echo tampered >> "$out"
if gpg --batch --verify "$out.sig" "$out"; then exit 1; fi
echo 'Linux signature and tamper detection passed'

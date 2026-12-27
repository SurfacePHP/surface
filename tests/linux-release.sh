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
touch "$out.sig"
if "${build[@]}"; then exit 1; fi
[[ ! -e "$out" && ! -s "$out.sig" ]]
rm "$out.sig"
"${build[@]}"
gpg --batch --verify "$out.sig" "$out"
echo tampered >> "$out"
if gpg --batch --verify "$out.sig" "$out"; then exit 1; fi
echo 'Linux signature and tamper detection passed'

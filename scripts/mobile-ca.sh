#!/usr/bin/env bash
# OpenSSL in the embedded PHP runtime cannot read the platform keychain.
set -euo pipefail
prefix="${1:?Pass the mobile PHP installation prefix}"
[[ "$prefix" = /* && -d "$prefix" && "$prefix" != / ]]
out="$prefix/share/surface"
mkdir -p "$out"
temp="$(mktemp -d "$out/.trust.XXXXXX")"
trap 'rm -rf -- "$temp"' EXIT
fetch() {
    local source="$1" url="$2" digest="$3" name="$4"
    if [[ -n "$source" ]]; then
        cp "$source" "$temp/$name"
    else
        curl --proto '=https' --proto-redir '=https' --retry 3 --fail --location --silent --show-error \
            "$url" -o "$temp/$name"
    fi
    php -r 'if (hash_file("sha256", $argv[1]) !== $argv[2]) {fwrite(STDERR, "Invalid ".$argv[1]."\n"); exit(1);}' \
        "$temp/$name" "$digest"
}
fetch "${SURFACE_MOBILE_CA_FILE:-}" https://curl.se/ca/cacert-2026-12-03.pem \
    e356a5219f234da64b8589947e3a6f1ed9fc0906358c8d354d804bf3c0ff2f12 cacert.crt
fetch "${SURFACE_MOBILE_MPL_FILE:-}" https://www.mozilla.org/media/MPL/2.0/index.815ca599c9df.txt \
    fab3dd6bdab226f1c08630b1dd917e11fcb4ec5e1e020e2c16f83a0a13863e85 MOZILLA-CA-LICENSE
[[ "$(grep -c '^-----BEGIN CERTIFICATE-----' "$temp/cacert.crt")" -eq 113 ]]
install -m 644 "$temp/cacert.crt" "$temp/MOZILLA-CA-LICENSE" "$out/"

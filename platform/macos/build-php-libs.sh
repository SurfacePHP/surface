#!/usr/bin/env bash
# Composer artifact repositories require ext-zip. Keep the two non-system
# dependencies of the bundled PHP CLI local to the build and link them statically.
set -euo pipefail
prefix="${1:?Specify a new, absolute dependency prefix}"
[[ "$prefix" = /* && "$prefix" != *[[:space:]]* && ! -e "$prefix" && ! -L "$prefix" ]] ||
    { echo "Expected a new absolute prefix without whitespace" >&2; exit 2; }
case "$(uname -s):$(uname -m)" in
    Darwin:arm64|Darwin:x86_64) target="darwin64-$(uname -m)" ;;
    Linux:x86_64) target=linux-x86_64 ;; # Portable PHP profile test
    *) echo "Unsupported host" >&2; exit 2 ;;
esac
jobs="${JOBS:-3}"
mkdir -p "$(dirname "$prefix")"
work="$(mktemp -d "$(dirname "$prefix")/dependencies.XXXXXX")"
trap 'rm -rf -- "$work"' EXIT
unpack() {
    local archive="$1" url="$2" checksum="$3" name="$4"
    if [[ -z "$archive" ]]; then
        archive="$work/$name.tar.gz"
        curl --proto '=https' --proto-redir '=https' --fail --location --retry 3 --silent --show-error \
            "$url" --output "$archive"
    fi
    [[ -f "$archive" && ! -L "$archive" ]] || { echo "Missing archive for $name" >&2; exit 1; }
    printf '%s  %s\n' "$checksum" "$archive" | shasum -a 256 -c -
    mkdir "$work/$name"
    tar -xf "$archive" --strip-components=1 -C "$work/$name"
}
unpack "${OPENSSL_SOURCE_ARCHIVE:-}" \
    https://github.com/openssl/openssl/releases/download/openssl-3.5.10/openssl-3.5.10.tar.gz \
    809c73022dfbda5dc7c6c6908cb838d59cbbace61c02f4e6b5cbf0b3c456ca03 openssl
unpack "${LIBZIP_SOURCE_ARCHIVE:-}" https://libzip.org/download/libzip-1.12.1.tar.gz \
    3b66fe92cbc768d8d4d16e1427bfb7399e15d9c2795c2fc482e7b30a6332a422 libzip
(
    cd "$work/openssl"
    perl Configure "$target" --prefix="$prefix" --libdir=lib --openssldir=/etc/ssl \
        no-shared no-module no-dso no-tests -fPIC
    make -j"$jobs" build_libs
    make install_dev
)
cmake -S "$work/libzip" -B "$work/zip-build" -DCMAKE_BUILD_TYPE=Release \
    -DCMAKE_INSTALL_PREFIX="$prefix" -DCMAKE_INSTALL_LIBDIR=lib -DCMAKE_POSITION_INDEPENDENT_CODE=ON \
    -DBUILD_SHARED_LIBS=OFF -DBUILD_TOOLS=OFF -DBUILD_REGRESS=OFF -DBUILD_OSSFUZZ=OFF \
    -DBUILD_EXAMPLES=OFF -DBUILD_DOC=OFF -DENABLE_BZIP2=OFF -DENABLE_LZMA=OFF -DENABLE_ZSTD=OFF \
    -DENABLE_COMMONCRYPTO=OFF -DENABLE_GNUTLS=OFF -DENABLE_OPENSSL=OFF
cmake --build "$work/zip-build" --parallel "$jobs"
cmake --install "$work/zip-build"
for name in zip ssl crypto; do
    test -s "$prefix/lib/lib$name.a"
done
cp "$work/openssl/LICENSE.txt" "$prefix/OPENSSL-LICENSE"
cp "$work/libzip/LICENSE" "$prefix/LIBZIP-LICENSE"

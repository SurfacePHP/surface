#!/usr/bin/env bash
# Build into the same fresh, target-specific prefix as the static embed SAPI.
set -euo pipefail
source "$(dirname -- "${BASH_SOURCE[0]}")/target.sh"
prefix="${2:?Specify the absolute PHP install prefix}"
[[ "$prefix" = /* && "$prefix" != *[[:space:]]* && -d "$prefix" && ! -e "$prefix/lib" ]] ||
    { echo "Expected a fresh absolute PHP prefix without whitespace" >&2; exit 2; }
case "$target" in
    aarch64-apple-ios)     openssl_target=ios64-xcrun ;;
    aarch64-apple-ios-sim) openssl_target=iossimulator-arm64-xcrun ;;
    x86_64-apple-ios)      openssl_target=iossimulator-x86_64-xcrun ;;
    *) echo "Unsupported iOS target: $target" >&2; exit 2 ;;
esac

jobs="${JOBS:-3}"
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
    tar -xf "$archive" -C "$work/$name" --strip-components=1
}
# Keep the source pins in sync with platform/macos/build-php-libs.sh.
unpack "${OPENSSL_SOURCE_ARCHIVE:-}" \
    https://github.com/openssl/openssl/releases/download/openssl-3.5.10/openssl-3.5.10.tar.gz \
    809c73022dfbda5dc7c6c6908cb838d59cbbace61c02f4e6b5cbf0b3c456ca03 openssl
unpack "${LIBZIP_SOURCE_ARCHIVE:-}" https://libzip.org/download/libzip-1.12.1.tar.gz \
    3b66fe92cbc768d8d4d16e1427bfb7399e15d9c2795c2fc482e7b30a6332a422 libzip

unset CC CXX CFLAGS CPPFLAGS LDFLAGS MACOSX_DEPLOYMENT_TARGET
(
    cd "$work/openssl"
    export CFLAGS="-O3 -fPIC -target $clang_target -isysroot $SDKROOT"
    perl Configure "$openssl_target" --prefix="$prefix" --libdir=lib --openssldir=/etc/ssl \
        no-shared no-module no-dso no-tests
    make -j"$jobs" build_libs
    make install_dev
)
cmake -S "$work/libzip" -B "$work/zip-build" -DCMAKE_BUILD_TYPE=Release \
    -DCMAKE_SYSTEM_NAME=iOS -DCMAKE_OSX_SYSROOT="$SDKROOT" -DCMAKE_OSX_ARCHITECTURES="$arch" \
    -DCMAKE_OSX_DEPLOYMENT_TARGET="$minimum" -DCMAKE_C_COMPILER="$(xcrun --sdk "$sdk" --find clang)" \
    -DZLIB_INCLUDE_DIR="$SDKROOT/usr/include" -DZLIB_LIBRARY="$SDKROOT/usr/lib/libz.tbd" \
    -DCMAKE_INSTALL_PREFIX="$prefix" -DCMAKE_INSTALL_LIBDIR=lib -DCMAKE_POSITION_INDEPENDENT_CODE=ON \
    -DBUILD_SHARED_LIBS=OFF -DBUILD_TOOLS=OFF -DBUILD_REGRESS=OFF -DBUILD_OSSFUZZ=OFF \
    -DBUILD_EXAMPLES=OFF -DBUILD_DOC=OFF -DENABLE_BZIP2=OFF -DENABLE_LZMA=OFF -DENABLE_ZSTD=OFF \
    -DENABLE_COMMONCRYPTO=ON -DENABLE_GNUTLS=OFF -DENABLE_OPENSSL=OFF
cmake --build "$work/zip-build" --parallel "$jobs"
cmake --install "$work/zip-build"
for name in zip ssl crypto; do
    test -s "$prefix/lib/lib$name.a"
    xcrun --sdk "$sdk" lipo "$prefix/lib/lib$name.a" -verify_arch "$arch"
done
mkdir -p "$prefix/share/surface"
install -m 644 "$work/openssl/LICENSE.txt" "$prefix/share/surface/OPENSSL-LICENSE"
install -m 644 "$work/libzip/LICENSE" "$prefix/share/surface/LIBZIP-LICENSE"

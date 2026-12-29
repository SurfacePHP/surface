#!/usr/bin/env bash
set -euo pipefail

# Called by build-php.sh with an empty, ABI-specific scratch directory.
work="${1:?Missing work directory}"
abi="${2:?Missing ABI}"
api="${3:?Missing Android API level}"
ndk="${ANDROID_NDK_HOME:?Missing Android NDK}"
toolchain="$ndk/toolchains/llvm/prebuilt/linux-x86_64"
sysroot="$toolchain/sysroot"
prefix="$work/install"
jobs="${JOBS:-8}"
case "$abi" in
    arm64-v8a) target=aarch64-linux-android; arch=android-arm64 ;;
    x86_64) target=x86_64-linux-android; arch=android-x86_64 ;;
    *) echo "Unsupported ABI: $abi" >&2; exit 1 ;;
esac

unpack() {
    local name="$1" archive="$2" url="$3" checksum="$4"
    if [[ -z "$archive" ]]; then
        archive="$work/$name.tar.gz"
        curl --proto '=https' --proto-redir '=https' --fail --location --retry 3 --silent --show-error \
            "$url" --output "$archive"
    fi
    [[ -f "$archive" && ! -L "$archive" ]] || { echo "Missing archive for $name" >&2; exit 1; }
    printf '%s  %s\n' "$checksum" "$archive" | sha256sum --check
    mkdir "$work/$name"
    tar -xf "$archive" --strip-components=1 -C "$work/$name"
}
unpack openssl "${OPENSSL_SOURCE_ARCHIVE:-}" \
    https://github.com/openssl/openssl/releases/download/openssl-3.5.10/openssl-3.5.10.tar.gz \
    809c73022dfbda5dc7c6c6908cb838d59cbbace61c02f4e6b5cbf0b3c456ca03
unpack libzip "${LIBZIP_SOURCE_ARCHIVE:-}" https://libzip.org/download/libzip-1.12.1.tar.gz \
    3b66fe92cbc768d8d4d16e1427bfb7399e15d9c2795c2fc482e7b30a6332a422

(
    cd "$work/openssl"
    export PATH="$toolchain/bin:$PATH" ANDROID_NDK_ROOT="$ndk"
    perl Configure "$arch" -D__ANDROID_API__="$api" --prefix="$prefix" --libdir=lib --openssldir=/etc/ssl \
        no-shared no-tests no-apps no-module no-dso -fPIC
    make -j"$jobs" build_libs
    make install_dev
)

# Both libzip and PHP use the public NDK zlib API. Keep optional codecs and
# host crypto providers out of libzip, as in the desktop static build.
cmake -S "$work/libzip" -B "$work/zip-build" -DCMAKE_BUILD_TYPE=Release \
    -DCMAKE_TOOLCHAIN_FILE="$ndk/build/cmake/android.toolchain.cmake" \
    -DANDROID_ABI="$abi" -DANDROID_PLATFORM="android-$api" \
    -DZLIB_INCLUDE_DIR="$sysroot/usr/include" -DZLIB_LIBRARY="$sysroot/usr/lib/$target/$api/libz.so" \
    -DCMAKE_INSTALL_PREFIX="$prefix" -DCMAKE_INSTALL_LIBDIR=lib -DCMAKE_POSITION_INDEPENDENT_CODE=ON \
    -DBUILD_SHARED_LIBS=OFF -DBUILD_TOOLS=OFF -DBUILD_REGRESS=OFF -DBUILD_OSSFUZZ=OFF \
    -DBUILD_EXAMPLES=OFF -DBUILD_DOC=OFF -DENABLE_BZIP2=OFF -DENABLE_LZMA=OFF -DENABLE_ZSTD=OFF \
    -DENABLE_COMMONCRYPTO=OFF -DENABLE_GNUTLS=OFF -DENABLE_OPENSSL=OFF
cmake --build "$work/zip-build" --parallel "$jobs"
cmake --install "$work/zip-build"
for name in zip ssl crypto; do
    test -s "$prefix/lib/lib$name.a"
done
install -m 644 "$work/openssl/LICENSE.txt" "$prefix/OPENSSL-LICENSE"
install -m 644 "$work/libzip/LICENSE" "$prefix/LIBZIP-LICENSE"

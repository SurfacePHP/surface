#!/usr/bin/env bash
# Prerequisites for the disposable hosted machine only.
set -euo pipefail
[[ "$UID" != 0 && "$RUNNER_ENVIRONMENT" == github-hosted && "$GITHUB_REPOSITORY" == SurfacePHP/surface &&
   "$RUNNER_OS" == Linux && "$KIT_NAME" == SurfacePHP-*-linux-x64 && -z "${GH_TOKEN:-}${GITHUB_TOKEN:-}" ]]
sudo apt-get update -qq
sudo apt-get install -y libsecret-1-0 libgtk-4-1 libwebkitgtk-6.0-4 libasound2t64 \
    gstreamer1.0-plugins-base gstreamer1.0-plugins-good xvfb xauth at-spi2-core mesa-vulkan-drivers \
    libzip4t64 libonig5 libsodium23 libcurl4t64 libicu74 imagemagick tesseract-ocr tesseract-ocr-rus \
    zbar-tools qrencode fonts-dejavu-core desktop-file-utils libglib2.0-bin
sudo apt-get install -y --no-install-recommends dbus-x11 makepkg pacman-package-manager zstd \
    libarchive-tools rpm flatpak ostree librsvg2-bin gnupg squashfs-tools librsvg2-common libgdk-pixbuf2.0-bin
bash tests/ci-image-tools.sh
cargo build --locked --manifest-path tests/x11/Cargo.toml --target-dir tests/x11/target
npm install --prefix "$RUNNER_TEMP/browser" --no-audit --no-fund --ignore-scripts --no-save playwright@1.64.1
"$ANDROID_HOME/cmdline-tools/latest/bin/sdkmanager" 'platforms;android-36' 'build-tools;36.0.0'
gdk-pixbuf-thumbnailer platform/linux/appimage-flatpak/surface.svg "$RUNNER_TEMP/icon.png"
test -s "$RUNNER_TEMP/icon.png"
# Let libalpm initialize its own versioned database on this fresh VM.
test "$(pacman-conf DBPath | sed 's:/*$::')" = /var/lib/pacman
sudo mkdir -p /var/lib/pacman/sync
if test -d /var/lib/pacman/local; then sudo pacman-db-upgrade; fi
sudo pacman -Dk
test -s /var/lib/pacman/local/ALPM_DB_VERSION
pacman -Dk
mkdir -m 700 "$RUNNER_TEMP/formats"
cd "$RUNNER_TEMP"
curl --proto '=https' --proto-redir '=https' --retry 3 --limit-rate 3M -fsSL \
    https://github.com/AppImage/appimagetool/releases/download/continuous/appimagetool-x86_64.AppImage -o appimagetool
curl --proto '=https' --proto-redir '=https' --retry 3 --limit-rate 3M -fsSL \
    https://github.com/AppImage/type2-runtime/releases/download/continuous/runtime-x86_64 -o runtime-x86_64
echo 'e8c1169c4af66c3184d7ee110713d4be04befe671fa358e2c1591ee840553b03  appimagetool' | sha256sum -c -
echo '617aa77314d57c8b8e4fae9c3f0b35af7b30d5529cb69e98f64f92510ed98a46  runtime-x86_64' | sha256sum -c -
chmod +x appimagetool

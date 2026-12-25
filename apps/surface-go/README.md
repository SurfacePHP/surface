<p align="center">
  <img src="branding/logo-banner.png" alt="Surface Go" width="100%">
</p>

<p align="center">
  <strong>Edit PHP on your computer. Preview native screens on Android.</strong>
</p>

<p align="center">
  <a href="https://github.com/SurfacePHP/go/releases"><img alt="Android preview" src="https://img.shields.io/badge/Android-preview-444950?style=flat-square&amp;logo=github"></a>
  <img alt="Android ARM64 and x86_64" src="https://img.shields.io/badge/Android-ARM64%20%2F%20x86__64-14765e?style=flat-square&amp;logo=android&amp;logoColor=white">
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md"><img alt="33 official plugins" src="https://img.shields.io/badge/plugins-33-14765e?style=flat-square"></a>
  <a href="#sponsors"><img alt="Sponsor: Layeron" src="https://img.shields.io/badge/Sponsor-Layeron-25272b?style=flat-square&amp;logo=githubsponsors&amp;logoColor=ff91c1"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#pair-your-device">Pair your device</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/wiki/Surface-Go.md">Guide</a> ·
  <a href="https://github.com/SurfacePHP/surface">SurfacePHP</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

[Download the APK](https://github.com/SurfacePHP/go/releases) on your Android device.
On your computer, [install the desktop SDK](https://surfacephp.com/guide/install)
with **curl** on Linux or macOS:

```sh
curl -fsSL https://surfacephp.com/install | sh
```

Or use **Composer** with PHP 8.4.1+:

```sh
composer global require surfacephp/surface
```

## Pair your device

Connect your phone over USB with debugging enabled. In your native project, run:

```sh
adb reverse tcp:8765 tcp:8765
surface go .
```

Open **Surface Go** and scan the terminal QR code. Without `qrencode`, choose **Enter server manually** and enter `127.0.0.1:8765` and the printed token. **Paste** reads the clipboard only when tapped.

Use one server address and its matching token. If you edit the address,
enter the token again. Leaving the screen cancels pending scan and paste
results. Editing the token also discards a pending clipboard read.

### New in 0.5.0

- **Home** keeps five recent server addresses and up to five pins. Tap an address and enter a fresh token. Different projects on the same address share one entry.
- **Tools** checks the device network, shows the platform and CPU architecture and offers Wi-Fi and Android USB setup. A network connection does not guarantee the server is reachable.
- **Settings** lets you clear recent servers after confirmation. To remove a pinned address, unpin it before clearing.

Run `php apps/surface-go/tests/launcher.php` in a SurfacePHP checkout with Composer dependencies installed in both projects.

![PHP runs on your computer while Android renders the interface and sends events back](branding/preview.png)

<details>
<summary>Wi-Fi, plugins and development builds</summary>

For trusted Wi-Fi, use `surface go . --host <LAN-IP>` instead. Preview traffic is token-authenticated but unencrypted.

PHP edits reload automatically and restore compatible Signals. The development client includes all 33 official plugins. Install matching PHP packages in your project. New native code requires a new client build. Local project assets are not transferred.

Pairing tokens are not saved. QR decoding runs on-device using ZXing Core 3.5.3 (Apache-2.0).

Build from a recursive [SurfacePHP checkout](https://github.com/SurfacePHP/surface):

```sh
CARGO_BUILD_JOBS=1 bash apps/surface-go/build-android.sh x86_64 arm64-v8a
```

The development APK is written to `dist/surface-go.apk`. Both mobile build
scripts use Python 3 and Composer to install the 33 locked plugins offline in
a fresh temporary project. They copy the same plugin sources as the SDK
catalog and skip Git and Cargo caches. The checkout's `vendor/` stays intact.

To inspect the project before compiling, run
`python3 apps/surface-go/prepare.py /path/to/new-directory`. Supply
`--composer-phar /path/to/composer.phar` to use a local PHAR.

### iOS simulator (development)

On macOS with Xcode, use the SDK source checkout and the matching simulator
PHP runtime. For Apple Silicon:

```sh
CARGO_BUILD_JOBS=1 bash apps/surface-go/build-ios.sh aarch64-apple-ios-sim
```

Install the resulting `.app` from `dist/apple/go/aarch64-apple-ios-sim`.
Choose manual pairing and enter `http://127.0.0.1:8765` and the token from
`surface go .` on the Mac. The simulator has no camera. The client links only
plugins that provide an Apple mobile implementation; the build lists the rest.

</details>

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)

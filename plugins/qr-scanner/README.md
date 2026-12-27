<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP QR Scanner" width="100%"></a>
</p>

<p align="center"><strong>Scan QR codes and barcodes locally with the device camera.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/qr-scanner"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/qr-scanner?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/QrScanner.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

Run `surface plugin add qr-scanner` in a local 1.0.0-rc.1 project. With Composer
use the command below.

Android uses ZXing. The development iOS backend uses AVFoundation and
requires a physical device, camera permission and `NSCameraUsageDescription`.
It has not yet been verified on hardware. Cancelling the scanner returns `null`.
The iOS deadline covers permission and capture together (four minutes).
Backgrounding or interrupting the camera cancels the scan. Camera errors
and timeouts reject it. Rebuild your iOS app after updating the package.
The SDK's `tests/apple-callbacks.php --package qr-scanner` checks orientation,
format filtering, dismissal, permission races and session cleanup with
synthetic capture events.

```sh
composer require surfacephp/qr-scanner
```

Rebuild your Android app (API 33+).

## Usage

Enable barcode formats such as EAN-13 and Code 128 alongside QR codes:

```php
use Surface\QrScanner\QrScanner;

QrScanner::scan(includeBarcodes: true)->then(
    fn (?string $text) => print $text ?? 'Cancelled',
    fn (Throwable $error) => error_log($error->getMessage()),
);
```

<details>
<summary>API notes and limitations</summary>

`scan()` reads QR only. `scan(includeBarcodes: true)` also accepts ZXing
formats such as Code 128 and EAN-13. Both return a `NativeRequest`.
The plugin requests camera access on demand. Cancellation and leaving the
foreground resolve to `null`; permission denial and camera errors reject.
Decoding runs locally. Surface Go forwards only the result to the PHP worker.

Rebuild Android clients with 1.0.0-rc.1 for the permission deadline
(120 seconds) and scan deadline (150 seconds after opening). On timeout the
scanner releases the camera and rejects the request. Ask the user before
retrying. The SDK's `tests/android-qr.php` provides the synthetic camera image
for the `scan` case in `tests/android-native-suite.php`.

The Android builder caches ZXing Core 3.5.3 (Apache-2.0) after verifying
its SHA-256. Run the decoder regression after the first build:

```sh
jar="${XDG_CACHE_HOME:-$HOME/.cache}/surfacephp/android/zxing-core-3.5.3.jar"
out="$(mktemp -d)"
javac --release 8 -cp "$jar" -d "$out" android/Decoder.java tests/DecoderTest.java
java -cp "$out:$jar" dev.surfacephp.plugins.scanner.DecoderTest
```

</details>

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)


## Desktop support

Linux, macOS and Windows: scan a PNG or JPEG selected through a file dialog. This uses local decoding, no webcam or network. Install Zenity on Linux. Cancellation returns null.

Migration to 1.0.0-rc.1: keep the existing PHP call and handle a rejected
request for a failed dialog, missing code or invalid image. Desktop images
are limited to 24 MiB and 6000 pixels per dimension. The Linux picker times
out after five minutes and treats cancellation separately from GTK diagnostics.
`tests/linux-actions.php` in the SDK checks both scan modes with a known QR code.

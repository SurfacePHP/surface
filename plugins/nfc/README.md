<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP NFC" width="100%"></a>
</p>

<p align="center"><strong>Inspect a nearby tag or read and replace NDEF text.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/nfc"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/nfc?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/Nfc.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

With the offline SDK, run `surface plugin add nfc` in the project. With Composer:

```sh
composer require surfacephp/nfc
```

Rebuild your Android app (API 33+).

The iOS development backend requires an NFC-capable iPhone,
`NFCReaderUsageDescription` and the **Near Field Communication Tag Reading**
capability in Xcode. Use the corresponding entitlement in the provisioning
profile and signed application. iOS exposes only `Ndef` in `technologies`;
`inspect(includeId: true)` and `requestEnable()` reject on iOS.

## Usage

Start a foreground scan, then present a tag within 30 seconds:

```php
use Surface\Nfc\Nfc;

Nfc::inspect()->then(function (array $tag): void {
    echo $tag['kind'];
});
```

<details>
<summary>API notes and limitations</summary>

Foreground NFC text reader and writer. read returns the first UTF-8 or UTF-16 NDEF text record. write replaces the entire NDEF message on the next writable formatted tag. Tap within 30 seconds. cancel stops waiting.

- `Nfc::available()`
- `Nfc::requestEnable()` opens Android settings when disabled. It returns the
  adapter state on return, or `false` when no NFC adapter exists.
- `Nfc::inspect()` returns `technologies`, `kind` (`non-ndef`, `empty`, `text`, `uri` or `other`), `records` and `textBytes` without returning tag IDs or content. `inspect(includeId: true)` also returns the hexadecimal `uid`, which can be empty or randomized.
- `Nfc::read()`
- `Nfc::write(string $text)`
- `Nfc::cancel()`

</details>

## Migration to 1.0.0-rc.1

Rebuild Android and iOS clients. Android settings have a 120-second deadline. The 30-second
scan deadline includes tag I/O. `cancel()` and leaving the foreground close
the reader. Handle `NativePluginException` for an unavailable reader,
timeout, cancellation or locked tag. If a write was already sent when
interrupted, inspect the tag before retrying. Use nonblank text of at most
32,000 UTF-8 bytes and check the tag's smaller capacity.

NFC is mobile-only. `tests/android-callbacks.php` exercises cancellation
while connecting to a synthetic tag; `tests/android-actions.php` checks
Android's NDEF codec and unavailable hardware. The SDK's
`tests/apple-callbacks.php --package nfc` exercises Core NFC with synthetic
tags, including duplicate callbacks, backgrounding and capacity limits.
Use only a disposable,
authorized tag for a real write/read test.

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)

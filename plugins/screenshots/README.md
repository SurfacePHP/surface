<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Screenshots" width="100%"></a>
</p>

<p align="center"><strong>Capture your app window as a PNG or block screenshots on sensitive screens.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/screenshots"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/screenshots?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/Screenshots.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

```sh
composer require surfacephp/screenshots
```

With a local 1.0 candidate SDK, run `surface plugin add screenshots` in the project instead.
Rebuild your Android app (API 33+).

The iOS development backend captures the app window to a temporary PNG.
iOS cannot prevent still screenshots: `protect()` reports an error and
`isProtected()` returns false. Recording privacy is a separate window API.
Only one capture can run at a time. It needs a foreground window with up
to 33,554,432 pixels. Backgrounding the app or waiting longer than 30
seconds cancels an unfinished capture and removes the undelivered PNG.
The SDK's `tests/apple-callbacks.php --package screenshots` checks capture
cleanup and the 32-event recording queue with a simulated window.

## Usage

Enable protection before showing private content. Disable it when leaving the screen.

```php
use Surface\Screenshots\Screenshots;

$protection = Screenshots::protect(true);
```

To observe recording visibility on Android 15+ and iOS:

```php
Screenshots::watchRecording()->then(
    static fn(bool $active) => print($active ? 'Recording' : 'Idle'),
    static fn(Throwable $error) => error_log($error->getMessage()),
);
```

After startup, call `Screenshots::nextRecordingChange()` from a timer or a
button. It resolves to `true` on start, `false` on stop and `null` when the
queue is empty. Up to 32 changes are retained. Use `stopWatching()` when
leaving the screen. Reading before startup or after stopping reports an
error. Repeating `watchRecording()` reports the current state.

Android declares the normal `android.permission.DETECT_SCREEN_RECORDING`
permission. Android reports when the app is visible in a system projection.
iOS screen capture can also indicate mirroring. Neither API reads video frames.
These events are separate from still screenshot detection.

<details>
<summary>API notes and limitations</summary>

App window PNG capture and FLAG_SECURE protection. `capture()` returns an app-private cache path on the device; delete it after use. Protected windows cannot be captured.

- `Screenshots::protect(bool $enabled)`
- `Screenshots::isProtected()`
- `Screenshots::capture()`

</details>

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)


## Desktop support

Desktop capture returns a private PNG path. On Linux the interactive XDG Screenshot portal may select the entire display and retain its own copy. On macOS use the window picker with Screen Recording permission. On Windows PrintWindow captures the app window; GPU surfaces may be blank. No capture protection. Delete sensitive PNGs when finished.

## Migration

The original protection and capture methods retain their signatures. This
release requires SurfacePHP 1.0.0-rc.1 or later. Rebuild the host to register
the permission and activity cleanup callback. The window remains protected
until each caller (`protect`, `SystemWindow::preventScreenshots` and
`SystemWindow::privacyShield`) has released its own flag. Capture can be
cancelled when the window becomes protected or leaves the foreground. Handle
`NativePluginException` for recording events on desktop and Android 13–14.

Rebuild desktop apps with the updated native library. Desktop captures are
validated as still PNGs up to 32 MiB, 16384 pixels per side and 128 MiB
decoded. On Linux a cancelled or timed-out (60 seconds) portal request
rejects the request. A retry opens a new portal connection. Only the app's
private copy is managed by this plugin. The SDK's `tests/linux-portals.php`
uses a local test service and a static PNG.

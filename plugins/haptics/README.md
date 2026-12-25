<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Haptics" width="100%"></a>
</p>

<p align="center"><strong>Give a tap or confirmation a short physical response.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/haptics"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/haptics?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/Haptics.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

```sh
composer require surfacephp/haptics
```

With a local 1.0 candidate SDK, run `surface plugin add haptics` in the project instead.
Rebuild your app. [Platform support](https://github.com/SurfacePHP/surface/blob/main/docs/plugin-platforms.md)

## Usage

Request a single 40 ms pulse from a button handler:

```php
use Surface\Haptics\Haptics;

$pulse = Haptics::vibrate(40);
```

To request two pulses separated by an 80 ms pause:

```php
Haptics::pattern([35, 80, 70])->then(
    static fn(bool $sent) => print($sent ? 'Requested' : 'Unavailable'),
    static fn(Throwable $error) => error_log($error->getMessage()),
);
```

Pass an odd-length list starting and ending with a pulse. Each entry must be
1–1000 ms, with at most 16 pulses and 5000 ms total. Optional `amplitude` is
1–255. Invalid input throws `InvalidArgumentException` immediately.

<details>
<summary>API notes and limitations</summary>

Invoke from user actions. All methods return a `Surface\NativeRequest`; use
`then()` for completion, or `poll()` and `result()` without blocking the UI. `feedback()`
uses Android's view haptic feedback, respects system settings, and returns
whether feedback was performed. `vibrate()` requests a single pulse of
1–1000 milliseconds (default 30), returning `false` if no vibrator is
available. A successful request does not guarantee perceptible vibration.
`Haptics::vibrate(350, amplitude: 45)` requests a level from 1 to 255 and
returns `false` if the vibrator cannot control amplitude. Omit the level
to use the system default.

Android API 33+ is supported. The Composer metadata includes the normal
`android.permission.VIBRATE` permission for explicit vibration; view haptic
feedback alone does not need it. No runtime permission prompt is required.

</details>

## Platforms and migration

Android uses a waveform, iOS uses Core Haptics, and Windows schedules pulses
on a worker with `SimpleHapticsController`. Hardware and system policy can
prevent playback. macOS provides `feedback()` only. Linux has no standard
device vibration API. Unsupported operations fail with `NativePluginException`.
Existing calls retain their signatures. Rebuild before using `pattern()`;
Windows now checks intensity support when an amplitude is supplied.
On iOS, start playback from the foreground. A new pattern replaces the
previous one, and backgrounding the app stops the engine. A missing engine
or failed start is reported through the error callback.

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)

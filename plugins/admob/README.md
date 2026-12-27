<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP AdMob" width="100%"></a>
</p>

<p align="center"><strong>Google Mobile Ads for SurfacePHP on Android and iOS</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/admob"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/admob?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center"><a href="LICENSE">MIT</a> · <a href="https://opencollective.com/surfacephp">Sponsor SurfacePHP</a></p>

Native Google Mobile Ads for SurfacePHP on Android and iOS. Supports banner,
interstitial and rewarded ads in a custom application.

## Installation

Run in your SurfacePHP project:

```bash
composer require surfacephp/admob
```

With the local 1.0 candidate SDK run `surface plugin add admob` in a new app.
The PHP package installs offline. Gradle and Xcode need the pinned Google
dependencies in their caches or access to the corresponding repositories.

The plugin declares its Maven dependencies, static XCFrameworks and app
settings in `composer.json`. The mobile builder reads them automatically.
Use SurfacePHP 0.5.0 or newer (`surface update`). Surface Go cannot load
this plugin. For SurfacePHP 0.4.1 see the [manual build instructions](https://github.com/SurfacePHP/admob/blob/v0.2.0/README.md).

## Android

On Linux x64 install Android SDK 36, JDK 17 or 21 and Gradle 8.14.5 on PATH (or set `GRADLE`
to the executable). The first build downloads Google Mobile Ads from Google Maven.
From your app directory, build a demo using Google's test app ID:

```bash
export SURFACE_ANDROID_APP_ID=dev.example.ads SURFACE_ANDROID_LABEL=Ads
export SURFACE_ADMOB_APP_ID=ca-app-pub-3940256099942544~3347511713
surface check . --platform android
surface build . ../ads.apk --platform android
```

## iOS

On an Apple silicon Mac with Xcode, PHP 8.4+, Composer and Rust, run
`rustup target add aarch64-apple-ios-sim`. From your app directory:

```bash
export SURFACE_ADMOB_APP_ID=ca-app-pub-3940256099942544~1458002511
export SURFACE_APPLE_APP_ID=dev.example.ads
surface check . --platform ios
surface build . --platform ios
```

The builder downloads and verifies the Google Mobile Ads and User Messaging
Platform frameworks.

## PHP

Resolve applicable consent choices before initialization. The plugin does
not display a consent form. Use the normal project autoloader and event loop.

```php
use Surface\AdMob\AdMob;

$error = static fn (Throwable $e) => error_log($e->getMessage());
AdMob::initialize()->then(static function () use ($error) {
    AdMob::banner()->then(static fn () => error_log('Banner loaded'), $error);
}, $error);
```

Reserve 50 points/dp at the bottom for the 320×50 overlay. Call
`AdMob::hideBanner()` to remove it. Android removes it when the host stops.
Call `AdMob::interstitial()` at a natural break or `AdMob::rewarded()` from
an opt-in button. Both requests resolve on dismissal:

```php
AdMob::rewarded()->then(static function (array $result) {
    if ($result['earned']) {
        // Credit $result['amount'] of $result['type'] here.
    }
}, $error);
```

Omitting the unit ID always requests a Google demo ad. For production,
replace the build-time app ID (`~`) and pass each platform's own ad unit ID
(`/`) to `banner`, `interstitial` or `rewarded`.

## Errors and migration from 0.x

Keep the same PHP calls. Rebuild the native app after updating the package.
An invalid unit ID throws `InvalidArgumentException`. Handle asynchronous errors
with the second `then()` callback. The app ID and the ad unit ID are distinct.
Initialization and ad loads time out after 45 seconds; a fullscreen presentation
without a dismissal callback times out after another 225 seconds. These errors
allow a new request and never grant a reward. Only one fullscreen operation can
be pending. Android and iOS remove the banner and cancel unfinished ad loads
when the app enters the background. A displayed fullscreen ad still reports
its own dismissal. There is no desktop backend.

The first reward callback must have a nonblank type and a positive, finite
amount. Malformed rewards reject on dismissal. Duplicates, callbacks after
termination, and late responses to an earlier load cannot grant a reward.
The SDK tests `tests/admob-callbacks.php` and `tests/apple-callbacks.php
--package admob` exercise both native adapters with inert providers and a
manual clock. They do not contact the ad network.

For a manual check use the test app IDs above, omit all unit IDs, and wait for
`initialize()` to complete before loading an ad. Verify the test banner appears
and disappears with `hideBanner()`, close the test interstitial, and compare
early dismissal and completion of the opt-in rewarded test. Never click ads as
part of a test. Repeat with the network disabled and check the error callback.

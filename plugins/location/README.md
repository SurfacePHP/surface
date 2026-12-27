<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Location" width="100%"></a>
</p>

<p align="center"><strong>Get one foreground location fix without background tracking.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/location"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/location?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/Location.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

With the offline 1.0.0-rc.1 SDK, run `surface plugin add location`. With Composer:

```sh
composer require surfacephp/location
```

Rebuild your app. [Platform support](https://github.com/SurfacePHP/surface/blob/main/docs/plugin-platforms.md)

On iOS the development backend requests one foreground Core Location fix.
Set `SURFACE_APPLE_NSLocationWhenInUseUsageDescription` to explain its purpose.

## Usage

Request coordinates when the user taps Locate:

```php
use Surface\Location\Location;

Location::current()->then(
    static function ($position): void {
        echo $position === false ? 'Cancelled' : "Accuracy: {$position['accuracy']} m";
    },
    static fn(Throwable $error) => print('Location unavailable'),
);
```

<details>
<summary>API notes and limitations</summary>

Call the operation from an explicit foreground user action. Android asks for
foreground location permission through the system dialog when necessary; approximate permission is
accepted. The result contains `latitude` and `longitude` in decimal degrees,
`accuracy` in meters (or `null` if unavailable), and `timestamp` in Unix
milliseconds. Android may supply a recent cached location.

A single acquisition times out after 30 seconds and is cancelled if the
app leaves the foreground. Permission denial or cancellation resolves to
`false`. Disabled location services and unavailable providers reject the request. There is
no background location permission, tracking service, or continuous updates.

`Location::requestEnable()` opens Android's location settings when needed.
It resolves to the service state when you return. In 1.0.0-rc.1 the settings
screen and permission dialog each have a 120-second deadline. A timeout or
invalid fix rejects the request. `tests/android-actions.php` in the SDK checks
denial, disabled services, opening settings and two synthetic foreground fixes.

</details>

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)


## Desktop support

On Linux `current()` requests one user-approved fix from the XDG Location
portal. Install a portal backend supporting location and a working GeoClue
provider. The request times out after 60 seconds. `requestEnable()` is
Android-only. On Windows and macOS allow the app to use location in system
privacy settings. Check availability in the foreground and handle provider
failure before retrying.

## Migration

Rebuild with the 1.0.0-rc.1 desktop library. Linux now resolves a cancelled
portal request to `false`, validates the coordinates and preserves fractional
seconds as milliseconds. Each call has a separate session which is closed on
success, error, timeout and normal exit. `tests/linux-portals.php` exercises
these cases using synthetic positions on a private session bus.

On iOS and macOS, each `current()` request has a 60-second deadline.
Rebuild both clients to reject invalid coordinates, accuracy or timestamps
and to release the location manager on every exit. Denying permission now
resolves to `false` on macOS, as it does on iOS. Also check for `false`
when returning from the background on iOS. Only request a fix while the
app is active. Closing either Apple host stops the manager and detaches
its delegate. Provider errors and timeouts
still reject. `tests/apple-callbacks.php --package location` in the SDK
exercises synthetic fixes and late delegate calls.

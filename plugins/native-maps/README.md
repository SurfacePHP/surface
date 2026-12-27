<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Native Maps" width="100%"></a>
</p>

<p align="center"><strong>Show an interactive OpenStreetMap marker or open directions in a maps app.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/native-maps"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/native-maps?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/NativeMaps.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

With the offline SDK, run `surface plugin add native-maps` in the project. With Composer:

```sh
composer require surfacephp/native-maps
```

Rebuild your Android app (API 33+).

The iOS development backend uses a MapKit sheet for `open()` and Apple
Maps links for search, directions and external display.
Call from the foreground. A declined external handoff or an interrupted
opening returns `false`. A missing search reply times out after 15 seconds
and an unconfirmed sheet after 240 seconds. A visible map stays open until
you close it or leave the app. The SDK's `tests/apple-callbacks.php --package
native-maps` checks the marker, zoom, escaped search, dismissal and retry.

## Usage

Open a map centered on the Eiffel Tower. No API key or location permission is needed.

```php
use Surface\NativeMaps\NativeMaps;

$map = NativeMaps::open(48.85837, 2.29448, 'Tour Eiffel', zoom: 14);
```

<details>
<summary>API notes and limitations</summary>

- `NativeMaps::open(float $latitude, float $longitude, string $label = '', int $zoom = 14)` opens a native map with a marker, drag, double-tap zoom, zoom buttons and recenter. Latitude ±85.05112878, longitude ±180, zoom 2–19. Resolves on opening, not on tile download.
- `NativeMaps::show(float $latitude, float $longitude, string $label = '')` hands off to an external app.
- `NativeMaps::directions(float $latitude, float $longitude)`
- `NativeMaps::search(string $query)`

The Android embedded view fetches visible tiles from `tile.openstreetmap.org` over HTTPS.
Tile coordinates identify the viewed area. Tiles are cached for seven days;
stale tiles remain usable on network failure. Map data © [OpenStreetMap contributors](https://www.openstreetmap.org/copyright).
The public [tile service](https://operations.osmfoundation.org/policies/tiles/) is best effort and not for bulk or offline downloads.

</details>

## Migration to 1.0.0-rc.1

Keep using `show()` for external display and `open()` for the mobile map.
Invalid coordinates, an empty search or an out-of-range zoom throw
`InvalidArgumentException`. Handle a missing external handler through the
request's error callback. Reopen a dismissed map after returning from the
background. `tests/android-actions.php` checks exact destination URIs with
a local receiver, and `tests/android-checks.php` exercises drag and zoom.

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)


## Desktop support

Linux, macOS and Windows: external browser handoff only. open/show and search send coordinates or a search term to OpenStreetMap; directions opens Google Maps. No embedded map or custom label on desktop.

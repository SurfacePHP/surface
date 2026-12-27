<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Device" width="100%"></a>
</p>

<p align="center"><strong>Read the platform and CPU architecture without collecting device identifiers.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/device"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/device?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/Device.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

With the offline SDK, run `surface plugin add device` in the project. With Composer:

```sh
composer require surfacephp/device
```

Rebuild your app. [Platform support](https://github.com/SurfacePHP/surface/blob/main/docs/plugin-platforms.md)

## Usage

Inside a running SurfacePHP app:

```php
use Surface\Device\Device;

$device = Device::info();
echo $device['platform'], ' / ', $device['architecture'];
```

<details>
<summary>API notes and limitations</summary>

The result contains `platform`, `architecture` and `family`.
The SDK's `tests/apple-callbacks.php --package device` runs the synchronous
iOS entry point and checks the JSON result, invalid inputs and retry.
The SurfacePHP host and a matching prebuilt native plugin library are
required when running the application. SurfacePHP packaging discovers the
plugin through Composer's installed metadata.

</details>

## Platforms and migration

Android, Linux, Windows, macOS and iOS report the running client's platform.
In a preview session that can differ from the PHP worker's platform. `info()`
remains synchronous in 1.0.0-rc.1. Rebuild the app with the matching native
library and CPU architecture. If loading fails, check `surface check .` and
the packaged plugin list. Plain PHP has no native host. The SDK's
`examples/device` uses the values in a visible window.

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)

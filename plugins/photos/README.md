<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Photos" width="100%"></a>
</p>

<p align="center"><strong>Choose images from the system picker or browse the photo library.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/photos"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/photos?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/Photos.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

With the local 1.0.0-rc.1 SDK, run `surface plugin add photos` from the
project directory. With Composer:

```sh
composer require surfacephp/photos
```

Rebuild with a SurfacePHP SDK that supports `photos`, `files`.

## Usage

Pick one image and limit its longest side to 1280 pixels:

```php
use Surface\Photos\Photos;

Photos::pick(static function (?array $images, ?string $error): void {
    if ($error !== null || !$images) {
        echo $error ?? 'Cancelled';
        return;
    }
    $image = $images[0];
    echo $image['status'] === 'read'
        ? "{$image['name']}: {$image['width']} × {$image['height']}"
        : 'Image too large';
}, limit: 1, maxDimension: 1280);
```

<details>
<summary>API notes and limitations</summary>

`pick()` opens the system image chooser. It returns a list of images with
`name`, `mime`, `width`, `height`, `size`, `status` and `base64`; cancellation
returns an empty list. On Android this does not require broad media access.
`pickerAvailable()` refers only to the embedded `PhotosPicker` view (iOS 17+).
Check `access()` and `requestAccess()` before listing assets with `recent()`.
For direct library access on Apple platforms configure the app's photo library
usage description. `thumbnail()` and `load()` need an accessible asset ID.
When access is limited, offer `presentLimitedPicker()` only on a supporting
system. Resubscribe with `nextChange()` after handling each change. Use `pick()`
when a library or the embedded view is unavailable.

**Migration to 1.0.0-rc.1:** rebuild the standalone host. Linux and Windows
now validate selected JPEG, PNG, GIF and WebP images, respect `maxDimension`
and re-encode JPEGs when `quality` is specified. Scaling preserves the aspect
ratio and PNG transparency; scaling an animation yields a still JPEG. The
maximum is 24 million pixels and 16384 per side. Files over 16 MiB, beyond
64 MiB of input per selection, or beyond 16 MiB of combined output are
reported as `tooLarge` with no base64 data. Invalid images reject the selection.
Check `status` before decoding. Desktop selection uses the native file dialog;
the photo library and embedded view are separate capabilities. The Linux
regression is `tests/linux-photos.php` in the SDK source.

Asynchronous calls return a request ID. The callback receives the result and a nullable error string.

</details>

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)

<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Files" width="100%"></a>
</p>

<p align="center"><strong>Pick a document or read a large file one chunk at a time.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/files"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/files?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/Files.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

```sh
composer require surfacephp/files
```

With a local 1.0 candidate SDK, run `surface plugin add files` in the project instead.
Rebuild your app. [Platform support](https://github.com/SurfacePHP/surface/blob/main/docs/plugin-platforms.md)

## Usage

For images up to 1 MiB, `pick()` returns the file contents. Cancellation returns `null`.

```php
use Surface\Files\Files;

Files::pick('image/*')->then(function (?array $file): void {
    if ($file !== null) {
        echo $file['size'], ' bytes';
    }
});
```

`pickMany()` resolves to a list even for a single selection. Dismissing the picker
resolves to `null`. For example, from a button handler:

```php
Files::pickMany('text/plain', limit: 4)->then(
    static function (?array $files): void {
        foreach ($files ?? [] as $file) {
            echo strlen(base64_decode($file['base64'], true)), " bytes\n";
        }
    },
    static fn(Throwable $error) => error_log($error->getMessage()),
);
```

The limit is 1–16 documents (default 8), **1 MiB combined**. A larger or
unreadable selection fails as a whole. Invalid limits or MIME syntax throw
`InvalidArgumentException` before opening the picker. MIME information can be
missing or based on the file extension; validate content before using it.

<details>
<summary>API notes and limitations</summary>

`pick()` opens the Android Storage Access Framework document picker, then reads the single user-selected document. Its `Surface\NativeRequest` resolves to `null` on cancellation or an array containing `base64`, byte `size`, and `mimeType` (string or `null`). A document may contain at most 1 MiB; larger files and inaccessible documents fail through the request's error handler. No broad storage permission or persistent URI grant is used. One picker can be open at a time.

For large documents use `Files::open($mimeType)`. It returns
`null` on cancellation or a handle containing `id`, `name`, `size`, and
`mimeType` (metadata may be null). `Files::read($id)` reads the next chunk
of at most 64 KiB as `['base64' => ..., 'eof' => bool]`. Read sequentially
until EOF, then call `Files::close($id)` to release the stream. Opening
another document closes the previous stream. All three operations return
`NativeRequest`; handle failures through the error callback. A successful
read returns at most 65,536 bytes. The final read returns an empty string
with `eof: true`. Read again only after the previous request has completed.
The picker does not return a reusable path. A closed, replaced or unknown
handle fails with `NativePluginException`.

</details>

## Platforms and migration

`pick` and `pickMany` use Android's document picker, the iOS document picker,
NSOpenPanel on macOS, the Windows common file dialog, or Zenity on Linux.
Linux requires `file` for specific MIME requests. KDialog is a fallback for
one file only. On Linux and Windows the stream holds the original descriptor
and rejects unexpected EOF or growth beyond the advertised length. Apple
streams release security-scoped access on close, replacement, failed read
or shutdown. On iOS, entering the background cancels an open picker. Apple
accepts recognized MIME types and the `*/*`, `image/*`, `audio/*`, `video/*`
and `text/*` wildcards.
Keep `pick()` for the original single-document shape. Rebuild the host for
multiple selection and desktop/iOS streaming in 1.0.0-rc.1. Always collect
the `NativeRequest` asynchronously. No storage-wide permission is required.

On Android, iOS and macOS, wait for each operation before starting another. The picker
deadline is 240 seconds. Each subsequent provider operation has 30 seconds.
An interrupted read closes the stream; open the document again to retry.
When the provider supplies a length, an early EOF or extra data rejects the
read. A handle is valid only in the current host.

The SDK test application `tests/runtime/plugin-extensions/app.php` includes
a complete `Stream` action with validation, EOF and cleanup in `finally`.
Create a project with `surface new Docs`, run `surface plugin add files
share haptics screenshots` in `Docs`, copy the example to `app.php` and run
`surface run .`. Select a plain text file containing exactly 80,000 copies
of `Surface sample` followed by a line feed each (1,200,000 bytes). Expect
`Large stream verified`. Dismiss a second picker and expect `Cancelled`.

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)

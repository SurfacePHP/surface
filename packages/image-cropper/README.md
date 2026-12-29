# surfacephp/image-cropper

Run `surface plugin add image-cropper` from the candidate catalog and rebuild
for Android or iOS. Supply a rectangle from your UI in pixels after EXIF
orientation, with the origin at the top left. Processing stays on the device.

```php
use Surface\ImageCropper\ImageCropper;

$bytes = file_get_contents($inputPath);
ImageCropper::crop($bytes, x: 10, y: 20, width: 128, height: 128)->then(
    static fn(string $png) => file_put_contents($outputPath, base64_decode($png, true)),
    static fn(Throwable $e) => error_log($e->getMessage()),
);
```

Accepts PNG or JPEG bytes up to 4 MiB. Source limit: 8192 pixels per side
and 8388608 total pixels. Output limit: 1048576 pixels. The response is a
base64 PNG. The original stays unchanged. One crop at a time. Invalid
dimensions raise `InvalidArgumentException`; native errors include `invalid`,
`busy`, `bounds` and `failed`. Use `try`/`catch` around dispatch as well.

`php packages/image-cropper/tests/api.php` checks validation and simulated
transport. Mobile probes crop the green pixel of a red/green PNG and the
host verifies dimensions, checksums and decoded pixel data.

<?php

declare(strict_types=1);

namespace Surface\ImageCropper;

use InvalidArgumentException;
use Surface\Native;
use Surface\NativeRequest;

final class ImageCropper
{
    /** Pixel coordinates after EXIF orientation. Resolves to a base64-encoded PNG. */
    public static function crop(string $bytes, int $x, int $y, int $width, int $height): NativeRequest
    {
        if (strlen($bytes) > 4194304 || (!str_starts_with($bytes, "\x89PNG\r\n\x1a\n")
            && !str_starts_with($bytes, "\xff\xd8\xff"))) {
            throw new InvalidArgumentException('Expected up to 4 MiB of PNG or JPEG data.');
        }
        if (min($x, $y) < 0 || max($x, $y) >= 8192 || min($width, $height) < 1
            || $width > 8192 - $x || $height > 8192 - $y || $width * $height > 1048576) {
            throw new InvalidArgumentException('Invalid crop rectangle or output larger than 1048576 pixels.');
        }
        return Native::request('image_cropper', 'crop', ['image' => base64_encode($bytes)] + compact('x', 'y', 'width', 'height'));
    }
}

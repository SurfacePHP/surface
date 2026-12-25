<?php

declare(strict_types=1);

namespace Surface\Camera;

use Surface\Native;
use Surface\NativeRequest;

final class Camera
{
    /** Request resolving to whether the device has camera hardware. */
    public static function isAvailable(): NativeRequest
    {
        return Native::request('camera', 'isAvailable');
    }

    /** Resolves to an app-private JPEG path or false on cancellation. */
    public static function capture(bool $fullResolution = false): NativeRequest
    {
        return Native::request('camera', 'capture', $fullResolution ? ['fullResolution' => true] : []);
    }
}

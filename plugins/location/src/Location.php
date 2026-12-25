<?php

declare(strict_types=1);

namespace Surface\Location;

use Surface\Native;
use Surface\NativeRequest;

final class Location
{
    /** Android: open location settings if disabled. Does not grant permission. */
    public static function requestEnable(): NativeRequest
    {
        return Native::request('location', 'requestEnable');
    }

    public static function current(): NativeRequest
    {
        return Native::request('location', 'current');
    }
}

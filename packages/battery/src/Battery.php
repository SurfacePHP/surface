<?php

declare(strict_types=1);

namespace Surface\Battery;

use Surface\Native;
use Surface\NativeRequest;

final class Battery
{
    /** Resolves to {percent: int (0–100), charging: bool|null}. */
    public static function status(): NativeRequest
    {
        return Native::request('battery', 'status');
    }
}

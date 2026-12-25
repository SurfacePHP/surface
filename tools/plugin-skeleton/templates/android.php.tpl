<?php

declare(strict_types=1);

namespace @NAMESPACE@\@CLASS@;

use Surface\Native;
use Surface\NativeRequest;

final class @CLASS@
{
    public static function ping(): NativeRequest
    {
        return Native::request('@PLUGIN@', 'ping');
    }
}

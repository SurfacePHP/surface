<?php

declare(strict_types=1);

namespace Surface\Network;

use Surface\Native;
use Surface\NativeRequest;

final class Network
{
    public static function status(): NativeRequest
    {
        return Native::request('network', 'status');
    }
}

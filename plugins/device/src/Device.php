<?php

declare(strict_types=1);

namespace Surface\Device;

use Surface\Native;

final class Device
{
    /** @return array{platform: string, architecture: string, family: string} */
    public static function info(): array
    {
        return Native::call('device', 'info');
    }
}

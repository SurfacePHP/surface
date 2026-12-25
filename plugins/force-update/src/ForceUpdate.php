<?php

declare(strict_types=1);

namespace Surface\ForceUpdate;

use Surface\Native;
use Surface\NativeRequest;

final class ForceUpdate
{
    public static function check(int $minimum): NativeRequest
    {
        if ($minimum < 1) {
            throw new \InvalidArgumentException('Invalid check arguments.');
        }
        return Native::request('force_update', 'check', compact('minimum'));
    }

    public static function openStore(): NativeRequest
    {
        return Native::request('force_update', 'openStore');
    }
}

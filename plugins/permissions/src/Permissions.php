<?php

declare(strict_types=1);

namespace Surface\Permissions;

use Surface\Native;
use Surface\NativeRequest;

final class Permissions
{
    public static function status(string $permission): NativeRequest
    {
        return Native::request('permissions', 'status', compact('permission'));
    }

    public static function request(string $permission): NativeRequest
    {
        return Native::request('permissions', 'request', compact('permission'));
    }
}

<?php

declare(strict_types=1);

namespace Surface\SecureStorage;

use Surface\Native;
use Surface\NativeRequest;

final class SecureStorage
{
    public static function set(string $key, string $value): NativeRequest
    {
        return Native::request('secure_storage', 'set', compact('key', 'value'));
    }

    public static function get(string $key): NativeRequest
    {
        return Native::request('secure_storage', 'get', compact('key'));
    }

    public static function delete(string $key): NativeRequest
    {
        return Native::request('secure_storage', 'delete', compact('key'));
    }
}

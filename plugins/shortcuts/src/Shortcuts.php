<?php

declare(strict_types=1);

namespace Surface\Shortcuts;

use Surface\Native;
use Surface\NativeRequest;

final class Shortcuts
{
    public static function set(string $id, string $label): NativeRequest
    {
        if (trim($id) === '' || trim($label) === '') {
            throw new \InvalidArgumentException('Invalid set arguments.');
        }
        return Native::request('shortcuts', 'set', compact('id', 'label'));
    }

    public static function pin(string $id, string $label): NativeRequest
    {
        if (trim($id) === '' || trim($label) === '') {
            throw new \InvalidArgumentException('Invalid pin arguments.');
        }
        return Native::request('shortcuts', 'pin', compact('id', 'label'));
    }

    public static function remove(string $id): NativeRequest
    {
        if (trim($id) === '') {
            throw new \InvalidArgumentException('Invalid remove arguments.');
        }
        return Native::request('shortcuts', 'remove', compact('id'));
    }

    public static function ids(): NativeRequest
    {
        return Native::request('shortcuts', 'ids');
    }

    public static function take(): NativeRequest
    {
        return Native::request('shortcuts', 'take');
    }
}

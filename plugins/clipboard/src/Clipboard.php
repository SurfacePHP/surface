<?php

declare(strict_types=1);

namespace Surface\Clipboard;

use Surface\Native;
use Surface\NativeRequest;

final class Clipboard
{
    public static function readText(): NativeRequest
    {
        return Native::request('clipboard', 'readText');
    }

    public static function writeText(string $text): NativeRequest
    {
        return Native::request('clipboard', 'writeText', ['text' => $text]);
    }
}

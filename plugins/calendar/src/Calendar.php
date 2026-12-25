<?php

declare(strict_types=1);

namespace Surface\Calendar;

use Surface\Native;
use Surface\NativeRequest;

final class Calendar
{
    public static function add(
        string $title,
        int $start,
        int $end,
        string $location = '',
        string $description = '',
        bool $waitForResult = false,
    ): NativeRequest {
        if (trim($title) === '' || $end <= $start) {
            throw new \InvalidArgumentException('Invalid add arguments.');
        }
        return Native::request('calendar', 'add', compact('title', 'start', 'end', 'location', 'description', 'waitForResult'));
    }

    public static function show(int $timestamp): NativeRequest
    {
        return Native::request('calendar', 'show', compact('timestamp'));
    }
}

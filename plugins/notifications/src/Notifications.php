<?php

declare(strict_types=1);

namespace Surface\Notifications;

use Surface\Native;
use Surface\NativeRequest;

final class Notifications
{
    public static function show(string $title, string $body): NativeRequest
    {
        return Native::request('notifications', 'show', ['title' => $title, 'body' => $body]);
    }
}

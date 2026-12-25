<?php

declare(strict_types=1);

namespace Surface\BackgroundTasks;

use Surface\Native;
use Surface\NativeRequest;

final class BackgroundTasks
{
    public static function schedule(int $id, int $delaySeconds, string $title = '', string $body = ''): NativeRequest
    {
        if ($id < 1 || $id > 2_147_483_647 || $delaySeconds < 0) {
            throw new \InvalidArgumentException('Invalid schedule arguments.');
        }
        return Native::request('background_tasks', 'schedule', compact('id', 'delaySeconds', 'title', 'body'));
    }

    public static function cancel(int $id): NativeRequest
    {
        if ($id < 1 || $id > 2_147_483_647) {
            throw new \InvalidArgumentException('Invalid cancel arguments.');
        }
        return Native::request('background_tasks', 'cancel', compact('id'));
    }

    public static function drain(): NativeRequest
    {
        return Native::request('background_tasks', 'drain');
    }
}

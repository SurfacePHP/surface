<?php

declare(strict_types=1);

namespace Surface\Screenshots;

use Surface\Native;
use Surface\NativeRequest;

final class Screenshots
{
    public static function protect(bool $enabled): NativeRequest
    {
        return Native::request('screenshots', 'protect', compact('enabled'));
    }

    public static function isProtected(): NativeRequest
    {
        return Native::request('screenshots', 'isProtected');
    }

    public static function capture(): NativeRequest
    {
        return Native::request('screenshots', 'capture');
    }

    /** Begin observing recording visibility; resolve to the current boolean state. */
    public static function watchRecording(): NativeRequest
    {
        return Native::request('screenshots', 'watchRecording');
    }

    /** Resolve to the next boolean transition, or null if the queue is empty. */
    public static function nextRecordingChange(): NativeRequest
    {
        return Native::request('screenshots', 'nextRecordingChange');
    }

    public static function stopWatching(): NativeRequest
    {
        return Native::request('screenshots', 'stopWatching');
    }
}

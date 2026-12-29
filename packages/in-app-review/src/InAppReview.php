<?php

declare(strict_types=1);

namespace Surface\InAppReview;

use InvalidArgumentException;
use Surface\Native;
use Surface\NativeRequest;

final class InAppReview
{
    /** Reports the backend, never whether a prompt will actually be shown. */
    public static function backend(): NativeRequest
    {
        return Native::request('in_app_review', 'backend');
    }

    public static function request(): NativeRequest
    {
        return Native::request('in_app_review', 'request');
    }

    /** iOS needs the numeric App Store ID. Android uses the installed application ID. */
    public static function openStore(?string $appleId = null): NativeRequest
    {
        if ($appleId !== null && !preg_match('/^[1-9][0-9]{0,17}$/D', $appleId)) {
            throw new InvalidArgumentException('Expected a numeric App Store ID.');
        }
        return Native::request('in_app_review', 'store', $appleId === null ? [] : compact('appleId'));
    }
}

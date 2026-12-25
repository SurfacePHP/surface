<?php

declare(strict_types=1);

namespace Surface\Biometrics;

use Surface\Native;
use Surface\NativeRequest;

final class Biometrics
{
    /** Request resolving to whether strong biometric authentication is available. */
    public static function isAvailable(): NativeRequest
    {
        return Native::request('biometrics', 'isAvailable');
    }

    /** Request resolving to true after authentication, or false if cancelled. */
    public static function authenticate(string $title = 'Authenticate'): NativeRequest
    {
        if (trim($title) === '' || str_contains($title, "\0")) {
            throw new \InvalidArgumentException('Expected a nonempty biometric prompt title.');
        }
        return Native::request('biometrics', 'authenticate', ['title' => $title]);
    }
}

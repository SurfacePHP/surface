<?php

declare(strict_types=1);

namespace Surface\Sensors;

use InvalidArgumentException;
use Surface\Native;
use Surface\NativeRequest;

final class Sensors
{
    public static function available(): NativeRequest
    {
        return Native::request('sensors', 'available');
    }

    /** One sample in device axes: m/s² including gravity, or rad/s. */
    public static function read(string $sensor, int $timeoutMs = 2000): NativeRequest
    {
        if (!in_array($sensor, ['accelerometer', 'gyroscope'], true) || $timeoutMs < 100 || $timeoutMs > 10000) {
            throw new InvalidArgumentException('Expected accelerometer or gyroscope and 100–10000 ms.');
        }
        return Native::request('sensors', 'read', compact('sensor', 'timeoutMs'));
    }

    public static function cancel(): NativeRequest
    {
        return Native::request('sensors', 'cancel');
    }
}

<?php

declare(strict_types=1);

namespace Surface\Haptics;

use InvalidArgumentException;
use Surface\Native;
use Surface\NativeRequest;

final class Haptics
{
    public static function feedback(): NativeRequest
    {
        return Native::request('haptics', 'feedback');
    }

    public static function vibrate(int $milliseconds = 30, ?int $amplitude = null): NativeRequest
    {
        if ($milliseconds < 1 || $milliseconds > 1000) {
            throw new InvalidArgumentException('milliseconds must be an integer from 1 to 1000');
        }

        if ($amplitude !== null && ($amplitude < 1 || $amplitude > 255)) {
            throw new InvalidArgumentException('amplitude must be an integer from 1 to 255');
        }
        return Native::request('haptics', 'vibrate', $amplitude === null ? compact('milliseconds') : compact('milliseconds', 'amplitude'));
    }

    /** @param non-empty-list<int> $timings Alternating pulses and pauses in milliseconds, ending with a pulse. */
    public static function pattern(array $timings, ?int $amplitude = null): NativeRequest
    {
        if (!array_is_list($timings) || count($timings) > 31 || count($timings) % 2 !== 1) {
            throw new InvalidArgumentException('Expected 1 to 16 pulses separated by pauses.');
        }
        foreach ($timings as $duration) {
            if (!is_int($duration) || $duration < 1 || $duration > 1000) {
                throw new InvalidArgumentException('Expected durations of 1 to 1000 milliseconds.');
            }
        }
        if (array_sum($timings) > 5000) {
            throw new InvalidArgumentException('Vibration pattern exceeds five seconds.');
        }
        if ($amplitude !== null && ($amplitude < 1 || $amplitude > 255)) {
            throw new InvalidArgumentException('Expected an amplitude from 1 to 255.');
        }
        return Native::request(
            'haptics',
            'pattern',
            $amplitude === null ? compact('timings') : compact('timings', 'amplitude'),
        );
    }
}

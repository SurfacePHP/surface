<?php

declare(strict_types=1);

namespace Surface\Geocoding;

use InvalidArgumentException;
use Surface\Native;
use Surface\NativeRequest;

final class Geocoding
{
    public static function available(): NativeRequest
    {
        return Native::request('geocoding', 'available');
    }

    private static function options(?string $locale, int $timeoutMs): array
    {
        if (($locale !== null && !preg_match('/^[a-z]{2,3}(?:-[a-z]{4})?(?:-[a-z]{2}|-[0-9]{3})?$/iD', $locale))
            || $timeoutMs < 500 || $timeoutMs > 30000) {
            throw new InvalidArgumentException('Expected a language tag and 500–30000 ms.');
        }
        return $locale === null ? compact('timeoutMs') : compact('timeoutMs', 'locale');
    }

    public static function search(string $address, ?string $locale = null, int $timeoutMs = 10000): NativeRequest
    {
        if (strlen($address) > 512 || !preg_match('/\S/u', $address) || preg_match('/[\x00-\x1f\x7f]/', $address)) {
            throw new InvalidArgumentException('Expected a nonblank UTF-8 address of up to 512 bytes.');
        }
        return Native::request('geocoding', 'search', compact('address') + self::options($locale, $timeoutMs));
    }

    public static function reverse(float $latitude, float $longitude, ?string $locale = null, int $timeoutMs = 10000): NativeRequest
    {
        if (!is_finite($latitude) || !is_finite($longitude) || abs($latitude) > 90 || abs($longitude) > 180) {
            throw new InvalidArgumentException('Coordinates out of range.');
        }
        return Native::request('geocoding', 'reverse', compact('latitude', 'longitude') + self::options($locale, $timeoutMs));
    }

    public static function cancel(): NativeRequest
    {
        return Native::request('geocoding', 'cancel');
    }
}

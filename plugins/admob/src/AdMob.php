<?php

declare(strict_types=1);

namespace Surface\AdMob;

use InvalidArgumentException;
use Surface\Native;
use Surface\NativeRequest;

final class AdMob
{
    /** Call only after resolving the user's consent choices. */
    public static function initialize(): NativeRequest
    {
        return Native::request('admob', 'initialize');
    }

    /** A null unit selects Google's platform-specific demo ad. */
    public static function banner(?string $unit = null): NativeRequest
    {
        return Native::request('admob', 'banner', self::payload($unit));
    }

    public static function hideBanner(): NativeRequest
    {
        return Native::request('admob', 'hideBanner');
    }

    public static function interstitial(?string $unit = null): NativeRequest
    {
        return Native::request('admob', 'interstitial', self::payload($unit));
    }

    /** Resolves on dismissal with earned, and amount/type only for an earned reward. */
    public static function rewarded(?string $unit = null): NativeRequest
    {
        return Native::request('admob', 'rewarded', self::payload($unit));
    }

    private static function payload(?string $unit): array
    {
        if ($unit === null) {
            return [];
        }
        if (!preg_match('~^ca-app-pub-\d{16}/\d{10}$~D', $unit)) {
            throw new InvalidArgumentException('Expected an AdMob ad unit ID, not an app ID.');
        }
        return ['unit' => $unit];
    }
}

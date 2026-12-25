<?php

declare(strict_types=1);

namespace Surface\Photos;

use Closure;
use InvalidArgumentException;
use Surface\Nsh;

final class Photos
{
    /** Open the system image picker without requesting full library access. */
    public static function pick(
        Closure $then,
        int $limit = 1,
        ?int $maxDimension = null,
        ?float $quality = null,
    ): string {
        if ($limit < 1 || $limit > 2_147_483_647) {
            throw new InvalidArgumentException('Expected a positive selection limit.');
        }
        self::validateImageOptions($maxDimension, $quality);
        return Nsh::call('Picker.pickImages', [compact('limit', 'maxDimension', 'quality')], $then);
    }

    public static function access(Closure $then): string
    {
        return Nsh::call('Photos.access', then: $then);
    }

    public static function requestAccess(Closure $then): string
    {
        return Nsh::call('Photos.requestAccess', then: $then);
    }

    public static function recent(Closure $then, int $limit = 100): string
    {
        if ($limit < 1 || $limit > 4_294_967_295) {
            throw new InvalidArgumentException('Expected a positive 32-bit limit.');
        }
        return Nsh::call('Photos.recent', [$limit], $then);
    }

    public static function thumbnail(string $id, int $maxDimension, Closure $then): string
    {
        self::validateDimension($maxDimension);
        return Nsh::call('Photos.thumbnail', [$id, $maxDimension], $then);
    }

    public static function load(
        string $id,
        Closure $then,
        ?int $maxDimension = null,
        ?float $quality = null,
        bool $picked = false,
    ): string {
        self::validateImageOptions($maxDimension, $quality);
        return Nsh::call(
            $picked ? 'Photos.loadPicked' : 'Photos.load',
            [$id, compact('maxDimension', 'quality')],
            $then,
        );
    }

    private static function validateImageOptions(?int $maxDimension, ?float $quality): void
    {
        if ($maxDimension !== null) {
            self::validateDimension($maxDimension);
        }
        if ($quality !== null && (!is_finite($quality) || $quality < 0 || $quality > 1)) {
            throw new InvalidArgumentException('Quality must be between 0 and 1.');
        }
    }

    private static function validateDimension(int $size): void
    {
        if ($size < 1 || $size > 2_147_483_647) {
            throw new InvalidArgumentException('Expected a positive pixel dimension.');
        }
    }

    public static function presentLimitedPicker(Closure $then): string
    {
        return Nsh::call('Photos.presentLimitedPicker', then: $then);
    }

    public static function nextChange(Closure $then): string
    {
        return Nsh::call('Photos.nextChange', then: $then);
    }

    public static function pickerAvailable(Closure $then): string
    {
        return Nsh::call('Photos.pickerAvailable', then: $then);
    }

    public static function picker(string $id, Closure $onChange, int $limit = 1, string $class = ''): Nsh
    {
        if ($limit < 0 || $limit > 4_294_967_295) {
            throw new InvalidArgumentException('Expected an unsigned 32-bit selection limit.');
        }
        return new Nsh(
            $id,
            'PhotosPicker',
            ['selectionLimit' => $limit],
            class: $class,
            handlers: ['change' => $onChange],
            componentRef: true,
        );
    }
}

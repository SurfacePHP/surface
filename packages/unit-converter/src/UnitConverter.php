<?php

declare(strict_types=1);

namespace Surface\UnitConverter;

use InvalidArgumentException;

final class UnitConverter
{
    private const UNITS = [
        'mm' => ['length', 0.001], 'cm' => ['length', 0.01], 'm' => ['length', 1],
        'km' => ['length', 1000], 'in' => ['length', 0.0254], 'ft' => ['length', 0.3048],
        'mi' => ['length', 1609.344], 'g' => ['mass', 0.001], 'kg' => ['mass', 1],
        'lb' => ['mass', 0.45359237], 'oz' => ['mass', 0.028349523125],
        'ml' => ['volume', 0.001], 'l' => ['volume', 1], 'gal-US' => ['volume', 3.785411784],
        'C' => ['temperature', 1, 0], 'F' => ['temperature', 5 / 9, 32], 'K' => ['temperature', 1, 273.15],
        'm/s' => ['speed', 1], 'km/h' => ['speed', 1 / 3.6], 'mph' => ['speed', 0.44704],
    ];

    public static function compatible(string $unit): array
    {
        $kind = self::UNITS[$unit][0] ?? throw new InvalidArgumentException('Unknown unit');
        return array_keys(array_filter(self::UNITS, static fn($u) => $u[0] === $kind));
    }

    public static function convert(float $value, string $from, string $to): float
    {
        if (!is_finite($value) || !in_array($to, self::compatible($from), true)) {
            throw new InvalidArgumentException('Invalid value or incompatible dimensions');
        }
        $a = self::UNITS[$from];
        $b = self::UNITS[$to];
        $result = ($value - ($a[2] ?? 0)) * ($a[1] / $b[1]) + ($b[2] ?? 0);
        return is_finite($result) ? $result : throw new InvalidArgumentException('Conversion overflow');
    }
}

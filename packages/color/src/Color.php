<?php

declare(strict_types=1);

namespace Surface\Color;

use InvalidArgumentException;

final class Color
{
    private static function rgb(string $hex): array
    {
        if (!preg_match('/^#([a-f0-9]{3}|[a-f0-9]{6})$/iD', $hex, $match)) {
            throw new InvalidArgumentException('Use #RGB or #RRGGBB');
        }
        $s = $match[1];
        return array_map(static fn($v) => hexdec(strlen($v) === 1 ? $v . $v : $v), str_split($s, intdiv(strlen($s), 3)));
    }

    public static function mix(string $a, string $b, float $ratio = 0.5): string
    {
        if (!is_finite($ratio) || $ratio < 0 || $ratio > 1) {
            throw new InvalidArgumentException('Ratio must be in [0, 1]');
        }
        $channels = array_map(static fn($x, $y) => (int) round($x + ($y - $x) * $ratio), self::rgb($a), self::rgb($b));
        return sprintf('#%02x%02x%02x', ...$channels);
    }

    private static function luminance(string $hex): float
    {
        [$r, $g, $b] = array_map(static function ($value) {
            $c = $value / 255;
            return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, self::rgb($hex));
        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    public static function contrast(string $a, string $b): float
    {
        $x = self::luminance($a);
        $y = self::luminance($b);
        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    public static function foreground(string $background): string
    {
        return self::contrast($background, '#fff') > self::contrast($background, '#000') ? '#ffffff' : '#000000';
    }
}

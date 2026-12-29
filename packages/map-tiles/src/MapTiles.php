<?php

declare(strict_types=1);

namespace Surface\MapTiles;

use InvalidArgumentException;

final class MapTiles
{
    private static function scale(int $zoom): int
    {
        if ($zoom < 0 || $zoom > 30) {
            throw new InvalidArgumentException('Zoom must be 0..30');
        }
        return 1 << $zoom;
    }

    /** Web Mercator XYZ. Poles and the eastern boundary clamp to the last valid tile. */
    public static function tile(float $latitude, float $longitude, int $zoom): array
    {
        $n = self::scale($zoom);
        if (!is_finite($latitude) || !is_finite($longitude) || abs($latitude) > 90 || abs($longitude) > 180) {
            throw new InvalidArgumentException('Invalid coordinates');
        }
        $lat = deg2rad(max(-85.05112878, min(85.05112878, $latitude)));
        $x = (int) floor(($longitude + 180) / 360 * $n);
        $y = (int) floor((1 - asinh(tan($lat)) / M_PI) / 2 * $n);
        return [min($n - 1, $x), max(0, min($n - 1, $y))];
    }

    /** [west, south, east, north] in degrees. */
    public static function bounds(int $x, int $y, int $zoom): array
    {
        $n = self::scale($zoom);
        if ($x < 0 || $y < 0 || $x >= $n || $y >= $n) {
            throw new InvalidArgumentException('Tile outside world');
        }
        $lat = static fn(int $row) => rad2deg(atan(sinh(M_PI * (1 - 2 * $row / $n))));
        return [$x / $n * 360 - 180, $lat($y + 1), ($x + 1) / $n * 360 - 180, $lat($y)];
    }
}

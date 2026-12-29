<?php

declare(strict_types=1);

namespace Surface\Geo;

use InvalidArgumentException;
use LengthException;

final class Geo
{
    private const int MAX_POINTS = 100000;

    private static function check(array $point): void
    {
        if (!array_is_list($point) || count($point) !== 2) {
            throw new InvalidArgumentException('Expected [latitude, longitude].');
        }
        foreach ([90, 180] as $i => $limit) {
            $n = $point[$i];
            if ((!is_int($n) && !is_float($n)) || !is_finite($n) || abs($n) > $limit) {
                throw new InvalidArgumentException('Invalid coordinate.');
            }
        }
    }

    /** Great-circle distance in metres on a mean-radius sphere. */
    public static function distance(array $from, array $to): float
    {
        self::check($from);
        self::check($to);
        $a = sin(deg2rad($to[0] - $from[0]) / 2) ** 2
            + cos(deg2rad($from[0])) * cos(deg2rad($to[0])) * sin(deg2rad($to[1] - $from[1]) / 2) ** 2;
        return 2 * 6371008.8 * asin(sqrt(min(1.0, $a)));
    }

    /** Initial bearing clockwise from north, undefined for coincident or antipodal points. */
    public static function bearing(array $from, array $to): ?float
    {
        self::check($from);
        self::check($to);
        $a = deg2rad($from[0]);
        $b = deg2rad($to[0]);
        $delta = deg2rad($to[1] - $from[1]);
        $y = sin($delta) * cos($b);
        $x = cos($a) * sin($b) - sin($a) * cos($b) * cos($delta);
        return hypot($x, $y) < 1e-14 ? null : fmod(rad2deg(atan2($y, $x)) + 360, 360);
    }

    private static function scale(int $precision): int
    {
        return match ($precision) {
            5 => 100000,
            6 => 1000000,
            default => throw new InvalidArgumentException('Use polyline precision 5 or 6.'),
        };
    }

    public static function encode(iterable $points, int $precision = 5): string
    {
        $scale = self::scale($precision);
        $previous = [0, 0];
        $out = '';
        $count = 0;
        foreach ($points as $point) {
            if (++$count > self::MAX_POINTS) {
                throw new LengthException('Route too long.');
            }
            self::check($point);
            foreach ($point as $axis => $angle) {
                $current = (int) round($angle * $scale);
                $delta = $current - $previous[$axis];
                $previous[$axis] = $current;
                $bits = $delta < 0 ? -2 * $delta - 1 : 2 * $delta;
                while ($bits >= 32) {
                    $out .= chr(95 + ($bits & 31));
                    $bits >>= 5;
                }
                $out .= chr(63 + $bits);
            }
        }
        return $out;
    }

    /** @return list<array{float,float}> */
    public static function decode(string $line, int $precision = 5): array
    {
        $scale = self::scale($precision);
        $previous = [0, 0];
        $points = [];
        $i = 0;
        while ($i < strlen($line)) {
            if (count($points) === self::MAX_POINTS) {
                throw new LengthException('Route too long.');
            }
            $point = [];
            for ($axis = 0; $axis < 2; ++$axis) {
                $bits = $shift = 0;
                do {
                    if (!isset($line[$i]) || $shift >= 30) {
                        throw new InvalidArgumentException('Truncated or oversized polyline.');
                    }
                    $part = ord($line[$i++]) - 63;
                    if ($part < 0 || $part > 63 || ($shift > 0 && $part === 0)) {
                        throw new InvalidArgumentException('Invalid polyline encoding.');
                    }
                    $bits |= ($part & 31) << $shift;
                    $shift += 5;
                } while ($part >= 32);
                $previous[$axis] += ($bits & 1) ? -(($bits >> 1) + 1) : ($bits >> 1);
                $point[] = (float) $previous[$axis] / $scale;
            }
            self::check($point);
            $points[] = $point;
        }
        return $points;
    }
}

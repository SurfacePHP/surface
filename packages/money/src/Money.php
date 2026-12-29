<?php

declare(strict_types=1);

namespace Surface\Money;

use InvalidArgumentException;

final class Money
{
    /** Convert a decimal string to minor units without float rounding. */
    public static function parse(string $amount, int $scale = 2): int
    {
        if ($scale < 0 || $scale > 9 || !preg_match('/^(-?)([0-9]+)(?:\.([0-9]+))?$/D', $amount, $m)
            || strlen($m[3] ?? '') > $scale) {
            throw new InvalidArgumentException('Invalid decimal or excess precision');
        }
        $digits = ltrim($m[2] . str_pad($m[3] ?? '', $scale, '0'), '0');
        $value = $digits === '' ? '0' : $m[1] . $digits;
        if ((string) (int) $value !== $value) {
            throw new InvalidArgumentException('Amount exceeds integer range');
        }
        return (int) $value;
    }

    public static function format(int $minor, int $scale = 2): string
    {
        if ($scale < 0 || $scale > 9) {
            throw new InvalidArgumentException('Scale must be 0 to 9');
        }
        $digits = str_pad(ltrim((string) $minor, '-'), $scale + 1, '0', STR_PAD_LEFT);
        return ($minor < 0 ? '-' : '') . ($scale ? substr($digits, 0, -$scale) . '.' . substr($digits, -$scale) : $digits);
    }

    /** First recipients get the remainder, including for refunds. */
    public static function split(int $minor, int $parts): array
    {
        if ($parts < 1 || $parts > 100000) {
            throw new InvalidArgumentException('Invalid recipient count');
        }
        $shares = array_fill(0, $parts, intdiv($minor, $parts));
        for ($i = 0; $i < abs($minor % $parts); ++$i) {
            $shares[$i] += $minor <=> 0;
        }
        return $shares;
    }
}

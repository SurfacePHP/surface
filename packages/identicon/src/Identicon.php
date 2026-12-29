<?php

declare(strict_types=1);

namespace Surface\Identicon;

use InvalidArgumentException;

final class Identicon
{
    /** Bilaterally symmetric 5x5 avatar with a filled center. */
    public static function pixels(string $seed): array
    {
        if ($seed === '') {
            throw new InvalidArgumentException('An avatar needs a seed');
        }
        $hash = hash('sha256', $seed, true);
        $rows = [];
        for ($i = 0; $i < 5; ++$i) {
            $n = ord($hash[$i]);
            $rows[] = [$n & 1, ($n >> 1) & 1, $i === 2 ? 1 : ($n >> 2) & 1, ($n >> 1) & 1, $n & 1];
        }
        return $rows;
    }

    public static function svg(string $seed, int $size = 96): string
    {
        if ($size < 1 || $size > 4096) {
            throw new InvalidArgumentException('Invalid avatar size');
        }
        $path = '';
        foreach (self::pixels($seed) as $y => $row) {
            foreach ($row as $x => $on) {
                if ($on) {
                    $path .= "M$x $y" . 'h1v1h-1z';
                }
            }
        }
        $color = bin2hex(substr(hash('sha256', $seed, true), 5, 3) & "\x7f\x7f\x7f");
        return "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"$size\" height=\"$size\" viewBox=\"-1 -1 7 7\">"
            . "<path fill=\"#$color\" d=\"$path\"/></svg>";
    }
}

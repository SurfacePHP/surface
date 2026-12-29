<?php

declare(strict_types=1);

namespace Surface\TextDiff;

use LengthException;

final class TextDiff
{
    /** Minimal line insertions and deletions. Preserve original line endings. */
    public static function lines(string $before, string $after): array
    {
        $split = static fn($text) => preg_split('/(?<=\n)/', $text, 10002, PREG_SPLIT_NO_EMPTY);
        $a = $split($before);
        $b = $split($after);
        $n = count($a);
        $m = count($b);
        if ($n > 10000 || $m > 10000 || $n * $m > 500000) {
            throw new LengthException('Diff too large');
        }
        $next = array_fill(0, $m + 1, 0);
        $moves = [];
        for ($i = $n - 1; $i >= 0; --$i) {
            $row = $next;
            $moves[$i] = str_repeat('=', $m);
            for ($j = $m - 1; $j >= 0; --$j) {
                if ($a[$i] === $b[$j]) {
                    $row[$j] = $next[$j + 1] + 1;
                } elseif ($next[$j] >= $row[$j + 1]) {
                    $moves[$i][$j] = '-';
                } else {
                    $moves[$i][$j] = '+';
                    $row[$j] = $row[$j + 1];
                }
            }
            $next = $row;
        }
        $out = [];
        $i = $j = 0;
        while ($i < $n || $j < $m) {
            $op = $i === $n ? '+' : ($j === $m ? '-' : $moves[$i][$j]);
            $out[] = [$op, $op === '+' ? $b[$j] : $a[$i]];
            $i += (int) ($op !== '+');
            $j += (int) ($op !== '-');
        }
        return $out;
    }
}

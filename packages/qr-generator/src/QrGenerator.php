<?php

declare(strict_types=1);

namespace Surface\QrGenerator;

use InvalidArgumentException;
use LogicException;

final class QrGenerator
{
    /** @return list<list<bool>> Rows from the top, true for dark modules, without quiet zone. */
    public static function matrix(string $data, string $level = 'M', bool $binary = false): array
    {
        [$version, $bits] = Codewords::encode($data, $level, $binary);
        $template = self::patterns($version);
        $best = [];
        $minimum = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $grid = $template;
            self::format($grid, $level, $mask);
            self::place($grid, $bits, $mask);
            $score = self::penalty($grid);
            if ($score < $minimum) {
                $minimum = $score;
                $best = $grid;
            }
        }
        return $best;
    }

    public static function svg(string $data, string $level = 'M', int $scale = 8, bool $binary = false): string
    {
        if ($scale < 1 || $scale > 64) {
            throw new InvalidArgumentException('Expected 1 to 64 pixels per module.');
        }
        $grid = self::matrix($data, $level, $binary);
        $size = count($grid) + 8;
        $pixels = $size * $scale;
        $path = '';
        foreach ($grid as $y => $row) {
            // One closed rectangle per horizontal run, inset by four white modules.
            $row[] = false;
            $length = 0;
            foreach ($row as $x => $dark) {
                if ($dark) {
                    $length++;
                } elseif ($length > 0) {
                    $path .= sprintf('M%d %dh%dv1h-%dz', $x - $length + 4, $y + 4, $length, $length);
                    $length = 0;
                }
            }
        }
        return '<svg xmlns="http://www.w3.org/2000/svg" shape-rendering="crispEdges"'
            . " width=\"$pixels\" height=\"$pixels\" viewBox=\"0 0 $size $size\">"
            . '<rect width="100%" height="100%" fill="white"/>'
            . "<path fill=\"black\" d=\"$path\"/></svg>";
    }

    /** @return list<list<bool|null>> Null modules are available for data. */
    private static function patterns(int $version): array
    {
        $size = 17 + 4 * $version;
        $grid = array_fill(0, $size, array_fill(0, $size, null));
        for ($i = 8; $i < $size - 8; $i++) {
            $grid[6][$i] = $grid[$i][6] = $i % 2 === 0;
        }
        $far = $size - 4;
        foreach ([[3, 3], [3, $far], [$far, 3]] as [$x, $y]) {
            self::target($grid, $x, $y, 4);
        }

        // Alignment targets replace timing modules where they overlap.
        if ($version > 1) {
            $count = 2 + intdiv($version, 7);
            $step = $version === 32 ? 26 : 2 * (int) ceil(($size - 13) / (2 * ($count - 1)));
            $last = $size - 7;
            $centers = [6];
            for ($i = $count - 2; $i >= 0; $i--) {
                $centers[] = $last - $i * $step;
            }
            foreach ($centers as $x) {
                foreach ($centers as $y) {
                    if (($x === 6 && ($y === 6 || $y === $last)) || ($x === $last && $y === 6)) {
                        continue;
                    }
                    self::target($grid, $x, $y, 2);
                }
            }
        }
        if ($version >= 7) {
            $word = self::bch($version, 12, 0x1f25);
            for ($i = 0; $i < 18; $i++) {
                $x = $size - 11 + $i % 3;
                $y = intdiv($i, 3);
                $grid[$y][$x] = $grid[$x][$y] = (bool) ($word & (1 << $i));
            }
        }
        return $grid;
    }

    private static function target(array &$grid, int $x, int $y, int $radius): void
    {
        $end = count($grid) - 1;
        for ($r = max(0, $y - $radius); $r <= min($end, $y + $radius); $r++) {
            for ($c = max(0, $x - $radius); $c <= min($end, $x + $radius); $c++) {
                $distance = max(abs($r - $y), abs($c - $x));
                $grid[$r][$c] = $radius === 4 ? ($distance <= 1 || $distance === 3) : $distance !== 1;
            }
        }
    }

    private static function bch(int $value, int $degree, int $polynomial): int
    {
        $word = $value << $degree;
        $remainder = $word;
        for ($i = 17; $i >= $degree; $i--) {
            if ($remainder & (1 << $i)) {
                $remainder ^= $polynomial << ($i - $degree);
            }
        }
        return $word | $remainder;
    }

    private static function format(array &$grid, string $level, int $mask): void
    {
        $code = match ($level) {
            'L' => 1,
            'M' => 0,
            'Q' => 3,
            'H' => 2,
        };
        $word = self::bch(($code << 3) | $mask, 10, 0x537) ^ 0x5412;
        $size = count($grid);
        // First copy goes around the top left finder, skipping both timing lines.
        $positions = [
            [8, 0], [8, 1], [8, 2], [8, 3], [8, 4], [8, 5], [8, 7], [8, 8],
            [7, 8], [5, 8], [4, 8], [3, 8], [2, 8], [1, 8], [0, 8],
        ];
        foreach ($positions as $i => [$x, $y]) {
            $dark = (bool) ($word & (1 << $i));
            $grid[$y][$x] = $dark;
            if ($i < 8) {
                $grid[8][$size - 1 - $i] = $dark;
            } else {
                $grid[$size - 15 + $i][8] = $dark;
            }
        }
        $grid[$size - 8][8] = true;
    }

    private static function place(array &$grid, string $bits, int $mask): void
    {
        $size = count($grid);
        $index = 0;
        $up = true;
        // Alternating two-column stripes start at the bottom right.
        for ($right = $size - 1; $right > 0; $right -= 2) {
            if ($right === 6) {
                $right--; // Skip the vertical timing column.
            }
            for ($i = 0; $i < $size; $i++) {
                $y = $up ? $size - 1 - $i : $i;
                for ($x = $right; $x >= $right - 1; $x--) {
                    if ($grid[$y][$x] !== null) {
                        continue;
                    }
                    $flip = match ($mask) {
                        0 => ($x + $y) % 2 === 0,
                        1 => $y % 2 === 0,
                        2 => $x % 3 === 0,
                        3 => ($x + $y) % 3 === 0,
                        4 => (intdiv($y, 2) + intdiv($x, 3)) % 2 === 0,
                        5 => ($x * $y) % 6 === 0,
                        6 => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0,
                        7 => (($x + $y) % 2 + ($x * $y) % 3) % 2 === 0,
                    };
                    $dark = ($bits[$index] ?? '0') === '1';
                    $grid[$y][$x] = $dark !== $flip;
                    $index++;
                }
            }
            $up = !$up;
        }
        // Up to seven zero remainder bits can follow the last complete codeword.
        if (intdiv($index, 8) * 8 !== strlen($bits)) {
            throw new LogicException('QR layout and codeword capacity disagree.');
        }
    }

    private static function penalty(array $grid): int
    {
        $score = $dark = 0;
        $size = count($grid);
        foreach ($grid as $y => $row) {
            $score += self::linePenalty($row) + self::linePenalty(array_column($grid, $y));
            foreach ($row as $x => $color) {
                $dark += (int) $color;
                if ($x > 0 && $y > 0 && $color === $row[$x - 1]
                    && $color === $grid[$y - 1][$x] && $color === $grid[$y - 1][$x - 1]) {
                    $score += 3;
                }
            }
        }
        $area = $size * $size;
        return $score + 10 * intdiv(abs(20 * $dark - 10 * $area), $area);
    }

    private static function linePenalty(array $line): int
    {
        // Even indices are light runs, odd indices dark runs.
        $runs = [0];
        $index = $score = 0;
        foreach ($line as $dark) {
            if ((int) $dark !== $index % 2) {
                $runs[++$index] = 0;
            }
            $length = ++$runs[$index];
            if ($length >= 5) {
                $score += $length === 5 ? 3 : 1;
            }
        }
        // Include the light border when looking for finder-like 1:1:3:1:1 runs.
        if ($index % 2 === 1) {
            $runs[++$index] = 0;
        }
        $runs[0] += count($line);
        $runs[$index] += count($line);
        for ($i = 1; $i + 5 <= $index; $i += 2) {
            $unit = $runs[$i];
            if ($runs[$i + 1] === $unit && $runs[$i + 2] === 3 * $unit
                && $runs[$i + 3] === $unit && $runs[$i + 4] === $unit) {
                $before = $runs[$i - 1];
                $after = $runs[$i + 5];
                if ($before >= 4 * $unit && $after >= $unit) {
                    $score += 40;
                }
                if ($after >= 4 * $unit && $before >= $unit) {
                    $score += 40;
                }
            }
        }
        return $score;
    }
}

<?php

declare(strict_types=1);

namespace Surface\QrGenerator;

use InvalidArgumentException;
use LengthException;

/** @internal QR Code Model 2 byte segments and Reed–Solomon blocks. */
final class Codewords
{
    // ISO/IEC 18004: total codewords and [number of blocks, parity bytes per block]
    // for each version, in order of increasing error correction level.
    private const array VERSIONS = [
        //     total    L         M         Q         H
        1  => [26,   [1, 7],   [1, 10],  [1, 13],  [1, 17]],
        2  => [44,   [1, 10],  [1, 16],  [1, 22],  [1, 28]],
        3  => [70,   [1, 15],  [1, 26],  [2, 18],  [2, 22]],
        4  => [100,  [1, 20],  [2, 18],  [2, 26],  [4, 16]],
        5  => [134,  [1, 26],  [2, 24],  [4, 18],  [4, 22]],
        6  => [172,  [2, 18],  [4, 16],  [4, 24],  [4, 28]],
        7  => [196,  [2, 20],  [4, 18],  [6, 18],  [5, 26]],
        8  => [242,  [2, 24],  [4, 22],  [6, 22],  [6, 26]],
        9  => [292,  [2, 30],  [5, 22],  [8, 20],  [8, 24]],
        10 => [346,  [4, 18],  [5, 26],  [8, 24],  [8, 28]],
        11 => [404,  [4, 20],  [5, 30],  [8, 28],  [11, 24]],
        12 => [466,  [4, 24],  [8, 22],  [10, 26], [11, 28]],
        13 => [532,  [4, 26],  [9, 22],  [12, 24], [16, 22]],
        14 => [581,  [4, 30],  [9, 24],  [16, 20], [16, 24]],
        15 => [655,  [6, 22],  [10, 24], [12, 30], [18, 24]],
        16 => [733,  [6, 24],  [10, 28], [17, 24], [16, 30]],
        17 => [815,  [6, 28],  [11, 28], [16, 28], [19, 28]],
        18 => [901,  [6, 30],  [13, 26], [18, 28], [21, 28]],
        19 => [991,  [7, 28],  [14, 26], [21, 26], [25, 26]],
        20 => [1085, [8, 28],  [16, 26], [20, 30], [25, 28]],
        21 => [1156, [8, 28],  [17, 26], [23, 28], [25, 30]],
        22 => [1258, [9, 28],  [17, 28], [23, 30], [34, 24]],
        23 => [1364, [9, 30],  [18, 28], [25, 30], [30, 30]],
        24 => [1474, [10, 30], [20, 28], [27, 30], [32, 30]],
        25 => [1588, [12, 26], [21, 28], [29, 30], [35, 30]],
        26 => [1706, [12, 28], [23, 28], [34, 28], [37, 30]],
        27 => [1828, [12, 30], [25, 28], [34, 30], [40, 30]],
        28 => [1921, [13, 30], [26, 28], [35, 30], [42, 30]],
        29 => [2051, [14, 30], [28, 28], [38, 30], [45, 30]],
        30 => [2185, [15, 30], [29, 28], [40, 30], [48, 30]],
        31 => [2323, [16, 30], [31, 28], [43, 30], [51, 30]],
        32 => [2465, [17, 30], [33, 28], [45, 30], [54, 30]],
        33 => [2611, [18, 30], [35, 28], [48, 30], [57, 30]],
        34 => [2761, [19, 30], [37, 28], [51, 30], [60, 30]],
        35 => [2876, [19, 30], [38, 28], [53, 30], [63, 30]],
        36 => [3034, [20, 30], [40, 28], [56, 30], [66, 30]],
        37 => [3196, [21, 30], [43, 28], [59, 30], [70, 30]],
        38 => [3362, [22, 30], [45, 28], [62, 30], [74, 30]],
        39 => [3532, [24, 30], [47, 28], [65, 30], [77, 30]],
        40 => [3706, [25, 30], [49, 28], [68, 30], [81, 30]],
    ];

    /** @return array{int, string} Version and interleaved bits, most significant first. */
    public static function encode(string $data, string $level, bool $binary): array
    {
        $column = match ($level) {
            'L' => 1,
            'M' => 2,
            'Q' => 3,
            'H' => 4,
            default => throw new InvalidArgumentException('Expected QR error correction level L, M, Q or H.'),
        };
        if ($data === '') {
            throw new InvalidArgumentException('Expected a non-empty QR payload.');
        }
        $length = strlen($data);
        if ($length > 2953) {
            throw new LengthException('QR payload exceeds 2953 bytes.');
        }
        if (!$binary && !preg_match('//u', $data)) {
            throw new InvalidArgumentException('Expected UTF-8 text. Use binary mode for arbitrary bytes.');
        }
        $eci = !$binary && preg_match('/[\x80-\xff]/', $data);
        foreach (self::VERSIONS as $version => $spec) {
            [$count, $parity] = $spec[$column];
            $capacity = $spec[0] - $count * $parity;
            // Byte mode: 4 mode bits, 8 or 16 length bits, optional 12-bit ECI.
            $overhead = ($version < 10 ? 2 : 3) + (int) $eci;
            if ($length + $overhead <= $capacity) {
                $words = self::pad($data, $eci, $version, $capacity);
                return [$version, self::interleave($words, $count, $parity)];
            }
        }
        throw new LengthException("QR payload does not fit version 40 at level $level.");
    }

    /** @return list<int> */
    private static function pad(string $data, bool $eci, int $version, int $capacity): array
    {
        // Work in nibbles: 7 + 1A designates UTF-8, 4 starts the byte segment.
        $hex = ($eci ? '71a4' : '4') . sprintf($version < 10 ? '%02x' : '%04x', strlen($data));
        $hex .= bin2hex($data);
        if (strlen($hex) < 2 * $capacity) {
            $hex .= $eci ? '00' : '0'; // Terminator followed by zeroes to a byte boundary.
        }
        $words = array_map('hexdec', str_split($hex, 2));
        for ($i = 0; count($words) < $capacity; $i++) {
            $words[] = $i % 2 === 0 ? 0xec : 0x11;
        }
        return $words;
    }

    /** @param list<int> $words */
    private static function interleave(array $words, int $count, int $parity): string
    {
        // The longer blocks follow the shorter ones and carry one extra data byte.
        $short = intdiv(count($words), $count);
        $split = $count - count($words) % $count;
        $generator = self::generator($parity);
        $blocks = $checks = [];
        $offset = 0;
        for ($i = 0; $i < $count; $i++) {
            $length = $short + (int) ($i >= $split);
            $block = array_slice($words, $offset, $length);
            $blocks[] = $block;
            $checks[] = self::remainder($block, $generator);
            $offset += $length;
        }
        $bits = '';
        foreach ([$blocks, $checks] as $group) {
            $width = count($group[$count - 1]);
            for ($i = 0; $i < $width; $i++) {
                foreach ($group as $block) {
                    if (isset($block[$i])) {
                        $bits .= sprintf('%08b', $block[$i]);
                    }
                }
            }
        }
        return $bits;
    }

    // GF(256) with primitive polynomial x^8 + x^4 + x^3 + x^2 + 1.
    private static function multiply(int $a, int $b): int
    {
        $product = 0;
        while ($b > 0) {
            if ($b & 1) {
                $product ^= $a;
            }
            $b >>= 1;
            $a <<= 1;
            if ($a & 0x100) {
                $a ^= 0x11d;
            }
        }
        return $product;
    }

    /** @return list<int> Coefficients in descending order, including the leading 1. */
    private static function generator(int $degree): array
    {
        $poly = [1];
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            // Multiply by (x + alpha^i), starting with alpha^0 = 1.
            $poly[] = 0;
            for ($j = $i + 1; $j > 0; $j--) {
                $poly[$j] ^= self::multiply($poly[$j - 1], $root);
            }
            $root = self::multiply($root, 2);
        }
        return $poly;
    }

    /**
     * @param list<int> $block
     * @param list<int> $generator
     * @return list<int>
     */
    private static function remainder(array $block, array $generator): array
    {
        $degree = count($generator) - 1;
        $work = array_merge($block, array_fill(0, $degree, 0));
        foreach ($block as $i => $_) {
            $factor = $work[$i];
            for ($j = 1; $j <= $degree; $j++) {
                $work[$i + $j] ^= self::multiply($factor, $generator[$j]);
            }
        }
        return array_slice($work, -$degree);
    }
}

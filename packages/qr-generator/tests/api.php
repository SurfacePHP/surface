<?php

declare(strict_types=1);

use Surface\QrGenerator\QrGenerator;

require dirname(__DIR__) . '/src/Codewords.php';
require dirname(__DIR__) . '/src/QrGenerator.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// Read the finished symbols for two specific layouts using fixed format words.
// Accept any valid mask so the vectors do not depend on penalty tie-breaking.
function readWords(array $grid): array
{
    $n = count($grid);
    $formats = match ($n) {
        21 => [0x77c4, 0x72f3, 0x7daa, 0x789d, 0x662f, 0x6318, 0x6c41, 0x6976], // 1-L
        37 => [0x355f, 0x3068, 0x3f31, 0x3a06, 0x24b4, 0x2183, 0x2eda, 0x2bed], // 5-Q
    };
    $first = $second = 0;
    foreach ([0, 1, 2, 3, 4, 5, 7, 8] as $x) {
        $first = 2 * $first + (int) $grid[8][$x];
    }
    foreach ([7, 5, 4, 3, 2, 1, 0] as $y) {
        $first = 2 * $first + (int) $grid[$y][8];
    }
    foreach (range($n - 1, $n - 7) as $y) {
        $second = 2 * $second + (int) $grid[$y][8];
    }
    foreach (range($n - 8, $n - 1) as $x) {
        $second = 2 * $second + (int) $grid[8][$x];
    }
    $mask = array_search($first, $formats, true);
    check($first === $second && $mask !== false && $grid[$n - 8][8], 'Invalid format or dark module');

    $bits = '';
    $columns = array_diff(range($n - 1, 0), [6]);
    foreach (array_chunk($columns, 2) as $stripe => $pair) {
        $rows = $stripe % 2 ? range(0, $n - 1) : range($n - 1, 0);
        foreach ($rows as $y) {
            foreach ($pair as $x) {
                if ($y === 6 || ($x <= 8 && ($y <= 8 || $y >= $n - 8)) || ($x >= $n - 8 && $y <= 8)
                    || ($n === 37 && abs($x - 30) <= 2 && abs($y - 30) <= 2)) {
                    continue;
                }
                $masked = match ($mask) {
                    0 => $x % 2 === $y % 2,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => ($y % 4 < 2) === ($x % 6 < 3),
                    5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
                    6 => ($x * $y) % 6 < 3,
                    7 => ($x + $y) % 2 === (($x * $y) % 3) % 2,
                };
                $bits .= $grid[$y][$x] === $masked ? '0' : '1';
            }
        }
    }
    if ($n === 37) {
        check(str_ends_with($bits, '0000000'), 'Incorrect remainder bits');
        $bits = substr($bits, 0, -7);
    }
    check(strlen($bits) === ($n === 21 ? 208 : 1072), 'Incorrect codeword count');
    return array_map('bindec', str_split($bits, 8));
}

// Independent parity check: evaluate each received block at every generator root.
function checkParity(array $block, int $degree): void
{
    for ($power = 0; $power < $degree; $power++) {
        $value = 0;
        foreach ($block as $byte) {
            for ($i = 0; $i < $power; $i++) {
                $value = ($value << 1) ^ ($value >= 128 ? 0x11d : 0);
            }
            $value ^= $byte;
        }
        check($value === 0, "Nonzero Reed–Solomon syndrome at root $power");
    }
}

foreach ([
    ['HELLO WORLD', false, '40b48454c4c4f20574f524c440' . str_repeat('ec11', 3)],
    ['é', false, '71a402c3a900' . str_repeat('ec11', 6) . 'ec'],
    ["\x00\xffA", true, '40300ff410' . str_repeat('ec11', 7)],
    [str_repeat('é', 8), false, '71a410' . str_repeat('c3a9', 8)],
] as [$data, $binary, $hex]) {
    $grid = QrGenerator::matrix($data, 'L', $binary);
    check(count($grid) === 21, 'Expected version 1');
    $words = readWords($grid);
    check(bin2hex(pack('C*', ...array_slice($words, 0, 19))) === $hex, 'Wrong version 1-L data');
    checkParity($words, 7);
}

// Version 5-Q: two 15-byte and two 16-byte data blocks, 18 check bytes each.
$data = str_repeat('0123456789', 6);
$words = readWords(QrGenerator::matrix($data, 'Q'));
$bytes = [];
for ($i = 0; $i < 4; $i++) {
    $block = [];
    for ($j = $i; $j < 60; $j += 4) {
        $block[] = $words[$j];
    }
    if ($i >= 2) {
        $block[] = $words[60 + $i - 2];
    }
    array_push($bytes, ...$block);
    for ($j = 62 + $i; $j < 134; $j += 4) {
        $block[] = $words[$j];
    }
    checkParity($block, 18);
}
check(bin2hex(pack('C*', ...$bytes)) === '43c' . bin2hex($data) . '0', 'Wrong version 5-Q interleaving');

$large = QrGenerator::matrix(str_repeat('x', 256), 'L');
check(count($large) === 57, 'Expected version 10');
for ($i = 0; $i < 18; $i++) {
    $x = 46 + $i % 3;
    $y = intdiv($i, 3);
    check($large[$y][$x] === (bool) (0xa4d3 & (1 << $i)) && $large[$x][$y] === $large[$y][$x], 'Version BCH');
}

foreach (['L' => [17, 2953], 'M' => [14, 2331], 'Q' => [11, 1663], 'H' => [7, 1273]] as $level => [$v1, $v40]) {
    foreach ([$v1 => 21, $v1 + 1 => 25, $v40 => 177] as $length => $side) {
        $grid = QrGenerator::matrix(str_repeat('a', $length), $level);
        check(count($grid) === $side, "Wrong size for $length bytes at level $level");
        foreach ($grid as $row) {
            check(count($row) === $side && array_all($row, static fn($cell) => is_bool($cell)), 'Invalid matrix row');
        }
    }
    foreach ([str_repeat('a', $v40 + 1), 'é' . str_repeat('a', $v40 - 2)] as $overflow) {
        try {
            QrGenerator::matrix($overflow, $level);
            throw new RuntimeException("Exceeded $level capacity");
        } catch (LengthException) {
        }
    }
}
foreach ([
    fn() => QrGenerator::matrix(''),
    fn() => QrGenerator::matrix("\xc3\x28"),
    fn() => QrGenerator::matrix('x', 'X'),
    fn() => QrGenerator::svg('x', scale: 0),
    fn() => QrGenerator::svg('x', scale: 65),
] as $invalid) {
    try {
        $invalid();
        throw new RuntimeException('Invalid argument accepted');
    } catch (InvalidArgumentException) {
    }
}

$data = '<tag>&"';
$svg = QrGenerator::svg($data, scale: 3);
check(str_contains($svg, 'width="87" height="87" viewBox="0 0 29 29"'), 'Wrong SVG size');
check(!str_contains($svg, $data) && str_contains($svg, 'fill="white"'), 'Unsafe or transparent SVG');
$raster = array_fill(0, 21, array_fill(0, 21, false));
preg_match_all('/M(\d+) (\d+)h(\d+)v1h-\3z/', $svg, $runs, PREG_SET_ORDER);
foreach ($runs as [, $x, $y, $length]) {
    for ($i = 0; $i < $length; $i++) {
        $raster[$y - 4][$x - 4 + $i] = true;
    }
}
check($raster === QrGenerator::matrix($data), 'SVG and matrix differ');
echo "QR: byte vectors, ECI, parity, interleaving, versions, capacity, errors and SVG passed\n";

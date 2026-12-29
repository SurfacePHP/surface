<?php

declare(strict_types=1);

use Surface\QrGenerator\QrGenerator;

require dirname(__DIR__) . '/src/Codewords.php';
require dirname(__DIR__) . '/src/QrGenerator.php';

// Filter for external decoders: exact bytes on stdin, binary PGM on stdout.
$binary = match ($argv[2] ?? 'text') {
    'text' => false,
    'binary' => true,
    default => throw new InvalidArgumentException('Usage: php pgm.php [L|M|Q|H] [text|binary]'),
};
$grid = QrGenerator::matrix(stream_get_contents(STDIN, 2954), $argv[1] ?? 'M', $binary);
$size = (count($grid) + 8) * 8;
$border = str_repeat("\xff", 32);
$margin = str_repeat("\xff", $size * 32);
echo "P5\n$size $size\n255\n", $margin;
foreach ($grid as $row) {
    $line = $border;
    foreach ($row as $dark) {
        $line .= str_repeat($dark ? "\0" : "\xff", 8);
    }
    echo str_repeat($line . $border, 8);
}
echo $margin;

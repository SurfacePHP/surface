<?php

declare(strict_types=1);

require __DIR__ . '/build-qr.php';

ensure(
    $argc === 2 && str_ends_with($argv[1], '.png') && !file_exists($argv[1]) && !is_link($argv[1]),
    'Supply a new PNG path',
);
$text = 'SurfacePHP-fixture-123';
$work = temporary(sys_get_temp_dir(), 'camera-');
try {
    run(['qrencode', '-s', '12', '-m', '5', '-t', 'PNG', '-o', "$work/qr.png", $text]);
    cameraFrame("$work/qr.png", $argv[1], $text);
    echo "$text ", hash_file('sha256', $argv[1]), "\n";
} finally {
    removeTree($work);
}

<?php

declare(strict_types=1);

require_once __DIR__ . '/process.php';

function cameraFrame(string $file, string $target, string $expected, array $options = []): void
{
    ensure(!file_exists($target) && !is_link($target), 'Choose a new camera image');
    run([
        'magick',
        $file,
        ...$options,
        '-gravity',
        'center',
        '-background',
        'white',
        '-extent',
        '720x720',
        '-gravity',
        'west',
        '-extent',
        '1280x720',
        '-type',
        'TrueColor',
        "PNG24:$target",
    ]);
    ensure(trim(testProcess(['zbarimg', '--quiet', '--raw', $target], 20)[1]) === $expected, 'Wrong camera QR payload');
}

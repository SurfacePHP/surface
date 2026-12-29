<?php

declare(strict_types=1);

require_once __DIR__ . '/../../scripts/build.php';

function iosBuilderSources(): array
{
    $root = realpath(ROOT);
    $files = [];
    foreach ([
        'Cargo.toml', 'Cargo.lock', 'composer.json', 'composer.lock', 'autoload.php', 'LICENSE', 'NSH-LICENSE',
        'nsh-backend/Cargo.toml', 'nsh-backend/Cargo.lock', 'nsh-backend/src/*.rs',
        'runtime/*.rs', 'runtime/*.c', 'runtime/*.m', 'src/*.php', 'examples/counter.php',
        'platform/apple/*.php', 'platform/apple/*.sh', 'platform/apple/smoke.c',
        'platform/apple/plugins/*.php', 'platform/apple/plugins/*.sh',
        'platform/apple/plugins/*.h', 'platform/apple/plugins/*.m',
        'scripts/cli.php', 'scripts/build.php', 'scripts/plugins.php', 'scripts/mobile.php', 'scripts/prepare-nsh.php',
        'scripts/mobile-ca.sh',
        'resources/fonts/*.ttf', 'resources/fonts/*-LICENSE.txt',
    ] as $pattern) {
        $matches = glob("$root/$pattern");
        ensure((bool) $matches, "Missing builder input: $pattern");
        foreach ($matches as $file) {
            $name = substr($file, strlen($root) + 1);
            ensure(is_file($file) && realpath($file) === $file && strlen($name) <= 100
                && preg_match('/^[\w.-]+$/D', basename($file)), "Invalid builder input: $file");
            $files[$name] = $file;
        }
    }
    ksort($files, SORT_STRING);
    return $files;
}

function stageIos(string $output): void
{
    $work = temporary(dirname($output), '.ios-');
    try {
        // Fixed ustar metadata keeps the embedded archive independent of host UID and mtimes.
        $gzip = gzopen("$work/builder", 'wb9');
        try {
            foreach (iosBuilderSources() as $name => $file) {
                $data = file_get_contents($file);
                $mode = str_ends_with($name, '.sh') ? 0755 : 0644;
                $header = pack('a100a8a8a8a12a12a8a1a100a6a2', $name, sprintf('%07o', $mode),
                    '0000000', '0000000', sprintf('%011o', strlen($data)), sprintf('%011o', 946684800),
                    '        ', '0', '', 'ustar', '00');
                $header = str_pad($header, 512, "\0");
                $checksum = sprintf("%06o\0 ", array_sum(unpack('C*', $header)));
                $record = substr_replace($header, $checksum, 148, 8) . $data . str_repeat("\0", (512 - strlen($data) % 512) % 512);
                ensure(gzwrite($gzip, $record) === strlen($record), "Short write: $name");
            }
            ensure(gzwrite($gzip, str_repeat("\0", 1024)) === 1024, 'Incomplete archive');
        } finally {
            gzclose($gzip);
        }
        rename("$work/builder", $output);
    } finally {
        removeTree($work);
    }
}

if (realpath($argv[0]) === __FILE__) {
    ensure($argc === 2, 'Expected destination archive');
    stageIos($argv[1]);
}

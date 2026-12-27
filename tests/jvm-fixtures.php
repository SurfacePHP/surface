<?php

declare(strict_types=1);

require_once __DIR__ . '/process.php';

const ANDROID_JSON_PIN = 'dfb7bae2f404cfe0b72b4d23944698cb716b7665171812a0a4d0f5926c0fac79';

const ZXING_PIN = '8d8064c1636fdaef7189dd9055c7d59950a8940a12f2293956446ec3c109fd82';

const JVM_PLUGINS = [
    'biometrics',
    'ble',
    'calendar',
    'camera',
    'contacts',
    'files',
    'location',
    'nfc',
    'notifications',
    'permissions',
    'qr-scanner',
    'secure-storage',
    'text-to-speech',
];

function javaFixtures(string $path, string $work, string $imports, array $extras = []): array
{
    $source = file_get_contents($path);
    $pieces = preg_split('~^// fixture ([a-zA-Z0-9_.]+)\r?\n~m', $source, flags: PREG_SPLIT_DELIM_CAPTURE);
    ensure(array_shift($pieces) === '' && (count($pieces) % 2) === 0, 'Invalid Java fixture list');
    while ($pieces) {
        $name = array_shift($pieces);
        ensure(!isset($extras[$name]), "Duplicate fixture: $name");
        $extras[$name] = trim(array_shift($pieces));
    }
    $inputs = [];
    foreach ($extras as $name => $body) {
        $package = substr($name, 0, strrpos($name, '.'));
        $file = "$work/" . str_replace('.', '/', $name) . '.java';
        directory(dirname($file));
        file_put_contents($file, "package $package;\n$imports\npublic $body\n");
        $inputs[] = $file;
    }
    sort($inputs);
    return $inputs;
}

function javaTest(array $command, int $timeout, string $cwd): void
{
    [$exit, $out, $err] = testProcess($command, $timeout, $cwd, check: false);
    fwrite(STDOUT, $out);
    fwrite(STDERR, $err);
    ensure($exit === 0, "$command[0] exited $exit");
}

function javaInputs(array $files): void
{
    foreach ($files as $path) {
        ensure(is_file($path) && !is_link($path), "Missing JVM input: $path");
        echo basename($path), ' ', hash_file('sha256', $path), "\n";
    }
}

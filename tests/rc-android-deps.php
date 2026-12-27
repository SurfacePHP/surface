<?php

declare(strict_types=1);

require __DIR__ . '/../scripts/rc-android-deps.php';
require_once __DIR__ . '/jvm-fixtures.php';

function expectDependencyFailure(Closure $test, string $reason): void
{
    try {
        $test();
    } catch (RuntimeException $error) {
        ensure(str_contains($error->getMessage(), $reason), $error->getMessage());
        return;
    }
    throw new RuntimeException("Expected failure: $reason");
}

$work = temporary(sys_get_temp_dir(), 'mirror-');
try {
    $out = "$work/new folder";
    $pins = androidDependencies(false);
    $json = androidDependencies(true);
    ensure(
        str_contains(file_get_contents(__DIR__ . '/../scripts/build-android-sdk.sh'), $pins['core.jar'][0])
        && ZXING_PIN === $pins['core.jar'][0]
        && ANDROID_JSON_PIN === $json['android-json.jar'][0],
        'Pin drift',
    );
    $expected = [];
    foreach ($pins + $json as $name => [$digest, $urls]) {
        ensure((bool) preg_match('/^[0-9a-f]{64}$/D', $digest), 'Wrong digest format');
        foreach ($urls as $url) {
            ensure(
                str_starts_with($url, 'https://')
                && (
                    isset($json[$name])
                        ? str_ends_with($url, 'android-json-0.0.20131108.vaadin1.jar')
                        : str_contains($url, '3.5.3')
                ),
                'Wrong source',
            );
            $attempts = [];
            $one = [$name => [hash('sha256', $name), [$url]]];
            prepareDependencies($out, 'fixture', $one, function ($args) use (&$attempts, $name) {
                $attempts[] = $args;
                file_put_contents($args[count($args) - 2], $name);
            });
            $cmd = $attempts[0];
            ensure(
                count($attempts) === 1
                && array_slice($cmd, 0, 6) === ['curl', '-q', '--proto', '=https', '--proto-redir', '=https']
                && end($cmd) === $url
                && in_array('-fsSL', $cmd, true)
                && in_array('Accept: application/vnd.github.raw+json', $cmd, true) === str_contains(
                    $url,
                    'api.github.com',
                )
                && array_values(array_diff(scandir($out), ['.', '..'])) === [$name],
                'Download policy or unexpected files',
            );
            removeTree($out);
        }
        if (isset($pins[$name])) {
            $pins[$name][0] = hash('sha256', $name);
            array_push($expected, ...array_slice($urls, 0, 2));
        }
    }
    $calls = [];
    $fetch = function ($cmd) use ($pins, &$calls) {
        $url = end($cmd);
        $path = prev($cmd);
        $name = basename($path);
        $calls[] = $url;
        if (file_exists($path)) {
            throw new LogicException('Partial download retained');
        }
        if ($url === $pins[$name][1][0]) {
            file_put_contents($path, 'partial');
            throw new RuntimeException('HTTP 429');
        }
        file_put_contents($path, $name);
    };
    prepareDependencies($out, 'fixture', $pins, $fetch);
    expectDependencyFailure(fn() => prepareDependencies($out, 'fixture', $pins, $fetch), 'fresh dependency');
    ensure($calls === $expected, 'Wrong mirror order');
    foreach (array_keys($pins) as $name) {
        ensure(file_get_contents("$out/$name") === $name, 'Wrong mirror contents');
    }
    removeTree($out);
    foreach (array_keys($pins) as $i => $name) {
        $count = 0;
        $wrong = function ($cmd) use (&$count, $name) {
            ++$count;
            $path = $cmd[count($cmd) - 2];
            file_put_contents($path, basename($path) === $name ? 'wrong' : basename($path));
        };
        expectDependencyFailure(fn() => prepareDependencies($out, 'fixture', $pins, $wrong), 'SHA-256 mismatch');
        ensure(!file_exists($out) && $count === ($i + 1), 'Digest failure must stop failover');
    }
    $count = 0;
    $timeout = function () use (&$count) {
        ++$count;
        throw new RuntimeException('Timeout');
    };
    expectDependencyFailure(fn() => prepareDependencies($out, 'fixture', $pins, $timeout), 'core.jar');
    ensure(
        $count === count($pins['core.jar'][1]) && !array_diff(scandir($work), ['.', '..']),
        'Incomplete cleanup or retry',
    );
    echo "PASS: Android dependency policy, independent JSON, partial download, checksum rejection, exhausted mirrors\n";
} finally {
    removeTree($work);
}

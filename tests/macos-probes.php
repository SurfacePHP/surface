<?php

declare(strict_types=1);

require_once __DIR__ . '/apple-probe-sources.php';

const MAC_PROBES = [
    'biometrics',
    'camera',
    'clipboard',
    'files',
    'haptics',
    'location',
    'network',
    'notifications',
    'permissions',
    'secure-storage',
    'share',
];

function macInputs(string $plugins, string $slug): array
{
    $root = realpath("$plugins/$slug/native");
    $pending = ["$root/macos/plugin.m", "$root/macos/build.sh"];
    $files = [];
    while ($pending) {
        $name = array_pop($pending);
        $current = realpath($name);
        if (!$root || !$current || !str_starts_with($current, "$root/") || !is_file($current)) {
            throw new AppleProbeBlocked("Missing local input: $name");
        }
        if (isset($files[$current])) {
            continue;
        }
        $files[$current] = appleSource($current);
        $text = file_get_contents($current);
        if (basename($current) === 'plugin.m') {
            ensure(
                str_contains($text, '#define PLUGIN_ID "' . str_replace('-', '_', $slug) . '"'),
                "Wrong plugin ID: $slug",
            );
        }
        preg_match_all('/^#(?:include|import) "([^"]+)"/m', $text, $includes);
        foreach ($includes[1] as $include) {
            $pending[] = dirname($current) . "/$include";
        }
    }
    ksort($files);
    return $files;
}

function macExercise(string $plugins, string $work, array &$report, array $args): void
{
    if (PHP_OS_FAMILY !== 'Darwin') {
        throw new AppleProbeBlocked('Native macOS probes require a Mac and Xcode command line tools');
    }
    $env =
        ['SURFACE_MACOS_ARCH' => php_uname('m'), 'TMPDIR' => $work, 'CLANG_MODULE_CACHE_PATH' => "$work/modules"]
        + array_intersect_key(getenv(), array_flip(['PATH', 'HOME', 'LANG', 'DEVELOPER_DIR']));
    $service = 'dev.surfacephp.probe.' . bin2hex(random_bytes(16));
    $binary = "$work/probe";
    $run = function (array &$row, array $cmd, ?string $identity = null) use ($env, $work, $service): string {
        $row['commands'][] = $cmd;
        return trim(testProcess($cmd, 120, $work, ['SURFACE_APP_ID' => $identity ?? $service] + $env)[1]);
    };
    $clang = ['xcrun', '--sdk', 'macosx', 'clang'];
    $report['compiler'] = explode("\n", $run($report, [...$clang, '--version']))[0];
    $run($report, [
        ...$clang,
        '-fobjc-arc',
        '-fblocks',
        '-framework',
        'Foundation',
        '-framework',
        'CoreFoundation',
        __DIR__ . '/macos-probes.m',
        '-o',
        $binary,
    ]);
    $run($report, ['codesign', '--force', '--sign', '-', $binary]);
    $report['probeSha256'] = appleSource($binary);
    foreach ($report['cases'] as $slug => &$row) {
        $name = str_replace('-', '_', $slug);
        $lib = ($args['libraries'] ?? $work) . "/libsurface_plugin_$name.dylib";
        $probe = function (string $stage, ?string $identity = null) use (&$row, $run, $binary, $lib, $name): void {
            $line = $run($row, [$binary, $lib, $name, $stage], $identity);
            ensure(
                (bool) preg_match('/^PASS [1-9]\d* operations, [1-9]\d* handles, [1-9]\d* replies freed$/D', $line),
                "Unexpected probe result: $name",
            );
            $row['observations'][$stage] = $line;
            echo "$name $stage $line\n";
        };
        try {
            if (!isset($args['libraries'])) {
                $run($row, ['bash', "$plugins/$slug/native/macos/build.sh", $lib]);
                $run($row, ['codesign', '--force', '--sign', '-', $lib]);
            }
            ensure(!is_link($lib) && is_file($lib), 'Expected a regular plugin library');
            $run($row, ['codesign', '--verify', '--strict', $lib]);
            $row['librarySha256'] = appleSource($lib);
            $probe('abi');
            if (isset($args['keychain']) && $slug === 'secure-storage') {
                $row['testService'] = "$service.surface.secure-storage";
                try {
                    $probe('create');
                    $probe('isolated', "$service.other");
                    $probe('read');
                } finally {
                    $probe('cleanup');
                }
            }
            ensure(
                $row['sources'] === macInputs($plugins, $slug) && $row['librarySha256'] === appleSource($lib),
                'Changed package or library',
            );
            $row['status'] = 'PASS';
        } catch (Throwable $error) {
            $row['status'] = 'FAIL';
            $row['reason'] = $error->getMessage();
            fwrite(STDERR, "$slug FAIL {$row['reason']}\n");
        }
    }
    unset($row);
    ensure(array_all($report['cases'], fn($row) => $row['status'] === 'PASS'), 'One or more macOS probes failed');
}

if (realpath($argv[0]) === __FILE__) {
    $names = [];
    for ($i = 1; $i < count($argv); ++$i) {
        if ($argv[$i] === '--package') {
            $names[] = $argv[$i + 1];
            array_splice($argv, $i--, 2);
        }
    }
    $names = $names ?: MAC_PROBES;
    $args = options(['report', 'plugins', 'libraries'], ['check-sources', 'keychain']);
    $argv = $_SERVER['argv'];
    ensure(
        isset($args['report'])
        && !isset($args[0])
        && !array_diff($names, MAC_PROBES)
        && array_unique($names) === $names,
        'Specify --report and valid packages',
    );
    if (isset($args['libraries'])) {
        ensure(
            !isset($args['check-sources']) && is_dir($args['libraries']) && !is_link($args['libraries']),
            'Expected runtime library directory',
        );
        $args['libraries'] = realpath($args['libraries']);
    }
    ensure(
        !isset($args['keychain']) || !isset($args['check-sources']) && in_array('secure-storage', $names, true),
        'Invalid keychain mode',
    );
    exit(appleProbe($args, $names, 'runtime/ABI', function ($plugins, $work, &$report) use ($names, $args) {
        foreach ([__FILE__, __DIR__ . '/macos-probes.m', __DIR__ . '/apple-probe-sources.php'] as $file) {
            $report['inputs'][basename($file)] = appleSource($file);
        }
        foreach ($names as $slug) {
            $report['cases'][$slug] = [
                'commands' => [],
                'observations' => [],
                'sources' => macInputs($plugins, $slug),
                'status' => isset($args['check-sources']) ? 'PASS' : 'NOT_RUN',
            ];
        }
        if (!isset($args['check-sources'])) {
            macExercise($plugins, $work, $report, $args);
        }
    }));
}

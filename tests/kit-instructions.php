<?php

declare(strict_types=1);

require_once __DIR__ . '/process.php';
require_once __DIR__ . '/acceptance-process.php';

function shellExamples(string $file): array
{
    preg_match_all('/^```sh\n(.*?)^```/sm', str_replace("\r\n", "\n", file_get_contents($file)), $matches);
    foreach ($matches[1] as $block) {
        testProcess(['sh', '-n', '-c', $block], 10);
    }
    return array_map('rtrim', $matches[1]);
}

function kitExamples(string $guide, string $migration): array
{
    $setup = shellExamples($migration);
    $examples = shellExamples($guide);
    ensure(count($setup) === 2 && count($examples) === 7, 'Unexpected example count');
    [$start, $update] = $setup;
    [$intro, $demo, $quick, $cli, $pairing, $android, $apple] = $examples;
    ensure(
        str_ends_with($intro, 'sh start-studio.sh') && str_ends_with($demo, '"$demo/Application/surface"'),
        'Unexpected interactive examples',
    );
    ensure(
        str_contains($pairing, 'adb -s emulator-')
        && str_contains($pairing, '"$sdk" dev .')
        && str_contains($android, '--platform android'),
        'Expected Android emulator examples',
    );
    ensure(
        explode("\n", $apple) === [
            'reports="$(mktemp -d)"',
            'php checks/macos-probes.php --report "$reports/macos.json"',
            'bash checks/ios-probes.sh --report "$reports/ios.json"',
        ],
        'Expected both portable Apple probes',
    );
    ensure(str_ends_with($cli, '"$work/Export/surface" --check'), 'Missing standalone check');
    return [$start, $update, $demo, $quick, $cli, $apple];
}

function kitInstructions(string $work, string $kit, string $previous, ?string $extra, string $out, bool $full): void
{
    $version = readJson("$kit/versions.json")->sdk;
    $old = preg_split('/\s+/', trim(file_get_contents("$previous/install-linux-x64.txt")))[0];
    $guide = "$kit/START-HERE.md";
    $migration = "$kit/docs/migration-1.0.md";
    $report = [
        'command' => $_SERVER['argv'],
        'runnerSha256' => hash_file('sha256', __FILE__),
        'version' => $version,
        'previous' => $old,
    ];
    foreach ([$guide, $migration, "$kit/SHA256SUMS", "$previous/install-linux-x64.txt"] as $file) {
        $report['sources'][$file] = hash_file('sha256', $file);
    }
    ensure(
        hash_file('sha256', ROOT . '/scripts/local-kit/START-HERE.md') === $report['sources'][$guide]
        && hash_file('sha256', ROOT . '/docs/migration-1.0.md') === $report['sources'][$migration],
        'Guide differs from current source',
    );
    $home = "$work/Home Ω";
    mkdir($home, 0700);
    $env = [
        'HOME' => $home,
        'LANG' => 'C.UTF-8',
        'PATH' => '/usr/bin:/bin',
        'TMPDIR' => $work,
        'COMPOSER_DISABLE_NETWORK' => '1',
        'COMPOSER_HOME' => "$home/composer",
        'XDG_CACHE_HOME' => "$home/cache",
        'XDG_DATA_HOME' => "$home/data",
        'XDG_CONFIG_HOME' => "$home/config",
    ];
    $run = function (string $name, string $script, array $expect, ?string $cwd = null, int $timeout = 210) use (
        &$report,
        &$env,
        $kit,
        $out,
    ) {
        $path = "$out/$name.sh";
        file_put_contents($path, "#!/bin/sh\nset -eu\n$script\n");
        $record = &$report['cases'][$name];
        $record = ['status' => 'FAIL', 'sha256' => hash_file('sha256', $path), 'expected' => $expect];
        $cmd = ['argv' => ['sh', $path], 'cwd' => $cwd ?? $kit, 'log' => "$name.log"];
        $start = hrtime(true);
        try {
            captureAcceptance($cmd, $out, $env, $timeout);
            ensure($cmd['exit'] === 0, "Failed example: $name");
            $text = file_get_contents("$out/$name.log");
            foreach ($expect as $phrase) {
                ensure(str_contains($text, $phrase), "Missing $phrase: $name");
            }
            $record['status'] = 'PASS';
            return $text;
        } finally {
            $record += [
                'seconds' => round((hrtime(true) - $start) / 1e9, 3),
                'exit' => $cmd['exit'] ?? null,
                'logSha256' => $cmd['stdoutSha256'] ?? null,
            ];
            echo "$name {$record['status']} {$record['seconds']}\n";
            writeJson("$out/results.tmp", $report);
            rename("$out/results.tmp", "$out/results.json");
        }
    };
    [$start, $update, $demo, $quick, $cli, $apple] = kitExamples($guide, $migration);
    $portable = str_replace(
        ['reports="$(mktemp -d)"', ' --report '],
        ['reports=' . escapeshellarg($out), ' --check-sources --report '],
        $apple,
    );
    $run('apple-sources', $portable, ['11 plugin source sets verified', '10 plugin source sets verified']);
    foreach (['ios' => 10, 'macos' => 11] as $target => $count) {
        $data = readJson("$out/$target.json");
        ensure(
            $data->level === 'analysis'
            && $data->status === 'PASS'
            && $data->commands === []
            && $data->source->sha256 === hash_file('sha256', "$kit/catalog/catalog.json")
            && count((array) $data->source->packages) === $count,
            "Unexpected Apple source check: $target",
        );
        $report['sources'][$target . 'Inputs'] = hash_file('sha256', "$out/$target.json");
    }
    $run('demo', "$demo --check", ['Updated linux', 'Count: 2']);
    $expected = ["SurfacePHP $version", 'Updated linux', 'Count: 2'];
    ensure(substr_count($run('cli', $cli, $expected), 'Updated linux') >= 2, 'Missing SDK or standalone output');
    $run('restore', $start . "\n" . <<<'SH'
        "$sdk" new "$SURFACE_V1_HOME/App"
        cd "$SURFACE_V1_HOME/App"
        "$sdk" plugin add device clipboard
        cp "$kit/examples/device/app.php" app.php
        copy="$SURFACE_V1_HOME/Copy Ω"
        mkdir "$copy"
        cp composer.json composer.lock app.php "$copy"
        cd "$copy"
        "$sdk" plugin sync
        cmp composer.json ../App/composer.json
        cmp composer.lock ../App/composer.lock
        cmp vendor/surfacephp/device/src/Device.php ../App/vendor/surfacephp/device/src/Device.php
        test -f vendor/surfacephp/clipboard/composer.json
        test -d .surface/local/packages
        "$sdk" check .
        "$sdk" build . "$SURFACE_V1_HOME/Export"
        "$SURFACE_V1_HOME/Export/surface" --check
        SH, $expected);
    $versions = ["SurfacePHP $version", "SurfacePHP $old"];
    $text = $run(
        'rollback',
        str_replace('/path/to/old-release', escapeshellarg($previous), $update),
        [...$versions, 'Count: 2'],
    );
    preg_match_all('/^SurfacePHP \S+$/m', $text, $lines);
    ensure(
        array_slice($lines[0], -2) === $versions && substr_count($text, 'Count: 2') === 3,
        'Upgrade or rollback failed',
    );
    if ($extra) {
        $env['SURFACE_V1_PUBLIC'] = $kit;
        $doc = "$extra/START-HERE.md";
        $report['sources'][$doc] = hash_file('sha256', $doc);
        if (is_file("$extra/with-catalog.sh")) {
            $report['sources']['supplementLauncher'] = hash_file('sha256', "$extra/with-catalog.sh");
            ensure(
                file_get_contents("$extra/install-linux-x64.txt") === file_get_contents("$kit/install-linux-x64.txt"),
                'Wrong SDK pin',
            );
            $run('supplement-mismatch', 'if SURFACE_V1_PUBLIC="$HOME" sh with-catalog.sh studio --install-only; then exit 1; fi
echo "Rejected mismatched kit"', ['Rejected mismatched kit'], $extra);
            if ($full) {
                $run(
                    'supplement-verify',
                    'sh with-catalog.sh verify --package sqlite',
                    ['install PASS', 'composer/sqlite PASS', 'linux/sqlite PASS'],
                    $extra,
                    600,
                );
            }
        }
        $examples = shellExamples($doc);
        ensure(count($examples) === 1, 'Expected one supplemental example');
        $run(
            'supplement',
            $examples[0],
            ['Write verified', 'Retry verified', 'Read verified', 'Cleanup verified'],
            $extra,
        );
    }
    if ($full) {
        foreach (explode("\n", $quick) as $i => $command) {
            $run('verify-' . ($i + 1), $command, ['install PASS', 'Results:'], timeout: 600);
        }
    }
    echo "Documentation, clean sync and real update/rollback passed\n";
}

if (realpath($argv[0]) === __FILE__) {
    [$source, $previous, $out] = array_splice($argv, 1, 3);
    $args = options(['extra'], ['full']);
    $argv = $_SERVER['argv'];
    ensure(
        array_column(json_decode(output(['ip', '-j', 'link']), flags: JSON_THROW_ON_ERROR), 'ifname') === ['lo'],
        'Run through tests/loopback-only.sh',
    );
    umask(0077);
    interruptAcceptance();
    mkdir($out, 0700, true);
    $work = temporary(sys_get_temp_dir(), 'surface-instructions-');
    try {
        copyTree($source, "$work/local", fn($file) => !in_array($file->getFilename(), ['sources', 'linux'], true));
        $extra = null;
        if (isset($args['extra'])) {
            $extra = "$work/Additional";
            copyTree($args['extra'], $extra);
        }
        kitInstructions($work, "$work/local", realpath($previous), $extra, realpath($out), isset($args['full']));
    } finally {
        removeTree($work);
    }
}

<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-support.php';
require_once ROOT . '/scripts/kit/verify.php';

// Synthetic observations exercise the verifier. Only reports from three
// independently identified runner jobs can reach confirmRehearsal().
function observationLine(string $text): string
{
    return "2026-01-01T12:00:00.0000000Z $text\n";
}

function rejectObservation(?Closure $callback = null, string $reason = ''): int
{
    static $count = 0;
    if ($callback !== null) {
        rcRefuse($callback, $reason);
        ++$count;
    }
    return $count;
}

function observationCopy(object $report, Closure $mutate): object
{
    $copy = json_decode(json_encode($report, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
    $mutate($copy);
    return $copy;
}

function checkCollection(string $platform, int $expected): void
{
    $work = workspace('observation-set');
    $paths = rehearsalFiles($platform);
    ensure(count($paths) === $expected, "Wrong file count: $platform");
    foreach ($paths as $path) {
        $folder = str_starts_with($path, 'formats/') ? $work : "$work/rehearsal";
        directory(dirname("$folder/$path"));
        file_put_contents("$folder/$path", $path);
    }
    file_put_contents("$work/rehearsal/private.log", 'Do not upload this file');
    $pin = collectRehearsal($work, $platform);
    $out = "$work/observations";
    $inventory = (object) rcInventory($out, new RcStream());
    $line = observationLine("Rehearsal manifest $platform: $pin");
    confirmManifest($out, $platform, $inventory, $line);
    rejectObservation(fn() => collectRehearsal($work, $platform), 'fresh report');
    rejectObservation(fn() => confirmManifest($out, $platform, $inventory, $line . $line), 'repeated');
    rejectObservation(fn() => confirmManifest($out, $platform, $inventory, str_replace($pin, 'bad', $line)), 'Missing');
    rejectObservation(fn() => confirmManifest($out, $platform, $inventory, "diagnostic $line"), 'Missing');
    foreach (['input.json', 'extra.json', 'manifest.json'] as $name) {
        $wrong = rcChange($inventory, [$name => hash('sha256', 'other')]);
        rejectObservation(fn() => confirmManifest($out, $platform, $wrong, $line), 'inventory');
    }
    $missing = clone $inventory;
    unset($missing->{'input.json'});
    rejectObservation(fn() => confirmManifest($out, $platform, $missing, $line), 'inventory');
    file_put_contents("$out/input.json", 'different');
    rejectObservation(fn() => confirmManifest(
        $out,
        $platform,
        (object) rcInventory($out, new RcStream()),
        $line,
    ), 'inventory');
    $manifest = readJson("$out/manifest.json");
    $manifest->platform = 'different';
    writeJson("$out/manifest.json", $manifest);
    rejectObservation(fn() => confirmManifest(
        $out,
        $platform,
        (object) rcInventory($out, new RcStream()),
        $line,
    ), 'inventory');
    $path = "$work/rehearsal/input.json";
    foreach (['absent', 'empty', 'symlink', 'oversize'] as $change) {
        removeTree($out);
        if (is_link($path) || file_exists($path)) {
            unlink($path);
        }
        if ($change === 'symlink') {
            symlink("$work/rehearsal/private.log", $path);
        } elseif ($change === 'empty' || $change === 'oversize') {
            $stream = fopen($path, 'xb');
            if ($change === 'oversize') {
                // Sparse file; collection must reject it before copying it.
                ensure(ftruncate($stream, KIT_OBSERVATION_LIMIT + 1), 'Cannot create size fixture');
            }
            fclose($stream);
        }
        rejectObservation(fn() => collectRehearsal($work, $platform), 'invalid observation: input.json');
    }
}

function checkLinks(string $platform): void
{
    $linux = $platform === 'linux-x64';
    $archive = hash('sha256', 'test archive');
    $fixture = hash_file('sha256', ROOT . '/scripts/kit/' . ($linux ? 'xdg-app.php' : 'browser-app.php'));
    $meta = (object) [
        'id' => $linux ? 'dev.surfacephp.test.links' : 'dev.surfacephp.test.browser',
        'name' => $linux ? 'Links' : 'Browser',
        'version' => '1.2.3',
        'build' => 42,
        'development' => true,
    ];
    $log = '';
    $changes = [static fn($r) => $r->fixture = $archive];
    if ($linux) {
        $row = (object) [
            'info' => (object) ['value' => $meta, 'name' => 'Links', 'label' => '1.2.3 (42)', 'error' => null],
            'directory' => '/data/dev.surfacephp.test.links',
            'received' => [
                'http://127.0.0.1:18765/check?source=kit',
                'mailto:demo@example.invalid?subject=Demo&body=A%20%26%20B',
                'sms:+12025550123',
                'tel:+12025550123',
            ],
        ];
        $report = (object) ['fixture' => $fixture, 'observations' => [$row, $row]];
        foreach ([1, 2] as $pass) {
            $log .= observationLine("PASS $pass: four GTK deliveries, directory, metadata present");
        }
        $changes[] = static fn($r) => array_pop($r->observations);
        $changes[] = static fn($r) => $r->observations[1]->directory = '/data/other';
        $changes[] = static fn($r) => $r->observations[0]->directory =
            $r->observations[1]->directory = '/data/../other';
        $changes[] = static fn($r) => $r->observations[0]->info->value->build =
            $r->observations[1]->info->value->build = 1;
        $changes[] = static fn($r) => $r->observations[0]->info->error =
            $r->observations[1]->info->error = 'unavailable';
        foreach (array_keys($row->received) as $i) {
            $changes[] = static fn($r) => $r->observations[0]->received[$i] =
                $r->observations[1]->received[$i] = 'wrong';
        }
    } else {
        $report = (object) [
            'fixture' => $fixture,
            'binary' => hash('sha256', 'test executable'),
            'archive' => $archive,
            'os' => $platform,
            'results' => [],
        ];
        foreach ([1, 2] as $pass) {
            $report->results[] = (object) [
                'pass' => $pass,
                'metadata' => $meta,
                'directory' => 'isolated',
                'storage' => $pass === 1 ? 'created' : 'restored and removed',
                'accepted' => true,
                'received' => true,
            ];
            $log .= observationLine("Launch $pass: callbacks=[\"directory\",\"info\",\"web\"] HTTP=1 running=0");
        }
        $log .= observationLine(
            "PASS $platform: two standalone launches, data directory persistence and two observed browser requests",
        );
        $changes[] = static fn($r) => $r->archive = $r->binary;
        $changes[] = static fn($r) => $r->results[0]->accepted = false;
        $changes[] = static fn($r) => $r->results[1]->received = false;
        $changes[] = static fn($r) => $r->results[1]->storage = 'created';
        $changes[] = static fn($r) => $r->results[1]->metadata->build = '42';
        $changes[] = static fn($r) => $r->results[0]->metadata->development = false;
        $changes[] = static fn($r) => $r->results[1]->pass = 1;
    }
    $proof = confirmLinks($platform, $archive, $report, $log);
    ensure($proof['deliveries'] === ($linux ? 8 : 2), 'Wrong delivery count');
    rejectObservation(fn() => confirmLinks($platform, $archive, $report, $log . $log), 'repeated');
    foreach ($changes as $change) {
        $copy = observationCopy($report, $change);
        rejectObservation(fn() => confirmLinks($platform, $archive, $copy, $log));
    }
}

function checkDeployment(string $format): void
{
    $windows = $format === 'msix';
    $id = $windows ? 'dev.probe.' . str_repeat('a', 32) : 'dev.surfacephp.probe.12345678-1234-1234-1234-123456789abc';
    $report = (object) [
        'id' => $id,
        'format' => $format,
        'signing' => $windows ? 'temporary' : 'ad hoc app, unsigned installer',
        'builds' => [],
        'cleanup' => true,
    ];
    $lines = [];
    foreach (['1.2.3', '1.2.4'] as $i => $version) {
        $sha256 = hash('sha256', $version);
        $row = (object) ['version' => $version, 'sha256' => $sha256, 'count' => 2];
        if ($windows) {
            $report->downgrade = 'rejected';
            $row->pid = 451 + $i;
            $row->installed = "{$id}_$version.0_x64__abc123";
            $lines[] = observationLine("Activated {$id}_abc123!App PID $row->pid");
            $lines[] = observationLine("PASS installed MSIX $version.0, Count: 2, SHA-256 $sha256");
        } else {
            $row->receipt = true;
            $lines[] = observationLine("PASS installed PKG $version.42: Count: 2, SHA-256 $sha256");
        }
        $report->builds[] = $row;
    }
    $lines[] = observationLine(
        $windows
            ? 'PASS MSIX: install, upgrade, runtime, downgrade rejection and removal'
            : 'PASS macOS Installer: install, upgrade, runtime and cleanup',
    );
    $log = implode('', $lines);
    if ($windows) {
        $path = workspace('deployment') . '/deployment.json';
        $json = str_replace("\n", "\r\n", testReportJson((array) $report));
        file_put_contents($path, "\xef\xbb\xbf" . $json);
        ensure(kitJson($path) == $report, 'Wrong PowerShell deployment encoding');
        $report = kitJson($path);
    }
    confirmInstaller($report, $format, $log);
    $changes = [
        static fn($r) => $r->cleanup = false,
        static fn($r) => $r->signing = 'other',
        static fn($r) => $r->builds[0]->sha256 = $r->builds[1]->sha256,
        static fn($r) => $r->builds[0]->sha256 = hash('sha256', 'other'),
        static fn($r) => $r->builds[1]->version = '1.2.3',
        static fn($r) => $r->builds[1]->count = 1,
    ];
    if ($windows) {
        $changes[] = static fn($r) => $r->downgrade = 'allowed';
        $changes[] = static fn($r) => $r->builds[0]->pid = 452;
        $changes[] = static fn($r) => $r->builds[0]->installed = $r->builds[1]->installed;
    } else {
        $changes[] = static fn($r) => $r->builds[0]->receipt = false;
    }
    foreach ($changes as $change) {
        $copy = observationCopy($report, $change);
        rejectObservation(fn() => confirmInstaller($copy, $format, $log));
    }
    foreach ($lines as $line) {
        rejectObservation(fn() => confirmInstaller($report, $format, str_replace($line, '', $log)));
        rejectObservation(fn() => confirmInstaller($report, $format, $log . $line));
    }
    rejectObservation(fn() => confirmInstaller($report, $format, implode('', array_reverse($lines))));
}

function checkFormatReceipts(): void
{
    $work = workspace('format-observations');
    directory("$work/formats");
    $runtime = hash('sha256', 'test runtime');
    $log = '';
    foreach (KIT_FORMATS as $format) {
        $path = "$work/formats/$format.json";
        $signer = strtoupper(substr(hash('sha256', $format), 0, 40));
        $row = [
            'format' => $format,
            'sha256' => hash('sha256', $format),
            'signer' => $signer,
            'runtime' => $runtime,
            'extract' => 'PASS',
            'signature' => 'PASS',
            'tamper' => 'PASS',
            'sandbox' => $format === 'flatpak' ? 'PASS' : 'N/A',
        ];
        writeJson($path, $row);
        $log .= observationLine("[GNUPG:] VALIDSIG $signer 2026-01-01");
        $log .= observationLine('[GNUPG:] BADSIG ' . substr($signer, -16) . ' test');
        $log .= observationLine("PASS $format extracted runtime: Count: 2");
        $log .= observationLine(hash_file('sha256', $path) . "  ./$format.json");
    }
    $log .= observationLine('PASS Flatpak sandbox: Count: 2');
    ensure(array_keys(confirmFormats($work, $runtime, $log)) === KIT_FORMATS, 'Missing format');
    foreach (['BADSIG', 'VALIDSIG', 'Flatpak sandbox', './flatpak.json'] as $text) {
        rejectObservation(fn() => confirmFormats($work, $runtime, str_replace($text, 'different', $log)));
    }
    $path = "$work/formats/flatpak.json";
    $original = readJson($path);
    $pin = hash_file('sha256', $path);
    foreach ([
        'sha256' => hash('sha256', 'deb'),
        'runtime' => $pin,
        'signer' => str_repeat('A', 40),
        'extract' => 'FAIL',
        'tamper' => 'FAIL',
        'signature' => 'FAIL',
        'sandbox' => 'N/A',
    ] as $key => $value) {
        writeJson($path, rcChange($original, [$key => $value]));
        $changed = str_replace($pin, hash_file('sha256', $path), $log);
        rejectObservation(fn() => confirmFormats($work, $runtime, $changed));
    }
}

function checkLinuxReports(bool $retained): void
{
    $pins = readJson(ROOT . '/scripts/component-versions.json');
    $work = '/tmp/surface-acceptance-' . str_repeat('a', 24);
    $name = "SurfacePHP-$pins->sdk-linux-x64";
    $dir = "/home/runner/work/_temp/rehearsal/clean/$name";
    $sdk = "$work/Установка SDK";
    $cli = "$sdk/surface";
    $digest = static fn($input) => hash('sha256', $input);
    $kit = (object) [
        'sdk' => $digest('sdk'),
        'archive' => (object) ['name' => "$name.zip"],
        'catalog' => $digest('catalog'),
        'assets' => new stdClass(),
        'executables' => (object) [
            'surface' => $digest('surface'),
            'surface-core.bin' => $digest('binary'),
            'app-launcher.sh' => $digest('launcher'),
        ],
        'deviceFiles' => 9,
        'exampleFiles' => (object) ['device' => 9, 'clipboard' => 10, 'files' => 14],
        'files' => (object) [
            'versions.json' => $digest('pins'),
            'examples/device/app.php' => $digest('demo'),
        ],
    ];
    $selection = new stdClass();
    $projects = (object) ['empty' => []];
    foreach ($retained ? ['clipboard', 'files'] : ['device'] as $slug) {
        $version = $pins->plugins->$slug;
        $kit->files->{"catalog/packages/$slug-$version.zip"} = $digest("$slug.zip");
        $kit->assets->{"linux/libsurface_plugin_$slug.so"} = $digest("$slug.so");
        $selection->$slug = (object) [
            'version' => $version,
            'sha256' => $digest("$slug.zip"),
            'native' => new stdClass(),
        ];
        $projects->$slug = [$slug];
    }
    if ($retained) {
        $projects->combined = ['clipboard', 'files'];
    }
    $case = static function (array $commands, ?string $project = null) use ($cli, $work, $digest): object {
        return (object) [
            'status' => 'PASS',
            'level' => 'runtime',
            'commands' => array_map(static fn($argv) => (object) [
                'argv' => $argv,
                'cwd' => $project && array_slice($argv, 0, 2) === [$cli, 'plugin'] ? $project : $work,
                'exit' => 0,
                'stdoutSha256' => $digest(implode(' ', $argv)),
            ], $commands),
        ];
    };
    $install = $case([
        ['sh', "$dir/install.sh", '--from', $dir],
        [$cli, '--version'],
        [$cli, '--help'],
        ["$sdk/php.bin", '-n', '-v'],
        [$cli, 'plugin', 'list'],
    ]);
    $install->cliSha256 = $kit->executables->surface;
    $install->plugins = 84;
    $install->selected = count((array) $selection);
    $tests = (object) compact('install');
    foreach ($projects as $group => $packages) {
        $project = "$work/case-" . substr($digest($group), 0, 24) . '/Проект Ω';
        $bundle = dirname($project) . '/Standalone bundle';
        $features = ["$sdk/php.bin", '-n', "$sdk/plugins.php", 'features', $project];
        $prepare = [[$cli, 'new', $project]];
        $run = [[$cli, 'check', $project], [$cli, 'build', $project, $bundle], ["$bundle/surface", '--check']];
        if ($packages) {
            $prepare[] = [$cli, 'plugin', 'add', ...$packages];
        }
        $libraries = new stdClass();
        $count = 0;
        foreach ($packages as $slug) {
            $lib = "linux/libsurface_plugin_$slug.so";
            $libraries->$lib = $kit->assets->$lib;
            $count += $kit->exampleFiles->$slug;
            $run[] = [
                '/usr/bin/php8.5',
                '-d',
                'ffi.enable=1',
                "$dir/checks/package-abi.php",
                "$bundle/lib/plugins/libsurface_plugin_$slug.so",
                $slug,
            ];
        }
        $prepared = $case([...$prepare, $features], $project);
        $prepared->packages = $packages;
        $prepared->verifiedFiles = $count;
        $prepared->fixtureSha256 = hash_file('sha256', __DIR__ . '/runtime/package/app.php');
        $prepared->features = [];
        $tests->{"composer/$group"} = $prepared;
        $launched = $case($run);
        $launched->libraries = $libraries;
        $tests->{"linux/$group"} = $launched;
        if ($packages) {
            $tests->{"remove/$group"} = $case([
                [$cli, 'plugin', 'remove', ...$packages],
                $features,
                ["$sdk/php.bin", '-n', "$sdk/plugins.php", 'discover', $project],
            ], $project);
        }
    }
    $report = (object) [
        'schema' => 1,
        'host' => 'Linux example',
        'php' => 'PHP 8.5.12 (cli)',
        'targets' => ['linux'],
        'version' => $pins->sdk,
        'sdkSha256' => $kit->sdk,
        'fixturesSha256' => null,
        'assetHashes' => new stdClass(),
        'androidRuntime' => new stdClass(),
        'catalogs' => [(object) [
            'entries' => 85,
            'sha256' => $kit->catalog,
            'versionsSha256' => $kit->files->{'versions.json'},
            'studioVersion' => $pins->studio,
            'studioBase' => trim(file_get_contents(ROOT . '/scripts/studio-revision')),
        ]],
        'selection' => $selection,
        'projects' => $projects,
        'counts' => (object) ['PASS' => $retained ? 12 : 6],
        'tests' => $tests,
    ];
    foreach ([
        'runner' => 'acceptance.php',
        'processRunner' => 'acceptance-process.php',
        'androidBuild' => 'android-libraries.php',
        'packageAbi' => 'package-abi.php',
        'packageFixture' => 'runtime/package/app.php',
    ] as $key => $source) {
        $kit->files->{"checks/$source"} = $report->{$key . 'Sha256'} = hash_file('sha256', __DIR__ . "/$source");
    }
    if ($retained) {
        $report->command = [
            'checks/acceptance.php',
            $dir,
            '--report',
            '/home/runner/work/_temp/rehearsal/Selected packages',
            '--platform',
            'linux',
            '--package',
            'files',
            '--package',
            'clipboard',
        ];
        confirmLinuxProjects($report, $kit, true);
        foreach ([
            static fn($r) => $r->command[3] = '/tmp/other',
            static fn($r) => $r->command[7] = 'clipboard',
            static fn($r) => $r->selection->files->version = 'dev',
            static fn($r) => $r->selection->clipboard->native = (object) ['extra' => $digest('other')],
            static fn($r) => $r->projects->combined = ['files', 'clipboard'],
            static fn($r) => $r->tests->install->selected = 1,
            static fn($r) => $r->tests->{'composer/combined'}->verifiedFiles = 23,
            static fn($r) => $r->tests->{'composer/clipboard'} = $r->tests->{'composer/empty'},
            static fn($r) => $r->tests->{'linux/files'}->libraries = $r->tests->{'linux/combined'}->libraries,
            static fn($r) => $r->tests->{'linux/combined'}->commands[4] = $r->tests->{'linux/combined'}->commands[3],
            static fn($r) => $r->tests->{'linux/combined'}->level = 'build',
            static fn($r) => $r->tests->{'remove/combined'}->commands[0]->argv[4] = 'clipboard',
            static fn($r) => $r->counts->PASS = 11,
        ] as $change) {
            rejectObservation(fn() => confirmLinuxProjects(observationCopy($report, $change), $kit, true));
        }
        return;
    }
    $lib = 'linux/libsurface_plugin_device.so';
    confirmLinuxProjects($report, $kit, false);
    foreach ([
        static fn($r) => $r->catalogs[0]->versionsSha256 = $digest('other'),
        static fn($r) => $r->selection->device->native = (object) ['extra' => $digest('other')],
        static fn($r) => $r->selection->device->sha256 = $digest('other'),
        static fn($r) => $r->tests->install->commands[1]->cwd = '/tmp',
        static fn($r) => $r->tests->install->commands[0]->argv[3] = "/other/$name",
        static fn($r) => $r->tests->{'composer/device'}->verifiedFiles = 8,
        static fn($r) => $r->tests->{'linux/device'}->commands[3]->argv[3] = '/other/package-abi.php',
        static fn($r) => $r->tests->{'linux/device'}->libraries->$lib = $digest('other'),
        static fn($r) => $r->tests->{'linux/device'}->level = 'build',
        static fn($r) => $r->tests->{'linux/empty'}->commands[2]->exit = 1,
        static fn($r) => $r->tests->{'remove/device'}->commands[0]->argv[2] = 'list',
        static fn($r) => $r->packageAbiSha256 = $digest('different'),
        static fn($r) => $r->php = 'PHP 8.5.0 (cli)',
    ] as $change) {
        rejectObservation(fn() => confirmLinuxProjects(observationCopy($report, $change), $kit, false));
    }

    $out = workspace('studio-observations');
    directory("$out/studio");
    $file = "$out/studio/observations.json";
    $studio = (object) [
        'deb' => $digest('deb'),
        'package' => 'dev.surfacephp.app',
        'version' => '1.0.0',
        'test' => hash_file('sha256', __DIR__ . '/studio-browser.php'),
        'driver' => hash_file('sha256', __DIR__ . '/studio-browser.mjs'),
        'files' => (object) [
            'surface' => $digest('launcher'),
            'surface.bin' => $digest('binary'),
            'app/app.php' => $digest('demo'),
            'lib/plugins/libsurface_plugin_device.so' => $digest('device.so'),
        ],
    ];
    $log =
        observationLine('Studio DEB: verified metadata, files and extracted application')
        . observationLine('Studio stopped; independent ZIP launched and accepted input after removing the project')
        . observationLine('PASS Linux clean kit, Android APK, Studio ZIP and DEB');
    writeJson($file, $studio);
    confirmStudio($out, $kit, $log);
    rejectObservation(fn() => confirmStudio($out, $kit, str_replace('Studio stopped', 'Server running', $log)));
    foreach (array_keys((array) $studio->files) as $key) {
        $copy = observationCopy($studio, static fn($r) => $r->files->$key = $digest('wrong file'));
        writeJson($file, $copy);
        rejectObservation(fn() => confirmStudio($out, $kit, $log));
    }
    foreach (['version', 'package', 'test', 'driver', 'deb'] as $key) {
        writeJson($file, rcChange($studio, [$key => 'wrong']));
        rejectObservation(fn() => confirmStudio($out, $kit, $log));
    }
}

function checkShortcutFrames(): void
{
    $work = workspace('shortcut-observations');
    directory("$work/shortcut");
    $source = hash('sha256', 'example');
    $kit = (object) ['files' => (object) ['examples/nsh-shortcut/app.php' => $source]];
    $colors = [
        'initial' => 0,
        'focused' => 64,
        'recorded' => 128,
        'cleared' => 0,
        'correct' => 128,
        'incorrect' => 255,
    ];
    $chunk = static fn($tag, $bytes) => pack('N', strlen($bytes)) . $tag . $bytes . pack('N', crc32($tag . $bytes));
    foreach ($colors as $name => $color) {
        $line = "\0" . str_repeat(chr($color), 64 * 3);
        $png =
            "\x89PNG\r\n\x1a\n"
            . $chunk('IHDR', pack('NNCCCCC', 64, 32, 8, 2, 0, 0, 0))
            . $chunk('IDAT', gzcompress(str_repeat($line, 32)))
            . $chunk('IEND', '');
        file_put_contents("$work/shortcut/$name.png", $png);
        $hashes[$name] = hash('sha256', str_repeat(chr($color), 40 * 24 * 3));
    }
    $pixels = [
        'crop' => '40x24+12+4',
        'empty' => $hashes['initial'],
        'observed' => $hashes['recorded'],
        'references' => ['correct' => $hashes['correct'], 'incorrect' => $hashes['incorrect']],
    ];
    $events = ['initial' => 'Unassigned', 'recorded' => 'Recorded: ctrl+k', 'cleared' => 'Unassigned'];
    $data = compact('events', 'pixels') + ['status' => 'PASS', 'sha256' => $source];
    $file = "$work/shortcut/events.json";
    writeJson($file, $data);
    $log =
        observationLine("Shortcut RGB: $hashes[recorded], ctrl+k=$hashes[correct], ctri+k=$hashes[incorrect]")
        . observationLine('PASS ShortcutInput: Unassigned, Recorded: ctrl+k, Unassigned');
    ensure(confirmShortcut($work, $kit, $log)->observed === $hashes['recorded'], 'Wrong RGB fixture');
    $report = readJson($file);
    foreach ([
        static fn($r) => $r->events->recorded = 'Recorded: ctri+k',
        static fn($r) => $r->events->cleared = 'Recorded: ctrl+k',
        static fn($r) => $r->pixels->references->incorrect = $r->pixels->observed,
        static fn($r) => $r->pixels->crop = '40x24+12+31',
        static fn($r) => $r->pixels->crop = '41x24+12+4',
        static fn($r) => $r->pixels->empty = $r->pixels->observed,
    ] as $change) {
        writeJson($file, observationCopy($report, $change));
        rejectObservation(fn() => confirmShortcut($work, $kit, $log));
    }
    writeJson($file, $data);
    copy("$work/shortcut/incorrect.png", "$work/shortcut/recorded.png");
    rejectObservation(fn() => confirmShortcut($work, $kit, $log), 'Wrong shortcut pixels: recorded');
}

foreach (['linux-x64' => 18, 'macos-arm64' => 7, 'windows-x64' => 5] as $platform => $count) {
    checkCollection($platform, $count);
    checkLinks($platform);
}
checkDeployment('msix');
checkDeployment('pkg');
checkFormatReceipts();
checkLinuxReports(false);
checkLinuxReports(true);
checkShortcutFrames();
echo
    'PASS rehearsal fixtures: manifests, URI delivery, metadata, Device, Studio, installation, GPG and RGB; rejected ',
    rejectObservation(),
    " altered inputs\n";

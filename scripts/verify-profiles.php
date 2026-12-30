<?php

declare(strict_types=1);

require_once __DIR__ . '/verify-android-components.php';
require_once __DIR__ . '/verify-documents.php';
require_once __DIR__ . '/verify-intents.php';

const PUBLIC_SUITES = [
    'apks' => '',
    'native' => 'native-contracts native-sizing native-reload native-main native-finance native-idle',
    'web' => 'web hybrid web-plugins',
    'frameworks' => 'frameworks',
    'plugins' => 'actions biometrics storage documents portals nsh photos speech push linux-admob linux-haptics linux-nfc linux-permissions',
    'android-native' => 'android-native-build android-native-main',
    'android-plugins' => 'android-plugins-build android-plugins-main android-plugins-features android-plugins-actions android-plugins-scan android-ble',
    'android-web' => 'android-web',
    'android-frameworks' => 'android-frameworks',
    'android-third-party' => 'third-build third-ui third-preview',
];

function secondaryInput(HostedBuild $build, string $key, string $jobName, string $name, string $root): array
{
    $run = $build->run($key);
    $job = $build->job($key, $jobName, ...verifyPlans()[$key][$jobName]);
    $item = $build->upload($key, $job, $name);
    ensure($item->size_in_bytes < (4 << 20), "Oversized input: $name");
    $proof = (object) ['run' => $run->id, 'workflow' => $run->workflow_id,
        'job' => rcFields($job, ['id', 'name', 'run_attempt', 'runner_id', 'labels', 'started_at', 'completed_at']),
        'artifact' => rcFields($item, ['name', 'id', 'digest', 'size_in_bytes'])];
    $log = rcApi("jobs/$job->id/logs", limit: 128 << 20);
    $proof->job->logSha256 = rcVerifyUpload($proof, $log);
    $dir = downloadVerified($proof, "$root/$name");
    return [$proof, $dir, $log];
}

function splitProof(HostedBuild $build, string $root, string $data): array
{
    [$proof, $dir] = secondaryInput($build, 'plugins', 'catalogs', 'public-plugin-catalogs', $root);
    $budget = new RcStream();
    $catalog = readJson("$data/catalog/catalog.json");
    $combined = (array) $catalog->packages;
    $remaining = (array) $proof->files;
    foreach (['catalog' => 35, 'extra' => 50] as $group => $count) {
        $rebuilt = "$root/split/$group";
        run([PHP_BINARY, '-d', 'date.timezone=UTC', 'scripts/package-catalog.php', $rebuilt, '--group',
            ...($group === 'catalog' ? ['mirrors', '--dev-client', 'tools/local-dev-client'] : ['embedded'])], ROOT);
        $digest = $budget->digest("$rebuilt/catalog.json");
        $groups[$group] = [$count, $digest];
        $index = readJson("$dir/$group/catalog.json");
        ensure($index->sdk === $catalog->sdk && $remaining["$group/catalog.json"] === $digest
            && rcInventory($rebuilt, $budget) === rcInventory("$dir/$group", $budget)
            && count((array) $index->packages) === $count, 'Different split catalog');
        unset($remaining["$group/catalog.json"]);
        foreach ($index->packages as $name => $entry) {
            $slug = basename($name);
            $zip = "packages/$slug-$entry->version.zip";
            ensure($combined[$name] == $entry && $remaining["$group/$zip"] === $entry->sha256
                && $budget->digest("$data/catalog/$zip") === $entry->sha256, "Package mismatch: $name");
            unset($combined[$name], $remaining["$group/$zip"]);
        }
    }
    ensure(!$combined && !$remaining, 'Missing, repeated or unlisted packages');
    echo "85 ZIPs match both delivery paths\n";
    return compact('groups', 'proof');
}

function expectedCases(string $suite, array $names): array
{
    $expected = ['install' => 'PASS'];
    if ($suite === 'apks') {
        foreach (['empty', ...$names, 'combined'] as $group) {
            foreach (['composer', 'linux', 'android', 'ios', 'remove'] as $kind) {
                if ($group !== 'empty' || $kind !== 'remove') {
                    $expected["$kind/$group"] = 'PASS';
                }
            }
        }
    } else {
        foreach (explode(' ', PUBLIC_SUITES[$suite]) as $case) {
            $expected["profile/$case"] = str_starts_with($case, 'linux-') ? 'N/A' : 'PASS';
        }
    }
    return $expected;
}

function verifyNativeSession(object $profile, object $session, object $builds, string $runtime): void
{
    $base = '/home/runner/work/surface/surface';
    $cli = $profile->tests->install->commands[1]->argv[0];
    $apps = dirname($cli, 2) . '/android-native';
    $build = $profile->tests->{'profile/android-native-build'};
    $main = $profile->tests->{'profile/android-native-main'};
    $projects = ['adaptive' => 'adaptive', 'counter' => 'app', 'native' => 'nativeapi', 'todo' => 'todo', 'window' => 'window'];
    $cases = ['counter', 'native', 'todo', 'accessibility', 'window', 'adaptive'];
    $php = '/usr/bin/php8.5';
    $wrapper = ['bash', "$base/tests/loopback-only.sh"];
    ensure($build->level === 'build' && $main->level === 'emulator'
        && preg_match('~^/tmp/surface-acceptance-[a-f0-9]{24}/android-native$~D', $apps)
        && $cli === dirname($apps) . '/Установка SDK/surface'
        && array_column($build->commands, 'argv') === [[...$wrapper, $php, "$base/tests/android-apps.php",
            $cli, $apps, ...profileOptions('--app', array_keys($projects))]]
        && array_column($main->commands, 'argv') === [[...$wrapper, 'bash', "$base/tests/run-android-emulator.sh",
            'suite', $php, "$base/tests/android-native-suite.php", $apps, "$base/observations/profiles/profiles/android-native-main",
            ...profileOptions('--case', $cases)]], 'Different Android build or emulator command');
    ensure($session->host === $profile->host && str_starts_with($session->device, 'google/sdk_gphone64_x86_64/emu64xa:15/')
        && $session->providerSha256 === null && array_keys((array) $session->cases) === $cases
        && array_keys((array) $builds) === array_keys($projects), 'Unexpected Android profile');
    $digests = [];
    foreach ($projects as $name => $suffix) {
        $apk = $builds->$name;
        ensure($apk->status === 'PASS' && $apk->id === "dev.surfacephp.$suffix" && $apk->versionName === $profile->version
            && $apk->versionCode === androidVersionCode($profile->version) && $apk->compressedRuntimeSha256 === $runtime
            && rcHash($apk->apkSha256) && !isset($digests[$apk->apkSha256]) && is_int($apk->dexCount) && $apk->dexCount > 0
            && rcExactMap($apk->registry, []) && rcExactMap($apk->packages, []) && $apk->native === [], "Unexpected stock APK: $name");
        $digests[$apk->apkSha256] = true;
    }
    foreach ($session->cases as $name => $row) {
        $project = $name === 'accessibility' ? 'window' : $name;
        $script = match ($name) {
            'window', 'adaptive' => 'adaptive',
            'counter' => 'gui',
            default => $name,
        };
        $apk = "$apps/$project.apk";
        $args = ['--serial', 'emulator-5560', '--port', '5038', '--apk', $apk];
        $args = match ($name) {
            'counter' => [...$args, '--lifecycle'],
            'native' => $args,
            'todo' => [...$args, '--package', 'dev.surfacephp.todo', '--reset-data'],
            'accessibility' => ['emulator-5560', '5038', $apk],
            'window', 'adaptive' => ['5038', 'emulator-5560', $apk, $name],
        };
        rcInstalledCase($row, $builds->$project);
        $key = "android-native-main/$name";
        ensure($row->command === [$php, "$base/tests/android-$script.php", ...$args]
            && $row->testSha256 === hash_file('sha256', ROOT . "/tests/android-$script.php")
            && $row->logSha256 === $main->evidence->{"$key/test.log"}
            && $main->evidence->{"$key/crashes.txt"} === hash('sha256', ''), "Different Android driver or crash: $name");
    }
}

function checkDisplayText(string $file, string $text): void
{
    $text = preg_replace('/\s+/', ' ', $text);
    $expected = match ($file) {
        'window/panes.png' => '/\bDisplay\b/i',
        'adaptive/initial-empty.png' => '/\bcompact Portrait Count: 0\b/i',
        'adaptive/hinge.png' => '/\bhinge\b/i',
        'adaptive/fold.png' => '/\bhalfopened\b/i',
        'adaptive/unfolded.png' => '/\bcompact\b/i',
    };
    ensure(preg_match($expected, $text) && (!in_array($file, ['adaptive/initial-empty.png', 'adaptive/unfolded.png'], true)
        || !preg_match('/\b(fold|hinge|halfopened)\b/i', $text)), "Unexpected Android display: $file");
}

function displayProof(HostedBuild $build, string $root, object $producer, object $profile, string $runtime): array
{
    $name = "display-transitions-{$producer->job->run_attempt}";
    [$proof, $folder] = secondaryInput($build, 'profiles', 'public-kit (android-native)', $name, $root);
    ensure($proof->job == $producer->job, 'Different emulator executions');
    $dir = "$folder/android-native-main";
    $main = $profile->tests->{'profile/android-native-main'};
    $builds = readJson("$folder/android-native-build.json");
    $session = readJson("$dir/results.json");
    verifyNativeSession($profile, $session, $builds, $runtime);
    $files = ['results.json', 'window/cycles.json', 'window/Protect.png', 'window/panes.png',
        'adaptive/initial-empty.png', 'adaptive/hinge.png', 'adaptive/fold.png', 'adaptive/unfolded.png'];
    foreach (['window', 'adaptive'] as $case) {
        $files[] = "$case/start.json";
        $files[] = "$case/test.log";
        $start = readJson("$dir/$case/start.json");
        ensure(is_string($start->pid) && preg_match('/^[1-9][0-9]*$/D', $start->pid)
            && $start->pid === $start->endPid && $start->restored === true
            && $start->start === '', "Wrong $case observation or failed cleanup");
        $pids[$case] = $start->pid;
    }
    $expected = ['android-native-build.json' => $profile->tests->{'profile/android-native-build'}->manifestSha256];
    foreach ($files as $file) {
        $key = "android-native-main/$file";
        $expected[$key] = $main->evidence->$key;
    }
    ensure(rcExactMap($proof->files, $expected) && $pids['window'] !== $pids['adaptive'], 'Wrong emulator files or PIDs');
    foreach ($files as $file) {
        if (str_ends_with($file, '.png')) {
            [$width, $height, $type] = getimagesize("$dir/$file");
            ensure($width === 1080 && $height === 2400 && $type === IMAGETYPE_PNG, 'Unexpected display capture');
            if ($file !== 'window/Protect.png') {
                $ocr = output(['/usr/bin/tesseract', "$dir/$file", 'stdout', '-l', 'eng', '--psm', '11'],
                    env: ['PATH' => '/usr/bin:/bin', 'LANG' => 'C.UTF-8', 'OMP_THREAD_LIMIT' => '1']);
                checkDisplayText($file, $ocr);
            }
        }
    }
    $cycles = readJson("$dir/window/cycles.json");
    checkDisplayCycles($cycles, $pids['window']);
    $apks = array_column((array) $builds, 'apkSha256', 'id');
    return compact('proof', 'cycles', 'pids', 'apks');
}

function checkDisplayCycles(array $cycles, string $pid): void
{
    ensure(array_is_list($cycles) && count($cycles) === 6, 'Missing fold cycles');
    foreach ([0, 0, 250, 1000, 2000, 5000] as $i => $idle) {
        $row = $cycles[$i];
        ensure($row->index === $i && $row->idleMs === $idle && $row->pid === $pid
            && is_array($row->display) && array_is_list($row->display) && count($row->display) === 2
            && is_int($row->display[0]) && $row->display[0] > 550 && $row->display[0] < 1080
            && is_int($row->display[1]) && $row->display[1] > 0 && $row->display[1] < 2400
            && (is_float($row->splitMs) || is_int($row->splitMs)) && $row->splitMs > 0 && $row->splitMs < 25000
            && (is_float($row->singleMs) || is_int($row->singleMs)) && $row->singleMs > 0 && $row->singleMs < 25000,
            "Invalid fold observation: $i");
    }
}

function profileProof(HostedBuild $build, string $root, string $data, object $linux): array
{
    $id = $build->pins->sdk;
    $sdk = $linux->files->{'release/surface-sdk-linux-x64.zip'};
    $pins = (array) readJson(ROOT . '/scripts/component-versions.json')->plugins;
    $stock = stockGoPackages($pins);
    ensure(count($stock) === 33 && count($pins) === 84, 'Different package set');
    $totals = ['PASS' => 0, 'N/A' => 0];
    foreach (PUBLIC_SUITES as $suite => $_) {
        [$proof, $dir, $log] = secondaryInput($build, 'profiles', "public-kit ($suite)", "public-$suite", $root);
        ensure(array_keys((array) $proof->files) === ['input.json', 'profiles/results.json'], 'Different observation files');
        $report = readJson("$dir/profiles/results.json");
        $cli ??= $report->tests->install->cliSha256;
        $input = readJson("$dir/input.json");
        $packages = rcProfileCatalog($report, "$data/catalog");
        $selected = in_array($suite, ['apks', 'android-plugins'], true) ? $stock : $pins;
        $names = array_keys($selected);
        sort($names);
        $expected = expectedCases($suite, $names);
        $platforms = $suite === 'apks' ? ['linux', 'android', 'ios'] : [str_starts_with($suite, 'android-') ? 'android' : 'linux'];
        ensure($report->schema === 1 && $report->version === ($build->source->sdk ?? $build->source->version) && str_starts_with($report->host, 'Linux ')
            && rcHash($sdk) && $report->sdkSha256 === $sdk && $report->targets === $platforms
            && count($report->catalogs) === 1 && $report->catalogs[0]->entries === 85
            && $report->selection == (object) array_intersect_key($packages, $selected)
            && $report->tests->install->selected === count($selected) && $report->tests->install->plugins === 84
            && rcHash($cli) && $report->tests->install->cliSha256 === $cli
            && rcExactMap($input, ['suite' => $suite, 'sha' => $build->source->sha, 'sdk' => $sdk, 'catalog' => $build->pins->catalog,
                'test' => hash_file('sha256', ROOT . '/tests/ci-installed.sh')]), "Different installation: $suite");
        $files = ['runner' => 'acceptance.php', 'processRunner' => 'acceptance-process.php', 'androidBuild' => 'android-libraries.php',
            'packageAbi' => 'package-abi.php', 'packageFixture' => 'runtime/package/app.php'];
        if ($suite === 'apks') {
            $projects = ['empty' => []];
            foreach ($names as $name) {
                $projects[$name] = [$name];
            }
            $projects['combined'] = $names;
            ensure((array) $report->projects === $projects, 'Different project set');
            $stockBuild = rcPublicProjects("$root/linux-sdk/data/release", $report, true);
            ensure(count($stockBuild['apks']) === 35, 'Missing individually verified APKs');
        } elseif ($suite === 'plugins') {
            $documents = documentProof($build, $root, $proof, $report);
        } elseif ($suite === 'android-native') {
            $display = displayProof($build, $root, $proof, $report, $stockBuild['runtime']);
        } elseif ($suite === 'android-plugins') {
            $plots = androidPlotProof($build, $root, $proof, $report, $stockBuild['runtime']);
            $intents = androidIntentProof($build, $root, $proof, $report, $stockBuild['runtime']);
        }
        if ($suite !== 'apks') {
            $files['profileRunner'] = 'acceptance-profiles.php';
            ensure($report->profiles === [preg_replace('/^android-/', '', $suite)], 'Different profile');
        }
        foreach ($files as $key => $path) {
            ensure($report->{$key . 'Sha256'} === hash_file('sha256', ROOT . "/tests/$path"), "Changed test: $path");
        }
        $observed = $markers = [];
        foreach (explode("\n", $log) as $line) {
            if (!preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d+Z (.*)$/D', rtrim($line), $match)) {
                continue;
            }
            $text = trim($match[1]);
            if (preg_match('~^((?:composer|linux|android|ios|remove|profile)/[a-z0-9-]+|install) (PASS|N/A|FAIL|BLOCKED|NOT_RUN)(?: |$)~', $text, $m)) {
                ensure(!isset($observed[$m[1]]), 'Duplicate test line');
                $observed[$m[1]] = $m[2];
            }
            if (preg_match('/^(RC_RUN|artifact-ids|run-id|Results): /', $text)) {
                $markers[] = $text;
            }
        }
        ensure($observed === $expected && $markers === ["RC_RUN: $id", 'artifact-ids: ' . $linux->artifact->id, "run-id: $id",
            'Results: /home/runner/work/surface/surface/observations/profiles/results.json SHA-256: ' . $proof->files->{'profiles/results.json'}]
            && str_contains($log, 'SHA256 digest of downloaded artifact is ' . substr($linux->artifact->digest, 7))
            && array_keys((array) $report->tests) === array_keys($expected)
            && rcExactMap($report->counts, array_count_values($expected)), "Incomplete or stale log: $suite");
        foreach ($expected as $name => $status) {
            $row = $report->tests->$name;
            ensure($row->status === $status, "Wrong result: $name");
            if ($status === 'N/A') {
                ensure($row->commands === [] && $row->reason === 'No supported Linux operation', 'Unsupported exclusion');
            } else {
                rcCheckedCommands($row);
                if (str_starts_with($name, 'profile/')) {
                    foreach ($row->commands as $cmd) {
                        ensure($cmd->exit === 0 && !isset($cmd->expectedError) && $cmd->argv[0] === 'bash'
                            && $cmd->argv[1] === '/home/runner/work/surface/surface/tests/loopback-only.sh', 'Wrong profile command');
                        $prefix = '/home/runner/work/surface/surface/';
                        foreach ($cmd->argv as $arg) {
                            if (str_starts_with($arg, $prefix . 'tests/') && preg_match('/\.(php|sh)$/D', $arg)) {
                                $file = substr($arg, strlen($prefix));
                                ensure(rcPath($file) === $file && $row->inputs->$arg === hash_file('sha256', ROOT . "/$file"),
                                    "Different test input: $file");
                            }
                        }
                    }
                }
            }
            ++$totals[$status];
        }
        $results[$suite] = compact('proof', 'expected');
        echo "Verified $suite: ", json_encode(array_count_values($expected), JSON_THROW_ON_ERROR), "\n";
    }
    ensure($totals === ['PASS' => 216, 'N/A' => 4], 'Unexpected totals');
    echo "Installed SDK: $sdk; 216 PASS, 4 N/A\n";
    return compact('sdk', 'cli', 'totals', 'results', 'stockBuild', 'documents', 'display', 'plots', 'intents');
}

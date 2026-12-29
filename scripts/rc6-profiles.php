<?php

declare(strict_types=1);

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

// The native profile has two artifacts with the same name. Preserve the
// failed first attempt and accept only the successful full second run.
const PROFILE_INPUTS = [
    'apks' => [162825464240, 18186171145, 'fa99db408d42e03b989851d46fa5b9c3190354451df87bea4a63e3847187d63a'],
    'native' => [162825464012, 18186546374, '6021b611186fe81bf70453f1f9007eec858ba479f950f06694eaae2a60d855c0'],
    'web' => [162825464150, 18186515696, '015675ef6c5bdb8d42467045e4e74900b85547e15f662d952ba9f50547883c0c'],
    'frameworks' => [162825463882, 18184773259, '87f03b4f6e7ce14c37aacc1f1db07aff3db0a16634146da38ede7092fb22700f'],
    'plugins' => [162825464139, 18184888580, 'cd9dacfbbfbccb477cf51295ed8fe7d7f383d412e8bf3645abe3fc33f2098919'],
    'android-native' => [162842419662, 18186099701, 'f59226c34ed929bbb1609ddc8f2b3c56223444af2a7c257a54ddad24deef4c0e'],
    'android-plugins' => [162825464216, 18187053161, 'd206d4929cfc77b4d2c6286ce8d0d224cca9e332a24f86d327cd1c038105b5f8'],
    'android-web' => [162825464392, 18185649510, 'c3bb20070ff5f206a896986ec5417e238be74abf0f51351df62c73ac4c0d6330'],
    'android-frameworks' => [162825464202, 18186633218, '874cb906bb518664290bac7d9a2aa41d3b0302e55f12804585510ec5a491b4f8'],
    'android-third-party' => [162825464171, 18185783421, '7059ff21f85d024820dd6db38c4d9d3c1cc80cbdb55cfcb8b1036b48f32abd9b'],
];

function secondaryInput(object $source, int $id, string $jobName, string $name, string $root): array
{
    [$run, $job, $items] = originalJob($source, $id, $jobName, 'ubuntu-24.04');
    $item = rcOne($items, $name);
    $origin = $item->workflow_run;
    ensure($origin->id === $id && $origin->head_sha === $source->sha && $origin->head_branch === $source->branch
        && $origin->head_repository_id === RC_REPO_ID && $origin->repository_id === RC_REPO_ID
        && !$item->expired && $item->size_in_bytes > 0 && $item->size_in_bytes < (4 << 20)
        && preg_match('/^sha256:[a-f0-9]{64}$/D', $item->digest), "Different input: $name");
    $proof = (object) ['run' => $run->id, 'workflow' => $run->workflow_id,
        'job' => rcFields($job, ['id', 'name', 'run_attempt', 'runner_id', 'labels', 'started_at', 'completed_at']),
        'artifact' => rcFields($item, ['name', 'id', 'digest', 'size_in_bytes'])];
    $log = rcApi("jobs/$job->id/logs", limit: 128 << 20);
    $proof->job->logSha256 = rcVerifyUpload($proof, $log);
    $dir = downloadVerified($proof, "$root/$name");
    return [$proof, $dir, $log];
}

function splitProof(object $source, string $root, string $data, int $id = PLUGINS_RUN): array
{
    [$proof, $dir] = secondaryInput($source, $id, 'catalogs', 'public-plugin-catalogs', $root);
    $groups = [
        'catalog' => [35, '6f268f83ad46a18ae5283ff4b7ae0a65238d4b63f6a03967f6419c10cbcc038f'],
        'extra' => [50, 'dccbb92efacdfd92868f2a7fb5e784918d54ca7d520ae35d327077842512aa64'],
    ];
    $budget = new RcStream();
    $combined = (array) readJson("$data/catalog/catalog.json")->packages;
    $remaining = (array) $proof->files;
    foreach ($groups as $group => [$count, $digest]) {
        $index = readJson("$dir/$group/catalog.json");
        ensure($index->sdk === $source->version && $remaining["$group/catalog.json"] === $digest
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

function profileProof(object $source, string $root, string $data): array
{
    $pins = (array) readJson(ROOT . '/scripts/component-versions.json')->plugins;
    $stock = stockGoPackages($pins);
    ensure(count($stock) === 33 && count($pins) === 84, 'Different package set');
    $totals = ['PASS' => 0, 'N/A' => 0];
    foreach (PUBLIC_SUITES as $suite => $_) {
        [$proof, $dir, $log] = secondaryInput($source, PROFILE_RUN, "public-kit ($suite)", "public-$suite", $root);
        [$jobId, $artifactId, $digest] = PROFILE_INPUTS[$suite];
        ensure($proof->job->id === $jobId && $proof->job->run_attempt === ($suite === 'android-native' ? 2 : 1)
            && $proof->artifact->id === $artifactId && $proof->artifact->digest === "sha256:$digest",
            "Changed profile evidence: $suite");
        ensure(array_keys((array) $proof->files) === ['input.json', 'profiles/results.json'], 'Different observation files');
        $report = readJson("$dir/profiles/results.json");
        $sdk ??= $report->sdkSha256;
        $cli ??= $report->tests->install->cliSha256;
        $input = readJson("$dir/input.json");
        $packages = rcProfileCatalog($report, "$data/catalog");
        $selected = in_array($suite, ['apks', 'android-plugins'], true) ? $stock : $pins;
        $names = array_keys($selected);
        sort($names);
        $expected = expectedCases($suite, $names);
        $platforms = $suite === 'apks' ? ['linux', 'android', 'ios'] : [str_starts_with($suite, 'android-') ? 'android' : 'linux'];
        ensure($report->schema === 1 && $report->version === $source->version && str_starts_with($report->host, 'Linux ')
            && rcHash($sdk) && $report->sdkSha256 === $sdk && $report->targets === $platforms
            && count($report->catalogs) === 1 && $report->catalogs[0]->entries === 85
            && $report->selection == (object) array_intersect_key($packages, $selected)
            && $report->tests->install->selected === count($selected) && $report->tests->install->plugins === 84
            && rcHash($cli) && $report->tests->install->cliSha256 === $cli
            && rcExactMap($input, ['suite' => $suite, 'sha' => COMMIT, 'sdk' => $sdk, 'catalog' => GENERATION,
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
        } else {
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
        ensure($observed === $expected && $markers === ['RC_RUN: ' . PRODUCER, 'artifact-ids: 18185907577', 'run-id: ' . PRODUCER,
            'Results: /home/runner/work/surface/surface/observations/profiles/results.json SHA-256: ' . $proof->files->{'profiles/results.json'}]
            && str_contains($log, 'SHA256 digest of downloaded artifact is ' . LINUX_DOWNLOAD)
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
    return compact('sdk', 'cli', 'totals', 'results');
}

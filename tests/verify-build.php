<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-support.php';
require_once __DIR__ . '/android-native-suite.php';
require_once ROOT . '/scripts/verify-build.php';
require_once ROOT . '/scripts/kit/verify.php';
require_once __DIR__ . '/verify-documents.php';
require_once __DIR__ . '/verify-intents.php';

// Match the lazy import in verifySuite(), including its local scope.
(static function (): void {
    require_once ROOT . '/scripts/verify-sources.php';
    $line = '        return is_file("$this->sdk/preview-server.php");';
    ensure(
        studioBuildSource('src/Workspace.php', "$line\r\n") === "$line\n"
        && function_exists('studioCatalogWorker')
        && function_exists('restoreProof'),
        'Source verification cannot load the Studio transformations',
    );
})();

$restore = ['manifest' => str_repeat('a', 64), 'checksums' => str_repeat('b', 64)];
$stamp = '2026-12-30T14:03:09.6877480Z ';
$manifest = "{$stamp}Rebuilt source manifest: $restore[manifest]\n";
$checksums = "{$stamp}Rebuilt source checksums: $restore[checksums]\n";
$log = $manifest . $checksums;
matchSourceRestore($log, $restore);
matchSourceRestore(str_replace("\n", "\r\n", $log), $restore);
foreach ([
    '',
    $manifest,
    $checksums,
    $checksums . $manifest,
    $log . $manifest,
    $log . $checksums,
    str_replace($stamp, '', $log),
    str_replace($restore['manifest'], $restore['checksums'], $log),
    str_replace($restore['checksums'], $restore['manifest'], $log),
] as $invalid) {
    rcRefuse(fn() => matchSourceRestore($invalid, $restore), 'Different source restoration');
}

[$components, $source, $workflow] = rcFixture();
$source->version = $components->sdk;
$runs = (object) [
    'sha' => $source->sha,
    'tree' => $source->tree,
    'catalog' => str_repeat('d', 64),
    'php' => 41,
    'sdk' => 42,
    'go' => 43,
    'plugins' => 44,
    'web' => 45,
    'profiles' => 46,
];
$original = rcChange(rcFixtureJobs($source)['source'], [
    'created_at' => '2026-01-01T11:59:00Z',
    'runner_id' => 17,
    'runner_name' => 'Hosted',
    'head_branch' => $source->branch,
]);
$copy = rcChange($original, [
    'id' => 100,
    'run_attempt' => 2,
    'runner_group_id' => null,
    'created_at' => '2026-01-01T12:02:00Z',
]);
$upload = (object) [
    'id' => 30,
    'name' => 'rc-catalog',
    'size_in_bytes' => 200,
    'digest' => 'sha256:' . str_repeat('f', 64),
    'created_at' => '2026-01-01T12:00:30Z',
    'expired' => false,
    'workflow_run' => (object) [
        'head_sha' => $source->sha,
        'head_branch' => $source->branch,
        'id' => 42,
        'repository_id' => RC_REPO_ID,
        'head_repository_id' => RC_REPO_ID,
    ],
];
$jobs = static fn($job) => (object) ['jobs' => [$job], 'total_count' => 1];
$uploads = static fn(...$items) => (object) ['artifacts' => $items, 'total_count' => count($items)];
$fixtures = [
    'runs/42' => $workflow,
    'runs/42/attempts/1' => rcChange($workflow, ['run_attempt' => 1, 'conclusion' => 'failure']),
    'runs/42/attempts/1/jobs?per_page=100' => $jobs($original),
    'runs/42/jobs?filter=latest&per_page=100' => $jobs($copy),
    'runs/42/artifacts?per_page=100' => $uploads($upload, rcChange($upload, [
        'id' => 31,
        'created_at' => '2026-01-01T12:05:00Z',
    ])),
];
$observer = static fn(array $changes = [], ?object $pins = null) => new HostedBuild(
    $source,
    $pins ?? $runs,
    static fn($path) => ($changes + $fixtures)[$path],
);
$receipt = $observer()->sdkReceipt('rc-catalog');
ensure(
    $receipt->job->id === $original->id && $receipt->job->run_attempt === 1 && $receipt->artifact->id === 30,
    'Lost the original hosted execution',
);
foreach ([
    ['tree' => str_repeat('c', 40)],
    ['sha' => 'HEAD'],
    ['sdk' => 43],
    ['plugins' => '44'],
    ['extra' => 0],
    ['catalog' => 'latest'],
] as $change) {
    rcRefuse(fn() => $observer([], rcChange($runs, $change)));
}
foreach ([
    'runs/42' => rcChange($workflow, ['conclusion' => 'failure']),
    'runs/42/attempts/1' => rcChange($fixtures['runs/42/attempts/1'], ['head_branch' => 'main']),
    'runs/42/attempts/1/jobs?per_page=100' => $jobs(rcChange($original, ['runner_id' => 18])),
    'runs/42/jobs?filter=latest&per_page=100' => $jobs(rcChange($copy, ['steps' => []])),
    'runs/42/artifacts?per_page=100' => $uploads($upload, rcChange($upload, ['id' => 31])),
] as $path => $value) {
    rcRefuse(fn() => $observer([$path => $value])->sdkReceipt('rc-catalog'));
}
foreach ([
    ['expired' => true],
    ['digest' => 'missing'],
    ['workflow_run' => rcChange($upload->workflow_run, ['repository_id' => 1])],
    ['created_at' => '2026-01-01T12:02:01Z'],
] as $change) {
    $items = $uploads(rcChange($upload, $change));
    rcRefuse(fn() => $observer(['runs/42/artifacts?per_page=100' => $items])->sdkReceipt('rc-catalog'));
}
ensure(array_sum(array_map('count', verifyPlans())) === 38, 'Missing verification jobs');
rcRefuse(fn() => $observer()->run('observer'), 'Missing observer');
rcRefuse(fn() => new HostedBuild($source, $runs, static fn() => null, 42), 'separate observer');
foreach ([[null, 48], [47, 47], [47, 42]] as [$id, $trial]) {
    rcRefuse(fn() => new HostedBuild($source, $runs, static fn() => null, $id, $trial), 'separate rehearsal');
}
if (($argv[1] ?? null) === '--integration-fixture') {
    ensure($components->sdk === '1.0.0-rc.6', 'Wrong integration fixture');
    testKitRehearsal('linux-x64', $components, $source, $runs, $workflow, $original, $upload, true);
    echo "PASS: integration rehearsal on the RC.6 compatibility baseline\n";
    exit(0);
}
foreach (array_keys(RC_TARGETS) as $target) {
    testKitRehearsal($target, $components, $source, $runs, $workflow, $original, $upload, false);
}

// The verifier reads component pins from its own checkout. Keep the historical
// integration rehearsal isolated from the candidate and its release metadata.
$fixture = workspace('integration-rehearsal');
$inputs = output(['git', 'ls-files', '-z'], ROOT);
foreach (explode("\0", rtrim($inputs, "\0")) as $path) {
    directory(dirname("$fixture/$path"));
    ensure(!is_link(ROOT . "/$path") && copy(ROOT . "/$path", "$fixture/$path"), "Missing fixture input: $path");
}
writeJson("$fixture/scripts/component-versions.json", rcChange($components, [
    'sdk' => '1.0.0-rc.6',
    'studio' => '1.0.0-rc.6',
]));
run([PHP_BINARY, "$fixture/tests/verify-build.php", '--integration-fixture'], $fixture);

function testKitRehearsal(
    string $target,
    object $components,
    object $source,
    object $runs,
    object $workflow,
    object $original,
    object $upload,
    bool $integration,
): void {
    $work = workspace('kit-rehearsal');
    if ($integration) {
        $source = rcChange($source, [
            'branch' => 'ci/v1-integration',
            'channel' => 'integration',
            'version' => "integration-$source->sha",
            'sdk' => $components->sdk,
            'distributable' => false,
        ]);
        $workflow = rcChange($workflow, ['head_branch' => $source->branch]);
        $original = rcChange($original, ['head_branch' => $source->branch]);
        $upload = rcChange($upload, ['workflow_run' => rcChange($upload->workflow_run, [
            'head_branch' => $source->branch,
        ])]);
    }
    $base = "SurfacePHP-$source->version-$target";
    $catalog = hash('sha256', '{}');
    $pins = rcChange($runs, ['catalog' => $catalog]);
    $version = $components->sdk;
    // The rehearsal only reads bytes. No file from either ZIP is executed.
    rcFixtureZip("$work/stub.zip", ['fixture.txt' => 'fixture']);
    $sdk = hash_file('sha256', "$work/stub.zip");
    $entries = array_map(static fn($file) => ROOT . "/$file", rcKitDocuments($target)) + rcGuideEntries();
    $entries['catalog/catalog.json'] = new RcKitText('{}');
    $entries["surface-sdk-$target.zip"] = "$work/stub.zip";
    $entries['versions.json'] = new RcKitText(testReportJson(
        (array) $components
        + [
            'source' => (array) $source + ['run' => $pins->sdk],
            'channel' => $integration ? 'integration' : ($version === '1.0.0' ? 'stable' : 'prerelease'),
            'target' => '1.0.0',
            'abi' => 1,
            'studioBase' => trim(file_get_contents(ROOT . '/scripts/studio-revision')),
            'catalogSha256' => $catalog,
            'platforms' => [$target => ['sha256' => $sdk, 'url' => "surface-sdk-$target.zip"]],
        ],
    ));
    if ($integration) {
        $entries['INTEGRATION-ONLY.txt'] = new RcKitText(
            "Test build $source->sha. Do not distribute or use for updates.\n",
        );
    }
    $files = rcKitHashes($entries, new RcStream());
    $archive = $integration
        ? integrationKitArchive($work, $source->sha, $target, $entries, $files)
        : rcKitArchive($work, $base, $entries, $files);
    $bundle = ["$base.zip" => file_get_contents("$work/$base.zip"), "$target.sha256" => rcKitSums($files)];
    if ($target === 'linux-x64') {
        $bundle['profiles.json'] = testReportJson([
            'source' => $source,
            'result' => [
                'sdk' => $sdk,
                'totals' => ['PASS' => 216, 'N/A' => 4],
                'results' => array_fill_keys(array_keys(PUBLIC_SUITES), ['proof' => ['run' => $pins->profiles]]),
            ],
        ]);
    }
    $origins = [];
    foreach (kitInputNames($target) as $name) {
        $artifact = rcChange($upload, ['name' => $name]);
        $bytes = testReportJson([
            'artifact' => $artifact,
            'job' => $original,
            'sha' => $source->sha,
            'tree' => $source->tree,
            'run' => $pins->sdk,
            'version' => $source->version,
        ]);
        $bundle["$name-receipt.json"] = $bytes;
        $origins[$name] = ['job' => $original, 'artifact' => $artifact, 'receipt' => hash('sha256', $bytes)];
    }
    $result = compact('target', 'catalog', 'source', 'archive', 'files', 'sdk', 'origins')
    + [
        'run' => $pins->sdk,
        'guideLinks' => rcGuideLinks($entries),
        'guideBuilder' => hash_file('sha256', ROOT . '/scripts/rc-guides.php'),
    ];
    $bundle["$target.json"] = testReportJson(['source' => $source, 'suite' => $target, 'result' => $result]);
    $report = hash('sha256', $bundle["$target.json"]);
    $path = "$work/delivery.zip";
    rcFixtureZip($path, $bundle);
    $digest = hash_file('sha256', $path);
    $name = "verified-$target-$source->sha-1";
    $item = rcChange($upload, [
        'workflow_run' => rcChange($upload->workflow_run, ['id' => 47]),
        'digest' => "sha256:$digest",
        'size_in_bytes' => filesize($path),
        'name' => $name,
    ]);
    $make = static function (array $change = []) use ($source, $pins, $original, $workflow, $item): HostedBuild {
        $jobs = [];
        foreach (['native', 'public-kit', 'rehearse', 'confirm'] as $key) {
            $jobs[] = rcChange($original, [
                'id' => count($jobs) + 100,
                'run_id' => 47,
                'name' => $key,
                'conclusion' => 'skipped',
            ]);
        }
        foreach (['runs', 'plugins', 'sources', 'apple', ...array_keys(RC_TARGETS)] as $suite) {
            $steps = [
                'Check the public checkout and verifier fixtures',
                'Verify original executions, uploads and observations',
            ];
            if (isset(RC_TARGETS[$suite])) {
                $steps[] = 'Rebuild from original ZIPs without network access or credentials';
            }
            $jobs[] = rcChange(
                $original,
                ($change[$suite] ?? [])
                + [
                    'id' => count($jobs) + 100,
                    'run_id' => 47,
                    'name' => "verify ($suite)",
                    'steps' => array_map(static fn($name) => (object) [
                        'name' => $name,
                        'status' => 'completed',
                        'conclusion' => 'success',
                    ], $steps),
                ],
            );
        }
        $fixtures = [
            'runs/47' => rcChange($workflow, [
                'id' => 47,
                'event' => 'workflow_dispatch',
                'path' => '.github/workflows/desktop-probes.yml',
                'workflow_id' => 460705971,
                'run_attempt' => 1,
            ]),
            'runs/47/jobs?filter=latest&per_page=100' => (object) ['jobs' => $jobs, 'total_count' => count($jobs)],
            'runs/47/artifacts?per_page=100' => (object) ['artifacts' => [$item], 'total_count' => 1],
        ];
        return new HostedBuild($source, $pins, static fn($key) => $fixtures[$key], 47);
    };
    $build = $make();
    $identity = $build->inputDigest();
    $log =
        "TZ Observer inputs SHA-256: $identity\nTZ PASS $target $report\nTZ PASS replay $target: $report, identical archive, checksums and report\n"
        . "TZ SHA256 digest of uploaded artifact is $digest\nTZ Artifact $name successfully finalized. Artifact ID 30\n"
        . "TZ Artifact download URL: https://github.com/SurfacePHP/surface/actions/runs/47/artifacts/30\n";
    $origin = rehearsalOrigin($build, $target, static fn() => $log);
    $windowsLog = str_replace("\n", "\r\n", $log);
    ensure(
        rehearsalOrigin($build, $target, static fn() => $windowsLog) == $origin,
        'Line endings changed the observer identity',
    );
    $other = new HostedBuild($source, rcChange($pins, ['php' => 51]), static fn() => null);
    rcRefuse(fn() => rehearsalOrigin($build, $target, static fn() => str_replace(
        $identity,
        $other->inputDigest(),
        $log,
    )));
    rcRefuse(fn() => rehearsalOrigin($make(['sources' => ['conclusion' => 'failure']]), $target, static fn() => $log));
    rcRefuse(fn() => rehearsalOrigin($make([$target => ['steps' => []]]), $target, static fn() => $log));
    rcRefuse(fn() => rehearsalOrigin(
        $make(['apple' => ['id' => 104]]),
        $target,
        static fn() => $log,
    ), 'Reused observer');
    rcRefuse(fn() => rehearsalOrigin($build, $target, static fn() => str_replace('PASS replay', 'FAIL replay', $log)));
    rcRefuse(fn() => rehearsalOrigin($build, $target, static fn() => $log . "TZ PASS $target $report\n"));
    rcRefuse(fn() => rehearsalOrigin($build, $target, static fn() => "TZ Observer inputs SHA-256: $identity\n" . $log));
    $env = rehearseKit($build, $origin, $target, $work);
    ensure($env === "KIT_NAME=$base\nKIT_VERSION=$version\nKIT_CATALOG=$catalog\n", 'Different rehearsal identity');
    $line = "TZ Verified clean kit $base: $archive[files] files, SHA-256 $archive[sha256]\n";
    confirmKitInput($build, $target, $origin, $work, $line);
    rcRefuse(fn() => confirmKitInput($build, $target, $origin, $work, $line . $line), 'repeated observation');
    $stale = rcChange($origin, ['run' => 42]);
    rcRefuse(fn() => confirmKitInput($build, $target, $stale, $work, $line), 'different kit');
    $corrupt = [
        'Unexpected observer files' => $bundle + ['extra.json' => '{}'],
        'Different receipt' => ['rc-catalog-receipt.json' => '{}'] + $bundle,
        'Different kit report' => ["$target.json" => '{}'] + $bundle,
        'Changed kit' => ["$target.sha256" => 'wrong'] + $bundle,
    ];
    if ($target === 'linux-x64') {
        $corrupt['Different installed SDK'] =
            ['profiles.json' => str_replace('"PASS": 216', '"PASS": 215', $bundle['profiles.json'])] + $bundle;
    }
    $corrupt['observer files'] = array_diff_key($bundle, ["$target.sha256" => true]);
    foreach ($corrupt as $reason => $entries) {
        $dir = temporary($work, 'changed-');
        $changed = "$dir/delivery.zip";
        rcFixtureZip($changed, $entries);
        $artifact = rcChange($origin->artifact, [
            'size_in_bytes' => filesize($changed),
            'digest' => 'sha256:' . hash_file('sha256', $changed),
        ]);
        $otherOrigin = rcChange($origin, ['artifact' => $artifact]);
        rcRefuse(fn() => rehearseKit($build, $otherOrigin, $target, $dir), $reason);
    }
    $data = readJson("$work/verified/$target.json");
    foreach (['catalog' => $sdk, 'target' => 'other', 'run' => 46, 'guideLinks' => 1] as $key => $bad) {
        $changed = rcChange($data, ['result' => rcChange($data->result, [$key => $bad])]);
        rcRefuse(fn() => rehearsalReport($changed, $build, $target));
    }
    if ($integration) {
        unset($data->result->files->{'INTEGRATION-ONLY.txt'});
    } else {
        $data->result->files->{'INTEGRATION-ONLY.txt'} = $sdk;
    }
    $data->result->archive->files = count((array) $data->result->files) + 1;
    $data->result->archive->checksums = hash('sha256', rcKitSums((array) $data->result->files));
    rcRefuse(fn() => rehearsalReport($data, $build, $target));
    file_put_contents($path, 'changed');
    clearstatcache(true, $path);
    rcRefuse(fn() => rehearseKit($build, $origin, $target, $work), 'Different Actions ZIP');
}

$cycles = [];
foreach ([0, 0, 250, 1000, 2000, 5000] as $index => $idleMs) {
    $cycles[] = (object) (
        compact('index', 'idleMs')
        + [
            'display' => [643, 184],
            'pid' => '123',
            'splitMs' => 501.1,
            'singleMs' => 511.2,
        ]
    );
}
checkDisplayCycles($cycles, '123');
rcRefuse(fn() => checkDisplayCycles(array_slice($cycles, 1), '123'));
foreach (['splitMs', 'singleMs'] as $field) {
    $late = $cycles;
    $late[0] = rcChange($late[0], [$field => 25000]);
    rcRefuse(fn() => checkDisplayCycles($late, '123'));
}
foreach ([
    'index' => 2,
    'idleMs' => 3,
    'pid' => '124',
    'display' => [550, 150],
    'splitMs' => 0,
    'singleMs' => '100',
] as $key => $value) {
    $bad = $cycles;
    $bad[3] = rcChange($bad[3], [$key => $value]);
    rcRefuse(fn() => checkDisplayCycles($bad, '123'));
}
checkDisplayText('adaptive/initial-empty.png', "SurfacePHP - compact\nPortrait\nCount: 0\nIncrement");
checkDisplayText('adaptive/hinge.png', 'SurfacePHP - compact hinge flat');
checkDisplayText('adaptive/fold.png', 'SurfacePHP - compact fold halfOpened');
checkDisplayText('adaptive/unfolded.png', 'SurfacePHP - compact Portrait Count: 1');
checkDisplayText('window/panes.png', 'Display');
foreach ([
    'adaptive/initial-empty.png' => 'compact Portrait Count: 1',
    'adaptive/hinge.png' => 'compact fold flat',
    'adaptive/fold.png' => 'compact hinge flat',
    'adaptive/unfolded.png' => 'compact fold halfOpened',
    'window/panes.png' => 'Protect',
] as $file => $text) {
    rcRefuse(fn() => checkDisplayText($file, $text));
}
testNativeSession($components->sdk);
testPlotSession($components);
testPickerEvidence();
testIntentEvidence($components);

function testPlotSession(object $pins): void
{
    $host = 'Linux example';
    $base = '/home/runner/work/surface/surface';
    $apps = '/tmp/surface-acceptance-' . str_repeat('a', 24) . '/android-plugins';
    $cli = dirname($apps) . '/Установка SDK/surface';
    $provider = "$apps-provider.apk";
    $key = 'android-plugins-features';
    $php = '/usr/bin/php8.5';
    $runtime = hash('sha256', 'runtime');
    $names = [...COMPONENT_PACKAGES, 'push', 'photos', 'speech'];
    sort($names, SORT_STRING);
    foreach ($names as $name) {
        $packages["surfacephp/$name"] = $pins->plugins->$name;
    }
    $apk = [
        'versionName' => $pins->sdk,
        'versionCode' => androidVersionCode($pins->sdk),
        'apkSha256' => hash('sha256', 'features.apk'),
        'status' => 'PASS',
    ];
    $log = hash('sha256', 'log');
    $row = $apk
    + [
        'exit' => 0,
        'seconds' => 37,
        'versionPinned' => true,
        'command' => [$php, "$base/tests/android-features.php", "$apps/features.apk", $provider],
        'logSha256' => $log,
        'testSha256' => hash_file('sha256', __DIR__ . '/android-features.php'),
    ];
    $apk += [
        'id' => 'dev.surfacephp.features',
        'entrySha256' => hash_file('sha256', __DIR__ . '/runtime/android-features/app.php'),
        'compressedRuntimeSha256' => $runtime,
        'dexCount' => 1,
        'packages' => $packages,
        'native' => [],
        'registry' => new stdClass(),
    ];
    $digest = hash('sha256', 'provider');
    $session = [
        'host' => $host,
        'device' => 'google/sdk_gphone64_x86_64/emu64xa:15/example',
        'providerSha256' => $digest,
        'cases' => ['features' => $row],
    ];
    $profile = [
        'host' => $host,
        'version' => $pins->sdk,
        'tests' => [
            'install' => ['commands' => [null, ['argv' => [$cli, '--version']]]],
            "profile/$key" => [
                'level' => 'emulator',
                'packages' => $names,
                'commands' => [['argv' => [
                    'bash',
                    "$base/tests/loopback-only.sh",
                    'bash',
                    "$base/tests/run-android-emulator.sh",
                    'suite',
                    $php,
                    "$base/tests/android-native-suite.php",
                    $apps,
                    "$base/observations/profiles/profiles/$key",
                    '--provider',
                    $provider,
                    '--case',
                    'features',
                ]]],
                'inputs' => [$provider => $digest],
                'evidence' => ["$key/features/test.log" => $log, "$key/features/crashes.txt" => hash('sha256', '')],
            ],
        ],
    ];
    $bytes = testReportJson(compact('apk', 'session', 'profile'));
    $verify = static fn($r) => verifyPlotSession($r->profile, $r->session, $r->apk, $runtime);
    $verify(json_decode($bytes, flags: JSON_THROW_ON_ERROR));
    foreach ([
        static fn($r) => $r->apk->entrySha256 = $log,
        static fn($r) => $r->apk->packages->{'surfacephp/charts'} = 'dev',
        static fn($r) => $r->apk->registry = (object) ['extra' => 'other'],
        static fn($r) => $r->apk->native = ['device'],
        static fn($r) => $r->session->providerSha256 = $log,
        static fn($r) => $r->session->cases->features->command[2] = 'other.apk',
        static fn($r) => $r->session->cases->features->versionPinned = false,
        static fn($r) => $r->profile->tests->{"profile/$key"}->commands[0]->argv[10] = 'other.apk',
        static fn($r) => $r->profile->tests->{"profile/$key"}->evidence->{"$key/features/crashes.txt"} = $log,
    ] as $change) {
        $invalid = json_decode($bytes, flags: JSON_THROW_ON_ERROR);
        $change($invalid);
        rcRefuse(fn() => $verify($invalid));
    }
    $origin = 96;
    $measure = static function (array $heights) use ($origin): array {
        $rgb = str_repeat("\xff", 540 * 1200 * 3);
        foreach ([100, 268, 436] as $i => $x) {
            for ($y = $origin + 168 - $heights[$i]; $y < ($origin + 168); ++$y) {
                $offset = (($y * 540) + $x) * 3;
                $rgb[$offset] = "\x3b";
                $rgb[$offset + 1] = "\x82";
                $rgb[$offset + 2] = "\xf6";
            }
        }
        return androidPlotBars($rgb, $origin);
    };
    $bars = [42, 168, 84];
    $custom = [168, 84, 42];
    $chart = (object) (
        compact('bars', 'custom', 'origin') + ['pid' => '19', 'endPid' => '19', 'emoji' => '😀', 'scale' => 1.3125]
    );
    $shapes = (object) (
        compact('bars', 'origin') + ['line' => 128, 'contrast' => 212, 'text' => 'Summary', 'highlight' => [50, 80]]
    );
    $first = $measure($bars);
    $second = $measure($custom);
    verifyPlotValues($chart, $shapes, [60, 31], $first, $second);
    rcRefuse(fn() => verifyPlotValues($chart, $shapes, [60, 31], $second, $first));
    rcRefuse(fn() => verifyPlotValues($chart, $shapes, [60, 25], $first, $second));
    rcRefuse(fn() => androidPlotBars('', $origin));
    foreach ([-1, 0, 1, 2, 11, 400, 1200] as $y) {
        rcRefuse(fn() => androidPlotBars(str_repeat("\0", 540 * 1200 * 3), $y));
    }
    foreach ([[26, '27'], [42, false], [40.5, 45], [80000, 39], [1 => 32, 2 => 36]] as $bad) {
        rcRefuse(fn() => verifyPlotValues($chart, $shapes, $bad, $first, $second));
    }
    foreach ([
        ['contrast' => '200'],
        ['contrast' => 256],
        ['line' => 'many'],
        ['line' => 101.5],
        ['line' => 85000],
        ['highlight' => [5, '6']],
        ['highlight' => [5, 4]],
        ['highlight' => [5, 42000]],
        ['text' => 'wrong'],
    ] as $invalid) {
        rcRefuse(fn() => verifyPlotValues($chart, rcChange($shapes, $invalid), [60, 31], $first, $second));
    }
    foreach (['endPid' => '20', 'emoji' => '', 'scale' => 1, 'origin' => 95] as $field => $value) {
        rcRefuse(fn() => verifyPlotValues(rcChange($chart, [$field => $value]), $shapes, [60, 31], $first, $second));
    }
    $wrong = $measure([168, 84, 45]);
    rcRefuse(fn() => verifyPlotValues(
        rcChange($chart, ['custom' => $wrong]),
        $shapes,
        [60, 31],
        $first,
        $wrong,
    ), 'heights');
    $input = (object) [
        'pid' => '303',
        'endPid' => '303',
        'editor' => 'Changedalpha',
        'rich' => 'Insertedbravo',
        'terminal' => 'charlie',
        'reset' => '',
        'rewritten' => 'After reset',
        'revision' => 8,
        'diffTop' => 540,
        'keyboard' => [1073741825, 1073741824, 1073741826],
    ];
    testKeyboardEvidence($input, $chart);
    $paint = static function (string &$img, int $x, int $y, string $color, int $count): void {
        $img = substr_replace($img, str_repeat(hex2bin($color), $count), (($y * 540) + $x) * 3, $count * 3);
    };
    $plot = $editor = str_repeat("\xff", 540 * 1200 * 3);
    $paint($plot, 15, $origin + 178, '0000ff', 128);
    $paint($plot, 220, $origin + 357, '2b2b2b', 1);
    $paint($plot, 15, $origin + 525, '0000ff', 50);
    $paint($plot, 65, $origin + 525, '00ff00', 80);
    $paint($editor, 0, 540, 'dc2626', 60);
    $paint($editor, 60, 540, '16a34a', 31);
    verifyComponentPixels($plot, $editor, $shapes, $input, [60, 31]);
    rcRefuse(fn() => verifyComponentPixels($editor, $plot, $shapes, $input, [60, 31]));
    rcRefuse(fn() => verifyComponentPixels($plot, $editor, $shapes, $input, [31, 60]));
    rcRefuse(fn() => androidRegion($plot, 0, 1057, 540, 144));
    foreach ([
        'pid' => '304',
        'diffTop' => 541,
        'revision' => 1,
        'reset' => 'old',
        'editor' => 'Changed',
        'terminal' => 'charli',
        'rich' => 'Inserted',
        'rewritten' => 'Written',
    ] as $key => $invalid) {
        rcRefuse(fn() => verifyComponentPixels(
            $plot,
            $editor,
            $shapes,
            rcChange($input, [$key => $invalid]),
            [60, 31],
        ));
    }
    foreach (['line' => 129, 'contrast' => 211, 'highlight' => [50, 81]] as $key => $invalid) {
        rcRefuse(fn() => verifyComponentPixels(
            $plot,
            $editor,
            rcChange($shapes, [$key => $invalid]),
            $input,
            [60, 31],
        ));
    }
}

function testKeyboardEvidence(object $input, object $chart): void
{
    [$a, $b, $c] = $input->keyboard;
    $first = [$a, $a, $a];
    $second = [$b, $b, $b];
    $third = [$c, $c, $c];
    // One real failure exposed the next ID in just the first of three rows.
    $mixed = [$b, $a, $a];
    $focus = [[[], $first], [$first, $mixed, $second], [[$c], $third]];
    verifyKeyboardTimeline($input, $focus);
    verifyKeyboardTimeline($input, [[$first], [$second], [$third]]);
    rcRefuse(fn() => verifyKeyboardTimeline(rcChange($input, ['keyboard' => [$b, $a, $c]]), $focus));
    rcRefuse(fn() => verifyKeyboardTimeline($input, array_slice($focus, 1)));
    foreach ([
        [],
        [$mixed],
        [$first],
        [$second, $second],
        [$second, $mixed, $second],
        [[$b, $b]],
        [[$b, $b, $b, $a]],
        [[0, 0, 0]],
        [['1', '1', '1'], $second],
        [[$b, -1, 0], $second],
        [[2147483648], $second],
        [[1 => $b], $second],
        [...array_fill(0, 32, []), $second],
    ] as $invalid) {
        rcRefuse(fn() => verifyKeyboardTimeline($input, [$focus[0], $invalid, $focus[2]]));
    }
    $answer = static fn($value) => [[$value, null]];
    $doc = static fn($text) => [
        'type' => 'doc',
        'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]],
    ];
    $size = $answer(['cols' => 50, 'rows' => 5]);
    $events = [
        'term-size' => $size,
        'editor' => $answer('Changed'),
        'rich' => $answer($doc('Inserted')),
        'terminal' => $answer("Written\n\n\n\n"),
        'focused' => $answer(null),
        'read-code' => $answer($input->editor),
        'read-rich' => $answer($doc($input->rich)),
        'reset' => $answer("\n\n\n\n"),
        'rewritten' => $answer("After reset\n\n\n\n"),
    ];
    foreach ([1, 3, 4, 5, 6, 8] as $i => $revision) {
        $events['code-change'][] = [['value' => 'Changed' . substr('alpha', 0, $i)], null];
        $events['rich-change'][] = [['change' => compact('revision')], null];
    }
    foreach (str_split('charlie') as $data) {
        $events['term-input'][] = [compact('data'), null];
    }
    $bytes = testReportJson([
        'driverSha256' => hash_file('sha256', __DIR__ . '/android-features.php'),
        'keyboardSha256' => hash_file('sha256', __DIR__ . '/android-keyboard.php'),
        'editors' => ['status' => 'PASS', 'events' => $events],
        'plots' => ['status' => 'PASS', 'events' => ['term-size' => $size, 'emoji' => $answer(['emoji' => '😀'])]],
    ]);
    $verify = static fn($page) => verifyComponentEvents($page, $input, $chart);
    $verify(json_decode($bytes, flags: JSON_THROW_ON_ERROR));
    $changes = [
        static fn($p) => $p->driverSha256 = $p->keyboardSha256,
        static fn($p) => $p->keyboardSha256 = 'stale',
        static fn($p) => $p->editors->status = 'FAIL',
        static fn($p) => $p->plots->events->emoji[0][0]->emoji = 'other',
        static fn($p) => $p->plots->events->cancel = [[null, null]],
        static fn($p) => $p->editors->events->focused[0][1] = 'not focused',
        static fn($p) => $p->editors->events->editor[] = ['Changed', null],
        static fn($p) => $p->editors->events->{'term-size'}[0][0]->cols = 8,
        static fn($p) => $p->editors->events->{'term-input'}[3][0]->data = 'l',
        static fn($p) => $p->editors->events->{'code-change'}[2][0]->value = 'Changedall',
        static fn($p) => $p->editors->events->{'rich-change'}[2][0]->change->revision = 3,
        static fn($p) => $p->editors->events->{'rich-change'}[5][0]->change->revision = 7,
        static fn($p) => $p->editors->events->{'read-rich'}[0][0]->content[0]->content[0]->text = 'Inserted',
        static fn($p) => $p->editors->events->reset[0][0] = 'Written',
        static fn($p) => $p->editors->events->rewritten[0][0] = '',
    ];
    foreach ($changes as $change) {
        $page = json_decode($bytes, flags: JSON_THROW_ON_ERROR);
        $change($page);
        rcRefuse(fn() => $verify($page));
    }
    echo "PASS: refused 15 changed Android focus histories and 15 changed component reports\n";
}

function testNativeSession(string $version): void
{
    $base = '/home/runner/work/surface/surface';
    $php = '/usr/bin/php8.5';
    $wrapper = ['bash', "$base/tests/loopback-only.sh"];
    $dir = '/tmp/surface-acceptance-' . str_repeat('c', 24);
    $apps = "$dir/android-native";
    $cli = "$dir/Установка SDK/surface";
    $runtime = hash('sha256', 'runtime');
    $projects = [
        'adaptive' => 'adaptive',
        'counter' => 'app',
        'native' => 'nativeapi',
        'todo' => 'todo',
        'window' => 'window',
    ];
    $names = ['counter', 'native', 'todo', 'accessibility', 'window', 'adaptive'];
    $host = 'Linux example';
    $builds = $cases = $evidence = [];
    foreach ($projects as $project => $id) {
        $builds[$project] = [
            'status' => 'PASS',
            'id' => "dev.surfacephp.$id",
            'versionName' => $version,
            'versionCode' => androidVersionCode($version),
            'compressedRuntimeSha256' => $runtime,
            'apkSha256' => hash('sha256', $project),
            'dexCount' => 1,
            'native' => [],
            'registry' => new stdClass(),
            'packages' => new stdClass(),
        ];
    }
    foreach ($names as $name) {
        [$project, $script, $args] = NATIVE_CASES[$name];
        $build = $builds[$project];
        $log = hash('sha256', "log $name");
        $evidence["android-native-main/$name/test.log"] = $log;
        $evidence["android-native-main/$name/crashes.txt"] = hash('sha256', '');
        $cases[$name] = [
            'versionName' => $version,
            'versionCode' => $build['versionCode'],
            'versionPinned' => true,
            'apkSha256' => $build['apkSha256'],
            'testSha256' => hash_file('sha256', __DIR__ . "/android-$script.php"),
            'logSha256' => $log,
            'seconds' => 30,
            'exit' => 0,
            'status' => 'PASS',
            'command' => [
                $php,
                "$base/tests/android-$script.php",
                ...str_replace(['{apk}', '{app}'], ["$apps/$project.apk", $build['id']], $args),
            ],
        ];
    }
    $profile = [
        'version' => $version,
        'host' => $host,
        'tests' => [
            'install' => ['commands' => [null, ['argv' => [$cli, '--version']]]],
            'profile/android-native-build' => [
                'level' => 'build',
                'commands' => [['argv' => [
                    ...$wrapper,
                    $php,
                    "$base/tests/android-apps.php",
                    $cli,
                    $apps,
                    ...profileOptions('--app', array_keys($builds)),
                ]]],
            ],
            'profile/android-native-main' => [
                'level' => 'emulator',
                'evidence' => $evidence,
                'commands' => [['argv' => [
                    ...$wrapper,
                    'bash',
                    "$base/tests/run-android-emulator.sh",
                    'suite',
                    $php,
                    "$base/tests/android-native-suite.php",
                    $apps,
                    "$base/observations/profiles/profiles/android-native-main",
                    ...profileOptions('--case', $names),
                ]]],
            ],
        ],
    ];
    $session = [
        'host' => $host,
        'device' => 'google/sdk_gphone64_x86_64/emu64xa:15/example',
        'providerSha256' => null,
        'cases' => $cases,
    ];
    $bytes = testReportJson(compact('profile', 'session', 'builds'));
    $verify = static fn($row) => verifyNativeSession($row->profile, $row->session, $row->builds, $runtime);
    $verify(json_decode($bytes, flags: JSON_THROW_ON_ERROR));
    foreach ([
        static fn($r) => $r->builds->adaptive->id = 'dev.surfacephp.window',
        static fn($r) => $r->builds->counter->compressedRuntimeSha256 = '',
        static fn($r) => $r->session->cases->accessibility->apkSha256 = $r->builds->native->apkSha256,
        static fn($r) => $r->session->cases->window->command[2] = '5037',
        static fn($r) => $r->session->cases->counter->versionPinned = false,
        static fn($r) => $r->session->cases->native->testSha256 = hash('sha256', 'other'),
        static fn($r) => $r->session->cases->todo->logSha256 = hash('sha256', 'stale'),
        static fn($r) => $r->session->cases->adaptive->crash = true,
        static fn($r) => $r->profile->tests->{'profile/android-native-main'}->commands[0]->argv[7] = '/tmp/other',
        static fn($r) => $r->profile->tests->{'profile/android-native-build'}->commands[0]->argv[4] = '/tmp/other',
    ] as $change) {
        $altered = json_decode($bytes, flags: JSON_THROW_ON_ERROR);
        $change($altered);
        rcRefuse(fn() => $verify($altered));
    }
}

$work = workspace('verify-build');
$target = 'linux-x64';
$test = rcChange($source, [
    'branch' => 'ci/v1-integration',
    'channel' => 'integration',
    'version' => "integration-$source->sha",
    'sdk' => '1.0.0-rc.6',
    'distributable' => false,
]);
$entries = [
    'INTEGRATION-ONLY.txt' => new RcKitText("Test build $source->sha. Do not distribute or use for updates.\n"),
    'versions.json' => new RcKitText(testReportJson([
        'source' => $test,
        'channel' => 'integration',
        'platforms' => [$target => []],
    ])),
];
$prepared = rcKitHashes($entries, new RcStream());
$kit = integrationKitArchive($work, $source->sha, $target, $entries, $prepared);
ensure($kit['name'] === "SurfacePHP-integration-$source->sha-$target.zip", 'Ambiguous test kit');
rcRefuse(fn() => integrationKitArchive($work, str_repeat('c', 40), $target, $entries, $prepared));
rcRefuse(fn() => integrationKitArchive($work, $source->sha, 'windows-x64', $entries, $prepared));
rcRefuse(fn() => rcKitArchive($work, rcIdentity($source->version, $target), $entries, $prepared));
rcRefuse(fn() => kitInputNames('unknown'));
ensure(count(kitInputNames($target)) === 4 && count(kitInputNames('windows-x64')) === 2, 'Wrong replay inputs');
$zip = "$work/test.zip";
rcFixtureZip($zip, ['release/item' => 'data']);
$digest = hash_file('sha256', $zip);
$item = rcChange($upload, [
    'name' => 'windows-sdk',
    'digest' => "sha256:$digest",
    'size_in_bytes' => filesize($zip),
]);
rename($zip, "$work/$digest.zip");
$path = "$work/windows-sdk-receipt.json";
writeJson($path, ['artifact' => $item, 'job' => $original]);
$origin = (object) ['artifact' => $item, 'job' => $original, 'receipt' => hash_file('sha256', $path)];
rebuildReceipt('windows-sdk', $origin, $work, $work, $work);
ensure(file_get_contents("$work/windows-sdk/data/release/item") === 'data', 'Wrong replay bytes');
file_put_contents("$work/$digest.zip", 'changed');
rcRefuse(fn() => rebuildReceipt('windows-sdk', $origin, $work, $work, $work), 'Wrong original ZIP');
file_put_contents($path, 'changed');
rcRefuse(fn() => rebuildReceipt('windows-sdk', $origin, $work, $work, $work), 'Changed receipt');
echo "PASS: original jobs, uploads, channels, offline replay, fold and plot observations\n";

<?php

declare(strict_types=1);

require_once __DIR__ . '/acceptance.php';
require_once __DIR__ . '/acceptance-profiles.php';
require_once __DIR__ . '/android-pairing-suite.php';
require_once __DIR__ . '/macos-probes.php';
require_once __DIR__ . '/ios-probes.php';
require_once __DIR__ . '/windows-assets.php';
require_once __DIR__ . '/kit-instructions.php';
require_once __DIR__ . '/local-release.php';

function refused(Closure $action, string $phrase = ''): void
{
    try {
        $action();
    } catch (RuntimeException $error) {
        ensure(str_contains($error->getMessage(), $phrase), $error->getMessage());
        return;
    }
    throw new RuntimeException("Expected rejection: $phrase");
}

function fixtureArchive(string $path, array $items, int $method = ZipArchive::CM_DEFLATE): void
{
    $zip = new ZipArchive();
    ensure($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'Cannot open fixture ZIP');
    foreach ($items as $name => $content) {
        ensure(
            $zip->addFromString($name, $content)
            && $zip->setCompressionName($name, $method)
            && $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100644 << 16),
            "Cannot add $name",
        );
    }
    ensure($zip->close(), 'Cannot save ZIP');
}

function dexFixture(array $definitions): string
{
    $data = str_pad("dex\n039\0", 136 + (32 * count($definitions)), "\0");
    $write = static function (int $offset, int ...$values) use (&$data) {
        $data = substr_replace($data, pack('V*', ...$values), $offset, 4 * count($values));
    };
    $write(36, 112, 0x12345678);
    $write(56, 3, 112, 3, 124);
    $write(96, count($definitions), 136);
    foreach ([
        'Ldev/surfacephp/app/SurfacePlugin;',
        'Ldev/surfacephp/app/SurfacePlugin$WindowProtection;',
        'Lexample/Plugin;',
    ] as $i => $name) {
        $write(112 + (4 * $i), strlen($data));
        $write(124 + (4 * $i), $i);
        $data .= chr(strlen($name)) . $name . "\0";
    }
    foreach ($definitions as $i => $type) {
        $write(136 + (32 * $i), $type);
    }
    $write(32, strlen($data));
    return $data;
}

final class RunnerFixture extends Acceptance
{
    public array $commands = [];
    public array $prepared = [];
    public string $supplement = 'PASS';
    public bool $simulate = true;

    public function __construct(
        string $root,
        array $names = ['nfc'],
        string $platform = 'linux',
        array $profiles = ['plugins'],
    ) {
        $dir = temporary($root, 'runner-');
        mkdir("$dir/reports");
        parent::__construct([
            'release' => $dir,
            'report' => "$dir/reports",
            'profile' => $profiles,
            'platform' => [$platform],
            'profiles-only' => true,
            'package' => $names,
            'extra-suite' => __FILE__,
            'catalog' => "$dir/extra",
            'web-fixtures' => "$dir/web",
            'objc-prefix' => "$dir/prefix",
            'android-json' => "$dir/absent",
        ], $dir);
        foreach ($names as $slug) {
            $this->catalog["surfacephp/$slug"] = [
                $dir . ($profiles === ['additional'] ? '/extra' : '/catalog'),
                (object) [],
            ];
        }
        $this->report['selection'] = array_fill_keys($names, null);
    }

    public function install(): array
    {
        return [];
    }

    public function prepare(string $project, array $names): array
    {
        $this->prepared[] = [$project, $names];
        directory($project);
        return ['verifiedFiles' => 4];
    }

    public function command(
        array $argv,
        ?string $cwd = null,
        array $env = [],
        int $timeout = 120,
        ?string $expect = null,
        ?string $log = null,
    ): string {
        if (!$this->simulate) {
            return parent::command($argv, $cwd, $env, $timeout, $expect, $log);
        }
        if ($log === null) {
            return '';
        }
        $name = basename($log, '.log');
        $this->commands[$name] = [$argv, $env];
        if ($name === 'android-plugins-provider') {
            touch(end($argv));
        } elseif ($name === 'android-plugins-build') {
            directory("$this->work/android-plugins");
            writeJson("$this->work/android-plugins/results.json", new stdClass());
        } elseif ($name === 'additional') {
            directory("$this->out/profiles/additional");
            writeJson("$this->out/profiles/additional/results.json", [
                'cases' => ['one' => ['status' => $this->supplement, 'reason' => 'fixture', 'packages' => ['nfc']]],
            ]);
            if (!in_array($this->supplement, ['PASS', 'N/A'], true)) {
                throw new RuntimeException('exit 1');
            }
        }
        return '';
    }
}

function fixtureCount(bool $passed = false): int
{
    static $count = 0;
    return $passed ? ++$count : $count;
}

function runFixture(string $name, Closure $test): void
{
    $root = temporary(sys_get_temp_dir(), 'acceptance-test-');
    try {
        $test($root);
        echo "PASS $name\n";
        fixtureCount(passed: true);
    } finally {
        removeTree($root);
    }
}

umask(0077);
runFixture('isolated update identity and local ZIP marker', function ($root) {
    $sha = str_repeat('a', 40);
    $producer = [
        'GITHUB_ACTIONS' => 'true',
        'RUNNER_ENVIRONMENT' => 'github-hosted',
        'GITHUB_REPOSITORY' => 'SurfacePHP/surface',
        'GITHUB_REF_NAME' => 'ci/v1-integration',
        'GITHUB_SHA' => $sha,
    ];
    $extra = [
        'GH_TOKEN' => bin2hex(random_bytes(16)),
        'GITHUB_TOKEN' => bin2hex(random_bytes(16)),
        'GITHUB_ENV' => 'unused',
        'SURFACE_RELEASE_INDEX' => 'file:///other',
    ];
    ensure(hostedUpdateIdentity($sha, $extra + $producer) === $producer, 'Unexpected updater environment');
    foreach (array_keys($producer) as $key) {
        $missing = $producer;
        unset($missing[$key]);
        refused(fn() => hostedUpdateIdentity($sha, $missing), 'matching hosted producer');
        refused(fn() => hostedUpdateIdentity($sha, [$key => 'other'] + $producer), 'matching hosted producer');
    }
    $file = 'surface-sdk-linux-x64.zip';
    $version = '1.0.0-rc.1';
    fixtureArchive("$root/$file", [
        'sdk-version' => "$version\n",
        'studio/studio-version' => "$version\n",
        'integration-commit' => "$sha\n",
    ]);
    $hash = hash_file('sha256', "$root/$file");
    file_put_contents("$root/install-linux-x64.txt", "$version $hash\n");
    $index = [
        'schema' => 1,
        'releases' => [[
            'version' => $version,
            'artifacts' => ['linux-x64' => ['url' => $file, 'sha256' => $hash]],
        ]],
    ];
    $path = "$root/release-index.json";
    writeJson($path, $index);
    ensure(localUpdateEnvironment($root) === [], 'Ordinary update inherited hosted variables');
    refused(fn() => localMetadata($root, new RcStream()), 'channels differ');
    writeJson($path, $index + ['integration' => str_repeat('b', 40)]);
    refused(fn() => localMetadata($root, new RcStream()), 'channels differ');
    writeJson($path, $index + ['integration' => $sha]);
    ensure(localMetadata($root, new RcStream()) === $version, 'Rejected matching SDK marker');
});
runFixture('iOS link lists and pinned XCFrameworks', function ($root) {
    $sha = str_repeat('a', 64);
    $url = 'https://example.org/Ads.zip';
    $ios = [
        'libraries' => ['z'],
        'frameworks' => ['StoreKit'],
        'weakFrameworks' => ['MarketplaceKit'],
        'xcframeworks' => ['Ads' => ['sha256' => $sha, 'url' => $url]],
    ];
    $packages = [
        ['extra' => ['surfacephp' => ['plugin' => 'ads', 'ios' => $ios]]],
        ['extra' => ['surfacephp' => ['plugin' => 'shared', 'ios' => ['libraries' => ['z']]]]],
    ];
    directory("$root/vendor/composer");
    touch("$root/app.php");
    $file = "$root/vendor/composer/installed.json";
    writeJson($file, compact('packages'));
    $entries = array_map(fn($item) => $item->extra->surfacephp, readJson($file)->packages);
    $link = trim(output([PHP_BINARY, ROOT . '/scripts/mobile.php', 'ios-link', $root]));
    $check = fn(string $text) => verifyIosLinkInputs($entries, $text);
    ensure(count($check($link)) === 4 && verifyIosLinkInputs([], '') === [], 'Wrong iOS link set');
    foreach (['Ads', $sha, $url, 'StoreKit', 'MarketplaceKit'] as $part) {
        refused(fn() => $check(str_replace($part, $part . 'X', $link)), 'Unexpected iOS link input');
    }
    refused(fn() => $check($link . "\nlibraries z"), 'Unexpected iOS link input');
    refused(fn() => $check('libraries z'), 'Missing iOS link input');
});
runFixture('Android version ordering and badging', function () {
    foreach ([
        '1.0.0-beta.99' => 2000099,
        '1.0.0-rc.1' => 2000101,
        '1.0.0-rc.2' => 2000102,
        '1.0.0' => 2000200,
        '1.0.1-beta.1' => 2000201,
        '999.99.99' => 2000000000,
    ] as $version => $code) {
        $env = androidSettings($version) + ['SURFACE_ANDROID_APP_ID' => 'dev.surfacephp.fixture'];
        $line = "package: name='dev.surfacephp.fixture' versionCode='$code' versionName='$version'";
        ensure(verifyBadging($line, $env) === ['versionName' => $version, 'versionCode' => $code], 'Bad version');
        foreach ([(string) $code, $version, 'fixture'] as $changed) {
            refused(fn() => verifyBadging(str_replace($changed, 'other', $line) . "\n$line", $env));
        }
    }
    foreach (['1.0.0-rc.0', '1.0.0-rc.100', '1.0.0-dev', '1.00.0', '1000.0.0', '1.2.3-rc.1０'] as $invalid) {
        refused(fn() => androidVersionCode($invalid));
    }
});
runFixture('PackageManager version identity', function () {
    $build = (object) ['id' => 'dev.surfacephp.go', 'versionName' => '1.0.0-rc.2', 'versionCode' => 2000102];
    $dump = "Packages:\n  Package [dev.surfacephp.go] (abc):\n  versionCode=2000102 minSdk=33 targetSdk=36\n  versionName=1.0.0-rc.2\n";
    ensure(
        verifyInstalledVersion($dump, $build) === [
            'versionName' => $build->versionName,
            'versionCode' => 2000102,
            'versionPinned' => true,
        ]
        && !verifyInstalledVersion($dump, (object) ['id' => $build->id])['versionPinned'],
        'Installed receipt mismatch',
    );
    foreach ([
        '',
        $dump . $dump,
        str_replace('.go]', '.other]', $dump),
        str_replace('rc.2', 'rc.1', $dump),
        str_replace('2000102', '2000101', $dump),
    ] as $bad) {
        refused(fn() => verifyInstalledVersion($bad, $build));
    }
    unset($build->versionCode);
    refused(fn() => verifyInstalledVersion($dump, $build));
});
runFixture('Android installation in a fresh PHP process', function ($root) {
    $apk = "$root/demo.apk";
    file_put_contents($apk, 'fixture');
    $digest = hash_file('sha256', $apk);
    writeJson("$root/results.json", [
        'cases' => [
            'demo' => [
                'status' => 'PASS',
                'id' => 'dev.surfacephp.demo',
                'versionName' => '1.0.0-rc.2',
                'versionCode' => 2000102,
                'apkSha256' => $digest,
            ],
        ],
    ]);
    // Only the stub is on PATH. Start as android-web.php does, without a preloaded APK reader.
    file_put_contents("$root/adb", <<<'SH'
        #!/bin/sh
        case "$*" in
            "-P 5038 -s emulator-5560 shell getprop ro.kernel.qemu") echo 1 ;;
            "-P 5038 -s emulator-5560 shell dumpsys package dev.surfacephp.demo")
                printf '%s\n' 'Package [dev.surfacephp.demo]' 'versionName=1.0.0-rc.2' 'versionCode=2000102' ;;
            *) exit 2 ;;
        esac
        SH);
    chmod("$root/adb", 0700);
    $probe = <<<'PHP'
        require $argv[1];
        android('dev.surfacephp.demo', getcwd());
        echo json_encode(installedAndroidBuild($argv[2]), JSON_THROW_ON_ERROR);
        PHP;
    $result = output([PHP_BINARY, '-r', $probe, __DIR__ . '/android.php', $apk], $root, [
        'PATH' => $root,
        'SURFACE_ANDROID_EPHEMERAL' => '1',
        'SURFACE_ANDROID_TEST_WORK' => $root,
        'ADB_SERVER_PORT' => '5038',
    ]);
    $report = json_decode($result, flags: JSON_THROW_ON_ERROR);
    ensure($report->versionPinned && $report->apkSha256 === $digest, 'Unverified Android installation');
});
runFixture('APK receipts', function ($root) {
    $apk = "$root/demo.apk";
    file_put_contents($apk, 'fixture');
    $digest = hash_file('sha256', $apk);
    $id = 'dev.surfacephp.demo';
    $version = ['versionName' => '1.0.0-rc.2', 'versionCode' => 2000102];
    $row = ['status' => 'PASS', 'id' => $id, 'apkSha256' => $digest] + $version;
    $single = ['app' => $id, 'android' => $digest, 'name' => 'demo'] + $version;
    foreach ([['demo' => $row], ['cases' => ['demo' => $row]], $single] as $receipt) {
        writeJson("$root/results.json", $receipt);
        ensure(androidReceipt($apk, $id)->apkSha256 === $digest, 'Wrong APK pin');
        refused(fn() => androidReceipt($apk, 'dev.surfacephp.other'));
    }
    foreach ([
        ['demo' => ['status' => 'FAIL'] + $row],
        ['demo' => ['versionCode' => null] + $row],
        ['demo' => ['apkSha256' => str_repeat('0', 64)] + $row],
        ['name' => 'other'] + $single,
    ] as $bad) {
        writeJson("$root/results.json", $bad);
        refused(fn() => androidReceipt($apk, $id));
    }
});
runFixture('Android runtime reuse', function ($root) {
    $archive = "$root/runtime.zip";
    $apk = "$root/demo.apk";
    foreach (RUNTIME_LIBS as $name) {
        $libs[$name] = str_repeat($name, 1000);
    }
    fixtureArchive($archive, $libs);
    refused(fn() => templateRuntime($root));
    writeJson("$root/runtime.json", [
        'libraries' => array_map(fn($data) => hash('sha256', $data), $libs),
        'sha256' => hash_file('sha256', $archive),
    ]);
    $expected = templateRuntime($root);
    fixtureArchive($apk, ['assets/demo' => 'test'] + $libs);
    ensure(strlen(verifyRuntime(apkFile($apk), $expected)) === 64, 'Missing runtime digest');
    fixtureArchive($apk, $libs, ZipArchive::CM_STORE);
    refused(fn() => verifyRuntime(apkFile($apk), $expected));
    unset($libs[RUNTIME_LIBS[0]]);
    fixtureArchive($apk, $libs);
    refused(fn() => verifyRuntime(apkFile($apk), $expected));
    file_put_contents($archive, 'corrupt');
    refused(fn() => templateRuntime($root));
    unlink($archive);
    unlink("$root/runtime.json");
    foreach (RUNTIME_LIBS as $name) {
        directory(dirname("$root/$name"));
        file_put_contents("$root/$name", 'legacy');
    }
    ensure(templateRuntime($root) === [] && verifyRuntime(apkFile($apk), []) === null, 'Legacy SDK fallback');
});
runFixture('DEX class definitions', function ($root) {
    $check = function ($data) use ($root) {
        fixtureArchive("$root/demo.apk", ['classes.dex' => dexFixture([0, 1]), 'classes2.dex' => $data]);
        return verifyDex(apkFile("$root/demo.apk"), ['example.Plugin']);
    };
    ensure($check(dexFixture([2])) === 2, 'Invalid DEX count');
    foreach ([[1], [0, 2], [2, 2], [4]] as $classes) {
        refused(fn() => $check(dexFixture($classes)));
    }
    refused(fn() => $check(substr(dexFixture([2]), 0, -1)));
});
runFixture('statuses', function ($root) {
    $session = new RunnerFixture($root);
    foreach ([
        'N/A' => new AcceptanceNA(),
        'BLOCKED' => new AcceptanceBlocked(),
        'FAIL' => new RuntimeException('fixture'),
    ] as $name => $error) {
        ensure(!$session->check($name, 'unit/mock', 'negative', fn() => throw $error), 'Unexpected success');
    }
    ensure(
        (array) readJson("$session->out/results.json")->counts === ['N/A' => 1, 'BLOCKED' => 1, 'FAIL' => 1],
        'Wrong status counts',
    );
});
runFixture('unsupported profile', function ($root) {
    $session = new RunnerFixture($root);
    runProfiles($session);
    ensure(
        $session->report['counts'] === ['N/A' => 1]
        && $session->report['tests']['profile/linux-nfc']['packages'] === ['nfc'],
        'Wrong applicability',
    );
});
runFixture('empty selection', function ($root) {
    $session = new RunnerFixture($root, []);
    runProfiles($session);
    ensure($session->report['counts'] === ['BLOCKED' => 1], 'Empty selection must block');
});
runFixture('failed command and log reuse', function ($root) {
    $s = new RunnerFixture($root);
    $s->simulate = false;
    $run = fn() => $s->command([PHP_BINARY, '-r', 'echo "diagnostic\n"; exit(7);'], log: 'case.log');
    ensure(!$s->check('probe', 'unit/mock', 'failure', $run), 'Unexpected successful command');
    $row = $s->report['tests']['probe'];
    $cmd = $row['commands'][0];
    ensure(
        $row['status'] === 'FAIL'
        && $cmd['exit'] === 7
        && $cmd['stdoutSha256'] === hash('sha256', "diagnostic\n")
        && str_contains($row['reason'], 'diagnostic'),
        'Lost error details',
    );
    ensure(
        !$s->check('again', 'unit/mock', 'refuse log reuse', $run)
        && file_get_contents("$s->out/case.log") === "diagnostic\n",
        'Log replaced',
    );
});
foreach ([true, false] as $logged) {
    runFixture($logged ? 'process group timeout' : 'timeout without log', function ($root) use ($logged) {
        $s = new RunnerFixture($root);
        $s->simulate = false;
        $code = $logged ? <<<'PHP'
                echo "starting probe\n";
                flush();
                echo str_contains(file_get_contents($argv[1]), 'starting probe') ? "live\n" : "buffered\n";
                echo 'state ', json_decode(file_get_contents(dirname($argv[1]) . '/results.json'))->tests->timeout->status, "\n";
                $child = proc_open(['sleep', '60'], [STDIN, STDOUT, STDERR], $pipes);
                pcntl_async_signals(true);
                pcntl_signal(SIGTERM, function () use ($child) {
                    while (($status = proc_get_status($child))['running']) usleep(10000);
                    echo "child exited ", -$status['termsig'], "\n";
                    proc_close($child);
                    exit(73);
                });
                sleep(60);
                PHP : 'echo "queued\n"; sleep(60);';
        $s->check('timeout', 'unit/mock', 'timeout', fn() => $s->command(
            [PHP_BINARY, '-r', $code, "$s->out/interrupted.log"],
            timeout: 1,
            log: $logged ? 'interrupted.log' : null,
        ));
        $row = $s->report['tests']['timeout'];
        $cmd = $row['commands'][0];
        $expected = $logged ? "starting probe\nlive\nstate NOT_RUN\nchild exited -15\n" : "queued\n";
        $actual = file_get_contents("$s->out/{$cmd['log']}");
        ensure(
            $row['status'] === 'FAIL'
            && $cmd['interrupted']
            && $cmd['exit'] === ($logged ? 73 : -15)
            && $actual === $expected
            && $cmd['stdoutSha256'] === hash('sha256', $expected),
            "Interrupted command exited {$cmd['exit']}, output: " . json_encode(substr($actual, 0, 500)),
        );
    });
}
runFixture('argument rejection', function ($root) {
    foreach ([
        ['--profiles-only'],
        ['--platform', 'ios', '--profile', 'pairing'],
        ['--group', 'device', '--combined-only'],
        ['--group', 'empty', '--profile', 'cli'],
        ['--profile', 'additional'],
        ['--profile', 'unknown'],
        ['--report', $root],
    ] as $opts) {
        [$exit] = testProcess(
            [PHP_BINARY, __DIR__ . '/acceptance.php', $root, '--report', "$root/new", ...$opts],
            10,
            check: false,
        );
        ensure($exit === 2 && !file_exists("$root/new"), 'Invalid arguments started a test');
    }
});
runFixture('matrix subsets', function () {
    $all = ['archive', 'device', 'printing', 'websocket'];
    $groups = projectGroups($all, false, []);
    ensure(
        $groups['combined'] === $all
        && array_keys($groups) === ['empty', ...$all, 'combined']
        && $groups['archive'] === ['archive']
        && $groups['websocket'] === ['websocket'],
        'Mobile selection must cover all packages together and separately',
    );
    $selected = ['clipboard', 'device', 'nfc'];
    $full = projectGroups($selected, false, []);
    $first = projectGroups($selected, false, ['clipboard', 'empty', 'device', 'device']);
    $second = projectGroups($selected, false, ['nfc', 'combined']);
    ensure(
        array_keys($full) === ['empty', ...$selected, 'combined']
        && !array_intersect_key($first, $second)
        && ($first + $second) === $full
        && $second['combined'] === $selected
        && projectGroups(['device'], false, []) === ['empty' => [], 'device' => ['device']]
        && projectGroups(['device'], true, []) === ['empty' => [], 'combined' => ['device']],
        'Incorrect subset or combined project',
    );
    foreach (['', 'missing', 'combined', 'surfacephp/device'] as $bad) {
        refused(fn() => projectGroups(['device'], false, [$bad]), 'Unknown project group');
    }
});
runFixture('external build inputs', function ($root) {
    $path = 'windows/x64/surface_plugin_test.dll';
    directory("$root/windows/x64");
    file_put_contents("$root/$path", 'first');
    $hashes = assetHashes($root, ['windows']);
    ensure(array_keys($hashes) === [$path] && !assetHashes($root, ['linux']), 'Wrong target filter');
    file_put_contents("$root/$path", 'second');
    ensure($hashes !== assetHashes($root, ['windows']), 'Changed asset accepted');
    symlink("$root/$path", "$root/windows/x64/surface_plugin_alias.dll");
    refused(fn() => assetHashes($root, ['windows']), 'Invalid asset');
});
runFixture('JVM evidence', function () {
    $source = "  scenario(\"One\", test);\n  scenario(\"Two\", () -> start());";
    $log = "PASS One\nPASS Two\n5 calls, 5 completions, 0 failed scenarios\n";
    ensure(jvmCounts($log, $source) === ['calls' => 5, 'completions' => 5, 'scenarios' => 2], 'JVM evidence count');
    foreach ([
        str_replace('5 completions', '4 completions', $log),
        str_replace('0 failed', '1 failed', $log),
        str_replace('Two', 'One', $log),
        str_replace("PASS One\n", '', $log),
        $log . $log,
        $log . "FAIL Three\n",
    ] as $bad) {
        refused(fn() => jvmCounts($bad, $source));
    }
});
runFixture('JVM selection without emulator', function ($root) {
    $s = new RunnerFixture($root, ['nfc'], 'android', ['jvm']);
    runProfiles($s);
    $row = $s->report['tests']['profile/jvm-plugins'];
    ensure(
        $row['status'] === 'BLOCKED'
        && $row['level'] === 'unit/mock'
        && count($row['packages']) === 13
        && !in_array('admob', $row['packages'], true)
        && !array_diff(['secure-storage', 'biometrics'], $row['packages'])
        && !$s->commands,
        'Wrong JVM group or emulator use',
    );
});
runFixture('supplemental statuses', function ($root) {
    foreach (['N/A', 'PASS', 'BLOCKED', 'FAIL', 'NOT_RUN'] as $status) {
        $s = new RunnerFixture($root, ['nfc'], 'linux', ['additional']);
        $s->supplement = $status;
        runProfiles($s);
        $row = $s->report['tests']['profile/additional'];
        ensure(
            $row['status'] === ($status === 'NOT_RUN' ? 'FAIL' : $status)
            && $row['counts'] === [$status => 1]
            && $row['reportSha256'] === hash_file('sha256', "$s->out/profiles/additional/results.json"),
            'Wrong supplemental status',
        );
    }
});
runFixture('supplemental Apple sources', function ($root) {
    $s = new RunnerFixture($root, ['nfc'], 'ios', ['additional']);
    runProfiles($s);
    $cmd = $s->commands['additional'][0];
    ensure(
        $s->prepared === [["$s->work/additional-apple", ['nfc']]]
        && $cmd[array_search('--installed', $cmd, true) + 1] === "$s->work/additional-apple/vendor/surfacephp"
        && $cmd[array_search('--objc-prefix', $cmd, true) + 1] === "$s->work/prefix"
        && $s->report['tests']['profile/additional']['installation'] === ['verifiedFiles' => 4],
        'Incorrect installed Apple inputs',
    );
});
runFixture('scoped WebKit compositing', function ($root) {
    $previous = getenv('SURFACE_TEST_XVFB');
    try {
        foreach ([true, false] as $enabled) {
            putenv($enabled ? 'SURFACE_TEST_XVFB=/usr/bin/Xvfb' : 'SURFACE_TEST_XVFB');
            $s = new RunnerFixture($root, [], 'linux', ['web', 'frameworks']);
            foreach (['laravel', 'symfony'] as $name) {
                directory("$s->work/web/$name/vendor");
                touch("$s->work/web/$name/vendor/autoload.php");
            }
            runProfiles($s);
            ensure(
                array_keys($s->commands) === ['web', 'hybrid', 'web-plugins', 'frameworks-http', 'frameworks-ui'],
                'Wrong web profile',
            );
            foreach ($s->commands as $name => [, $env]) {
                $window = $enabled && in_array($name, ['web', 'hybrid', 'frameworks-ui'], true);
                ensure(
                    ($env['WEBKIT_DISABLE_DMABUF_RENDERER'] ?? null) === ($window ? '1' : null)
                    && ($env['GSK_RENDERER'] ?? null) === ($window ? 'cairo' : null),
                    "Unscoped renderer: $name",
                );
            }
        }
    } finally {
        putenv($previous === false ? 'SURFACE_TEST_XVFB' : "SURFACE_TEST_XVFB=$previous");
    }
});
runFixture('separate Android emulators', function ($root) {
    $s = new RunnerFixture($root, ['editor', 'clipboard'], 'android');
    runProfiles($s);
    $runs = array_filter($s->commands, fn($call) => in_array('--case', $call[0], true));
    ensure(count($runs) === 2, 'Expected two private emulators');
    foreach (['features', 'actions'] as $case) {
        [$cmd, $env] = $runs["android-plugins-$case"];
        ensure(
            array_slice($cmd, -2) === ['--case', $case]
            && $env['SURFACE_ANDROID_SMALL_DISPLAY'] === '1'
            && $env['SURFACE_ANDROID_TEST_WORK'] === "$s->work/avd-android-plugins-$case"
            && $cmd[array_search('--provider', $cmd, true) + 1] === "$s->work/android-plugins-provider.apk",
            'Wrong isolated case',
        );
    }
});
runFixture('independent Device and pairing results', function () {
    foreach ([[0, 0], [1, 0], [0, 1], [-15, 1]] as [$device, $pair]) {
        $order = [];
        $result = pairedResults(function () use ($device, &$order) {
            $order[] = 'device';
            return $device;
        }, function () use ($pair, &$order) {
            $order[] = 'pair';
            return $pair;
        });
        ensure($result === (int) ($device || $pair) && $order === ['device', 'pair'], 'Skipped probe');
    }
    ensure(pairedResults(null, fn() => 0) === 0, 'Unexpected standalone test');
});
runFixture('release instructions', function () {
    [$start, $update, $demo, $quick, $cli, $apple] = kitExamples(
        ROOT . '/scripts/local-kit/START-HERE.md',
        ROOT . '/docs/migration-1.0.md',
    );
    ensure(
        str_contains($start, 'install-only')
        && str_contains($update, 'update --rollback')
        && str_contains($demo, 'device-linux-x64.zip')
        && count(explode("\n", $quick)) === 4
        && str_contains($cli, 'install-linux-x64.txt')
        && substr_count($apple, '--report') === 2,
        'Incomplete instructions',
    );
});
runFixture('Windows release assets', function ($root) {
    $sdk = "$root/Installed SDK";
    mkdir($sdk);
    for ($i = 0; $i < 23; ++$i) {
        $name = "windows/x64/surface_plugin_example_$i.dll";
        $file = "$root/" . str_replace('/', '-', $name);
        file_put_contents($file, "library $i");
        $pins[$name] = hash_file('sha256', $file);
    }
    $manifest = "$sdk/plugin-assets.json";
    writeJson($manifest, $pins);
    $check = fn() => windowsReleaseAssets($sdk, $root);
    $assets = $check();
    foreach ($pins as $path => $sha) {
        ensure($assets[basename($path)][1] === $sha, 'Wrong Windows companion');
    }
    $extra = "$root/windows-x64-surface_plugin_unknown.dll";
    touch($extra);
    refused($check);
    unlink($extra);
    file_put_contents($file, 'changed');
    refused($check);
    unlink($file);
    file_put_contents("$root/target", 'library 22');
    symlink("$root/target", $file);
    refused($check);
    unset($pins[$name]);
    writeJson($manifest, $pins);
    refused($check);
    writeJson($manifest, $pins + ['../other.dll' => str_repeat('a', 64)]);
    refused($check);
});
runFixture('kit version pins', function ($root) {
    $folder = "$root/catalog";
    directory($folder);
    directory("$root/studio");
    $versions = ['surfacephp/nfc' => '1.0.1', 'surfacephp/dev-client' => '1.0.0-rc.2'];
    writeJson("$folder/catalog.json", [
        'sdk' => '1.1.0',
        'packages' => array_map(fn($version) => compact('version'), $versions),
    ]);
    file_put_contents("$root/studio/studio-version", "1.1.0\n");
    file_put_contents("$root/studio/studio-revision", str_repeat('a', 40));
    $pins = [
        'sdk' => '1.1.0',
        'studio' => '1.1.0',
        'studioBase' => str_repeat('a', 40),
        'dev-client' => '1.0.0-rc.2',
        'plugins' => ['nfc' => '1.0.1'],
        'catalogSha256' => hash_file('sha256', "$folder/catalog.json"),
        'platforms' => ['linux-x64' => ['url' => 'surface-sdk-linux-x64.zip', 'sha256' => str_repeat('b', 64)]],
    ];
    $check = function (bool $extra = false) use ($root, $folder, &$pins) {
        writeJson("$root/versions.json", $pins);
        return kitVersions($folder, readJson("$folder/catalog.json"), $root, str_repeat('b', 64), $extra);
    };
    ensure($check()['studioVersion'] === '1.1.0', 'Wrong legacy Studio version');
    $pins['studio'] = '1.0.2';
    refused($check, 'Studio');
    file_put_contents("$root/studio/component-version", '1.0.2');
    ensure($check()['studioVersion'] === '1.0.2', 'Wrong Studio version');
    $pins['plugins']['nfc'] = '1.1.0';
    refused($check);
    $pins['packages'] = $versions;
    ensure(isset($check(true)['versionsSha256']), 'Missing supplemental pin');
    unset($pins['packages']['surfacephp/nfc']);
    refused(fn() => $check(true));
    file_put_contents("$folder/catalog.json", "\n", FILE_APPEND);
    refused(fn() => $check(true), 'Catalog pin');
});
runFixture('installed launchers', function ($root) {
    foreach ([false, true] as $changed) {
        $s = new RunnerFixture($root, [], 'linux', ['pairing']);
        $go = readJson(ROOT . '/apps/surface-go/composer.json');
        $s->report['version'] = $go->provide->{'surfacephp/surface'};
        $names = [];
        foreach ($go->require as $key => $version) {
            if (str_starts_with($key, 'surfacephp/')) {
                $names[] = basename($key);
                $s->catalog[$key] = ["$s->work/catalog", (object) compact('version')];
            }
        }
        $s->catalog['surfacephp/battery'] = ["$s->work/catalog", (object) ['version' => '1.0.0-rc.1']];
        $launcher = "$s->work/Launcher";
        $version = '1.2.3-rc.4';
        $archive = "$s->work/catalog/packages/dev-client-$version.zip";
        directory(dirname($archive));
        fixtureArchive($archive, ['src/DevClient.php' => 'fixture']);
        $s->catalog['surfacephp/dev-client'] = [
            "$s->work/catalog",
            (object) ['version' => $version, 'sha256' => hash_file('sha256', $archive)],
        ];
        directory("$launcher/.surface/local/packages");
        copy($archive, "$launcher/.surface/local/packages/" . basename($archive));
        directory("$launcher/vendor/composer");
        foreach (['composer.lock', 'vendor/composer/installed.json'] as $file) {
            writeJson("$launcher/$file", ['packages' => [['name' => 'surfacephp/dev-client', 'version' => $version]]]);
        }
        $file = "$launcher/vendor/surfacephp/dev-client/src/DevClient.php";
        directory(dirname($file));
        file_put_contents($file, $changed ? 'changed' : 'fixture');
        runProfiles($s);
        if ($changed) {
            ensure($s->report['tests']['profile/preview-standalone']['status'] === 'FAIL', 'Changed launcher accepted');
            continue;
        }
        ensure(
            $s->prepared === [["$s->work/Go", $names]] && $s->report['counts'] === ['PASS' => 4],
            'Invalid Go installation',
        );
        foreach ([
            'builtin-codes' => "$s->sdk/sdk/autoload.php",
            'builtin-connection' => $s->sdk,
            'standalone-codes' => $file,
            'standalone-connection' => $file,
            'go-launcher' => "$s->work/Go/tests/launcher.php",
        ] as $step => $last) {
            ensure(array_slice($s->commands[$step][0], -1) === [$last], "Wrong launcher: $step");
        }
    }
});
runFixture('portable Apple inputs', function ($root) {
    foreach (['scripts', 'checks', 'platform/apple/plugins', 'catalog/packages'] as $dir) {
        directory("$root/$dir");
    }
    foreach (['build.php', 'cli.php'] as $file) {
        copy(ROOT . "/scripts/$file", "$root/scripts/$file");
    }
    foreach (['SurfaceApplePlugin.h', 'SurfaceApplePlugin.m'] as $file) {
        copy(IOS_PROBE_COMMON . "/$file", "$root/platform/apple/plugins/$file");
    }
    foreach ([
        'apple-probe-sources.php',
        'process.php',
        'ios-simulator.php',
        'ios-probes.php',
        'ios-probes.m',
        'macos-probes.php',
        'macos-probes.m',
    ] as $file) {
        copy(__DIR__ . "/$file", "$root/checks/$file");
    }
    $version = '1.0.0-rc.1';
    foreach (array_unique([...IOS_PROBES, ...MAC_PROBES]) as $slug) {
        $name = "surfacephp/$slug";
        $archive = "$root/catalog/packages/$slug-$version.zip";
        $items = ['composer.json' => json_encode(compact('name', 'version'), JSON_THROW_ON_ERROR)];
        foreach (['native/apple-mobile/Plugin.m', 'native/macos/plugin.m', 'native/macos/build.sh'] as $file) {
            $items[$file] = '#define PLUGIN_ID "' . str_replace('-', '_', $slug) . '"' . "\n";
        }
        fixtureArchive($archive, $items);
        $packages[$name] = ['version' => $version, 'sha256' => hash_file('sha256', $archive)];
        $plugins[$slug] = $version;
    }
    $index = "$root/catalog/catalog.json";
    writeJson($index, ['sdk' => $version, 'schema' => 1, 'packages' => $packages]);
    writeJson("$root/versions.json", [
        'sdk' => $version,
        'catalogSha256' => hash_file('sha256', $index),
        'plugins' => $plugins,
    ]);
    $check = function ($target, $expected) use ($root) {
        $path = "$root/$target-$expected.json";
        [$code, , $err] = testProcess(
            [PHP_BINARY, "$root/checks/$target-probes.php", '--check-sources', '--report', $path],
            30,
            $root,
            check: false,
        );
        ensure($code === $expected, $err);
        $report = readJson($path);
        ensure(
            !$report->commands && $report->level === 'analysis' && $report->status === ($code ? 'FAIL' : 'PASS'),
            'Wrong analysis state',
        );
        return $report;
    };
    foreach (['ios' => IOS_PROBES, 'macos' => MAC_PROBES] as $target => $names) {
        ensure(array_keys((array) $check($target, 0)->source->packages) === $names, 'Incorrect Apple inputs');
    }
    file_put_contents("$root/catalog/packages/network-$version.zip", 'unexpected', FILE_APPEND);
    ensure(str_contains($check('macos', 1)->reason, 'network'), 'Wrong damaged package');
    file_put_contents($index, ' ', FILE_APPEND);
    ensure(str_contains($check('ios', 1)->reason, 'SHA-256'), 'Damaged catalog accepted');
});
runFixture('exit codes', function ($root) {
    ensure(
        new RunnerFixture($root)->execute() === 0 && new RunnerFixture($root, [])->execute() === 1,
        'Wrong profile exit code',
    );
});
$count = fixtureCount();
ensure($count === 30, 'Incomplete acceptance self-test suite');
echo "$count acceptance runner tests passed\n";

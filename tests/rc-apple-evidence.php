<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-support.php';
require_once ROOT . '/scripts/rc-evidence.php';

function rcAppleFixture(string $work): object
{
    $root = realpath(ROOT);
    $device = '01234567-1234-1234-1234-123456789abc';
    $data = [
        'host' => 'Darwin fixture arm64',
        'status' => 'PASS',
        'source' => ['directory' => "$root/plugins"],
        'level' => 'emulator',
        'packages' => IOS_PROBES,
        'created' => $device,
        'deleted' => $device,
        'xcode' => 'Xcode 16.4',
        'model' => 'model.iPhone-16',
        'runtime' => 'com.apple.CoreSimulator.SimRuntime.iOS-18-5',
        'sdk' => '18.5',
        'commands' => [['xcrun', '--sdk', 'iphonesimulator', '--show-sdk-version']],
    ];
    $sources = iosInputs("$root/plugins", $data);
    $sim = static function (...$args) use (&$data) {
        $data['commands'][] = ['xcrun', 'simctl', ...$args];
    };
    $sim('list', 'runtimes', '-j');
    $run = static function (array $cmd) use (&$data, $work): string {
        $data['commands'][] = $cmd;
        if ($cmd[0] === '/usr/bin/derq') {
            $xml = file_get_contents($cmd[5]);
            $doc = new DOMDocument();
            ensure(
                $doc->loadXML($xml, LIBXML_NONET)
                && substr_count($xml, 'SURFACEDEV.dev.surfacephp.probes') === 2
                && str_contains($xml, '<key>application-identifier</key>')
                && str_contains($xml, '<key>keychain-access-groups</key>'),
                'Wrong probe keychain entitlements',
            );
            file_put_contents($cmd[7], 'fixture DER');
        }
        if (in_array('clang', $cmd, true)) {
            $flags = array_chunk(array_slice($cmd, -18, 16), 2);
            ensure(
                $cmd[5] === 'arm64-apple-ios17.0-simulator'
                && array_column($flags, 0) === array_fill(0, 8, '-Xlinker')
                && array_column($flags, 1) === [
                    '-sectcreate',
                    '__TEXT',
                    '__entitlements',
                    "$work/probe.plist",
                    '-sectcreate',
                    '__TEXT',
                    '__ents_der',
                    "$work/probe.der",
                ],
                'Wrong linker layout',
            );
            file_put_contents(end($cmd), probeKeychain() . 'fixture DER');
        }
        return in_array('vtool', $cmd, true) ? " platform IOSSIMULATOR\n minos 17.0" : '/mock';
    };
    $data['build'] = iosProbeBuild($work, $sources, '18.5', $run, 'arm64');
    $bundle = "$work/Probe.app";
    $data['executable'] = hash_file('sha256', "$bundle/Probe");
    $info = rcIosInfo(file_get_contents("$bundle/Info.plist"));
    ensure(
        $info['CFBundleSupportedPlatforms'] === ['iPhoneSimulator'] && $info['DTSDKName'] === 'iphonesimulator18.5',
        'Wrong simulator platform or SDK',
    );
    $sim('create', 'Surface-Test', $data['model'], $data['runtime']);
    $sim('bootstatus', $device, '-b');
    $sim('install', $device, $bundle);
    $sim('get_app_container', $device, IOS_PROBE_ID, 'app');
    foreach (['grant', 'revoke', 'grant-again'] as $i => $stage) {
        $sim('privacy', $device, $stage === 'revoke' ? 'revoke' : 'grant', 'location', IOS_PROBE_ID);
        if ($stage !== 'revoke') {
            $sim('location', $device, 'set', '52.5200,13.4050');
        }
        $sim('launch', $device, IOS_PROBE_ID, $stage);
        $data['launches'][$stage] = [['exit' => 0, 'pid' => 1000 + $i]];
        $sim('get_app_container', $device, IOS_PROBE_ID, 'data');
        $sim('terminate', $device, IOS_PROBE_ID);
        $data['stages'][$stage] = 'PASS';
    }
    $sim('shutdown', $device);
    $sim('delete', $device);
    $data['seconds'] = array_fill(0, count($data['commands']), 1);
    return json_decode(json_encode($data, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
}

function rcTestMac(): void
{
    $plugins = realpath(ROOT . '/plugins');
    $mac = (object) [
        'host' => 'Darwin fixture arm64',
        'status' => 'PASS',
        'source' => (object) ['directory' => $plugins],
        'level' => 'runtime/ABI',
        'compiler' => 'Apple clang version 17',
        'probeSha256' => str_repeat('f', 64),
        'inputs' => new stdClass(),
        'cases' => new stdClass(),
    ];
    foreach (['macos-probes.php', 'macos-probes.m', 'apple-probe-sources.php'] as $name) {
        $mac->inputs->$name = hash_file('sha256', __DIR__ . "/$name");
    }
    foreach (MAC_PROBES as $slug) {
        $id = str_replace('-', '_', $slug);
        $lib = "/scratch/libsurface_plugin_$id.dylib";
        $case = (object) [
            'status' => 'PASS',
            'sources' => (object) macInputs($plugins, $slug),
            'librarySha256' => hash('sha256', $lib),
            'commands' => [['codesign', '--verify', '--strict', $lib]],
            'observations' => new stdClass(),
        ];
        $stages = ['abi'];
        if ($slug === 'secure-storage') {
            $case->testService = 'dev.surfacephp.probe.' . str_repeat('a', 32) . '.surface.secure-storage';
            array_push($stages, 'create', 'isolated', 'read', 'cleanup');
        }
        foreach ($stages as $stage) {
            $case->commands[] = ['/scratch/probe', $lib, $id, $stage];
            $case->observations->$stage = 'PASS 3 operations, 3 handles, 14 replies freed';
        }
        $mac->cases->$slug = $case;
    }
    ensure(
        rcApple($mac, 'macos')['abi'] === ['operations' => 33, 'handles' => 33, 'replies' => 154],
        'Wrong ABI totals',
    );
    $bad = fn() => json_decode(json_encode($mac, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
    $copy = $bad();
    unset($copy->cases->{'secure-storage'}->observations->cleanup);
    rcRefuse(fn() => rcApple($copy, 'macos'), 'Missing macOS observation');
    $copy = $bad();
    $copy->cases->camera->commands[1][1] = '/other/camera.dylib';
    rcRefuse(fn() => rcApple($copy, 'macos'), 'Unexpected macOS probe');
    $copy = $bad();
    $copy->cases->files->observations->abi = 'PASS 3 operations, 3 handles, 2 replies freed';
    rcRefuse(fn() => rcApple($copy, 'macos'), 'Impossible ABI counters');
    $copy = $bad();
    $sources = $copy->cases->camera->sources;
    $sources->{array_key_first((array) $sources)} = str_repeat('a', 64);
    rcRefuse(fn() => rcApple($copy, 'macos'), 'Different Apple probe inputs');
}

function rcTestIos(): void
{
    $ios = rcAppleFixture(workspace('Simulator, test '));
    ensure(rcApple($ios, 'ios')['level'] === 'emulator/ABI', 'Wrong runtime level');
    foreach ([
        'deleted' => 'different',
        'runtime' => 'com.apple.CoreSimulator.SimRuntime.iOS-18-6',
        'level' => 'analysis',
    ] as $key => $value) {
        rcRefuse(fn() => rcApple(rcChange($ios, [$key => $value]), 'ios'));
    }
    foreach (['revoke', '__ents_der', '__entitlements', '--sign'] as $argument) {
        $changed = clone $ios;
        $i = array_find_key($changed->commands, fn($cmd) => in_array($argument, $cmd, true));
        $j = array_search($argument, $changed->commands[$i], true);
        if ($argument === '--sign') {
            array_splice($changed->commands[$i], -1, 0, ['--entitlements', '/scratch/probe.plist']);
        } else {
            $changed->commands[$i][$j] = 'grant';
        }
        rcRefuse(fn() => rcApple($changed, 'ios'));
    }
    foreach ([
        'platform' => 'IOS',
        'xml' => str_repeat('a', 64),
        'executable' => str_repeat('a', 64),
    ] as $key => $value) {
        $changed = rcChange($ios, ['build' => rcChange($ios->build, [$key => $value])]);
        rcRefuse(fn() => rcApple($changed, 'ios'), 'Unexpected simulator binary');
    }
    $attempts = &$ios->launches->grant;
    array_unshift($attempts, (object) ['exit' => 1, 'denied' => true]);
    ensure(rcApple($ios, 'ios')['launches']->grant === $attempts, 'Missing retry');
    $attempts[0]->denied = false;
    rcRefuse(fn() => rcApple($ios, 'ios'), 'Unverified simulator launch');
    array_shift($attempts);
    $attempts[0]->pid = 0;
    rcRefuse(fn() => rcApple($ios, 'ios'), 'Unverified simulator launch');
}

function rcTestSimulator(): void
{
    $device = '01234567-1234-1234-1234-123456789abc';
    $app = IOS_PROBE_ID;
    $diagnose = fn($cmd, $seconds, $check) => [
        0,
        'Launch failed. RBSRequestErrorDomain: 5 job spawn failed. private child token',
    ];
    ensure(
        simulatorDiagnostics($device, $app, $diagnose) === [
            'available' => true,
            'categories' => ['launch failed', 'job spawn failed'],
            'errors' => ['RBSRequestErrorDomain: 5'],
        ],
        'Unexpected diagnostic content',
    );
    rcRefuse(fn() => simulatorDiagnostics('booted', $app, $diagnose));
    rcRefuse(fn() => simulatorDiagnostics($device, 'unknown', $diagnose));
    ensure(
        simulatorDiagnostics($device, $app, fn($cmd, $seconds, $check) => throw new RuntimeException('Timeout')) === [
            'available' => false,
        ],
        'Invalid timeout report',
    );
    foreach (['18-5', '18-6', '26-2', '16-4'] as $version) {
        $ids[] = $key = "com.apple.CoreSimulator.SimRuntime.iOS-$version";
        $runtimes[] = (object) [
            'identifier' => $key,
            'isAvailable' => $version !== '18-5',
            'supportedDeviceTypes' => [
                (object) ['name' => 'iPad Pro', 'identifier' => 'tablet'],
                (object) ['name' => 'iPhone 16', 'identifier' => 'phone'],
            ],
        ];
        $devices[$key] = [
            ['name' => 'iPhone 15', 'udid' => 'disabled', 'isAvailable' => false],
            ['name' => 'iPhone 16', 'udid' => "phone-$version", 'isAvailable' => true],
            ['name' => 'iPad Pro', 'udid' => "pad-$version", 'isAvailable' => true],
        ];
    }
    ensure(
        iosRuntime(array_reverse($ids), '18.5') === $ids[0]
        && iosRuntime($ids, '26.2.1') === $ids[2]
        && iosRuntime(array_slice($ids, 1), '18.5') === $ids[1]
        && iosPhone($runtimes, '18.5') === ['phone', $ids[1]],
        'Wrong runtime',
    );
    $runtimes[0]->isAvailable = true;
    ensure(iosPhone($runtimes, '18.5') === ['phone', $ids[0]], 'Preferred runtime ignored');
    rcRefuse(fn() => iosRuntime(array_slice($ids, 2), '18.5'));
    rcRefuse(fn() => iosRuntime($ids, '16.4 beta'));
    $work = workspace('xcrun');
    file_put_contents(
        "$work/xcrun",
        "#!/bin/sh\n[ \"\$*\" = '--sdk iphonesimulator --show-sdk-version' ] || exit 71\necho 18.5\n",
    );
    chmod("$work/xcrun", 0700);
    writeJson("$work/devices.json", $devices);
    $code = 'require $argv[1]; $list = readJson($argv[2]); echo simulator($list), " ", simulator($list, "iPad");';
    $out = testProcess([PHP_BINARY, '-r', $code, __DIR__ . '/simulator.php', "$work/devices.json"], 20, env: [
        'PATH' => $work . ':' . getenv('PATH'),
    ] + getenv())[1];
    ensure($out === 'phone-18-5 pad-18-5', 'Unexpected simulator selection');
    $message = '(domain=FBSOpenApplicationServiceErrorDomain, code=1): The request was denied by service delegate (SBMainWorkspace)';
    $denied = [1, '', $message];
    $waits = $attempts = $calls = [];
    $wait = static function ($delay) use (&$waits) {
        $waits[] = $delay;
    };
    $run = static function ($cmd, $seconds, $check) use (&$calls, &$responses) {
        $calls[] = $cmd;
        ensure($seconds === 300 && !$check, 'Incorrect launch options');
        $response = array_shift($responses);
        if ($response === null) {
            throw new RuntimeException('Timeout');
        }
        return $response;
    };
    $responses = [$denied, [0, "$app: 524\n", '']];
    ensure(
        iosLaunch($device, $app, ['grant'], $attempts, $run, $wait) === 524
        && $waits === [2]
        && $calls === array_fill(0, 2, ['xcrun', 'simctl', 'launch', $device, $app, 'grant'])
        && $attempts === [['exit' => 1, 'denied' => true], ['exit' => 0, 'pid' => 524]],
        'Incorrect launch retry',
    );
    $calls = $waits = [];
    $responses = array_fill(0, 5, $denied);
    rcRefuse(fn() => iosLaunch($device, $app, [], $attempts, $run, $wait), 'Launch failed');
    ensure(count($calls) === 5 && $waits === [2, 4, 8, 16], 'Unbounded retry');
    foreach ([
        null,
        [1, '', 'Missing application'],
        [1, 'pid', $message],
        [1, '', str_replace('code=1', 'code=10', $message)],
        [0, "$app: 0", ''],
        [0, 'another: 543', ''],
    ] as $response) {
        $calls = $waits = [];
        $responses = [$response];
        rcRefuse(fn() => iosLaunch($device, $app, [], $attempts, $run, $wait));
        ensure(count($calls) === 1 && !$waits, 'Retried ambiguous launch');
    }
    rcRefuse(fn() => iosLaunch('booted', $app, [], $attempts, $run, $wait));
    rcRefuse(fn() => iosLaunch($device, 'other.app', [], $attempts, $run, $wait));
}

if (realpath($argv[0]) === __FILE__) {
    rcTestMac();
    rcTestIos();
    rcTestSimulator();
    echo "PASS: synthetic Apple ABI, simulator lifecycle, signature, privacy, retries and metadata\n";
}

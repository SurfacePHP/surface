<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-support.php';
require_once ROOT . '/scripts/rc-ios.php';

// Synthetic Mach-O and PNG headers test the verifier only. No simulator is started.
function iosHeader(int $number, int $platform = 7): string
{
    return (
        pack('V*', 0xfeedfacf, 0x0100000c, 0, 2, 2, 48, 0, 0, 0x1b, 24)
        . pack('N4', 0, 0, 0, $number)
        . pack('V*', 0x32, 24, $platform, 0, 0, 0)
    );
}

function iosArchiveFixture(string $out, object $pins, bool $go): string
{
    $name = $go ? 'go' : 'counter';
    $version = explode('-', $pins->go)[0];
    $code = androidVersionCode($pins->go);
    $plist = <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <plist version="1.0"><dict>
        <key>CFBundleIdentifier</key><string>dev.surfacephp.$name</string>
        <key>CFBundleExecutable</key><string>surface</string>
        <key>DTPlatformVersion</key><string>18.5</string>
        <key>CFBundleVersion</key><string>$code</string>
        <key>CFBundleShortVersionString</key><string>$version</string>
        <key>CFBundleSupportedPlatforms</key><array><string>iPhoneSimulator</string></array>
        <key>UIDeviceFamily</key><array><integer>1</integer><integer>2</integer></array>
        </dict></plist>
        XML;
    $root = 'SurfacePHP.app/';
    $project = $root . RC_IOS_PROJECT;
    $source = ROOT . ($go ? '/apps/surface-go' : '/templates');
    $file = $out . ($go ? '/SurfaceGo.app.zip' : '/SurfacePHP.app.zip');
    $zip = new ZipArchive();
    ensure($zip->open($file, ZipArchive::CREATE | ZipArchive::EXCL) === true, 'Cannot create fixture bundle');
    $zip->addEmptyDir('SurfacePHP.app');
    $zip->addFromString($root . 'Info.plist', $plist);
    $zip->addFromString($root . 'surface', iosHeader($go ? 1 : 2));
    $zip->addFromString($root . '_CodeSignature/CodeResources', 'fixture');
    foreach (RC_MOBILE_RESOURCES as $key => $digest) {
        $zip->addFromString($root . $key, $digest);
    }
    $zip->addFile(ROOT . '/src/PreviewTransport.php', $root . RC_IOS_TRANSPORT);
    $zip->addFile(ROOT . '/src/PreviewConnection.php', $root . RC_IOS_CONNECTION);
    $zip->addFile("$source/app.php", $root . RC_IOS_LAUNCHER);
    if ($go) {
        foreach (['composer.json', 'composer.lock', 'Servers.php'] as $key) {
            $zip->addFile("$source/$key", $project . $key);
        }
        $zip->addFromString($project . 'vendor/surface-version.txt', "$pins->go\n");
        $zip->addFile("$source/composer.lock", $project . 'vendor/composer/installed.json');
        foreach (stockGoPackages((array) $pins->plugins) as $slug => $pin) {
            $plugin = ROOT . "/plugins/$slug";
            foreach (packageSources($plugin, readJson("$plugin/composer.json")) as $key => $path) {
                $zip->addFile($path, $project . "vendor/surfacephp/$slug/$key");
            }
        }
    }
    ensure($zip->close(), 'Cannot save fixture bundle');
    return hash_file('sha256', $file);
}

function iosScreenshotFixture(string $out, string $name): string
{
    $path = "$out/$name.png";
    file_put_contents($path, "\x89PNG\r\n\x1a\n\0\0\0\rIHDR" . pack('N2', 1179, 2556) . str_repeat($name, 600));
    return hash_file('sha256', $path);
}

function iosReportFixture(string $out, object $pins, array $go): object
{
    $build = androidVersionCode($pins->go);
    $original = ['PreviewTransport.php' => hash_file('sha256', ROOT . '/src/PreviewTransport.php')];
    $original['PreviewConnection.php'] = hash_file('sha256', ROOT . '/src/PreviewConnection.php');
    foreach (['app.php', 'Servers.php'] as $key) {
        $original[$key] = hash_file('sha256', ROOT . "/apps/surface-go/$key");
    }
    $installed = [
        'surface' => str_repeat('f', 64),
        'uuid' => $go['uuid'],
        RC_IOS_TRANSPORT => $original['PreviewTransport.php'],
        RC_IOS_CONNECTION => $original['PreviewConnection.php'],
    ];
    $results = [
        'device' => ['platform' => 'ios', 'family' => 'unix', 'architecture' => 'aarch64'],
        'camera' => false,
        'biometrics' => false,
        'nfc' => false,
        'text_to_speech' => false,
        'screenshots' => false,
        'network' => [
            'connected' => true,
            'transports' => [],
            'internet' => null,
            'validated' => null,
            'expensive' => false,
        ],
        'force_update' => ['installed' => $build, 'minimum' => 1, 'required' => false],
        'permissions' => ['permission' => 'camera', 'granted' => false, 'shouldShowRationale' => false],
        'ble' => 'disconnected',
        'shortcuts' => [],
        'background_tasks' => [],
    ];
    $plugins = compact('results', 'build')
    + [
        'pid' => 42,
        'operations' => RC_IOS_OPS,
        'classes' => rcIosClasses(),
        'installed' => $installed
            + [
                RC_IOS_PROBE => hash_file('sha256', ROOT . '/tests/runtime/ios-go/plugins.php'),
                RC_IOS_LAUNCHER => rcProbeLauncher(),
            ],
    ];
    foreach (['iPhone' => 'compact', 'iPad' => 'medium'] as $model => $size) {
        $device = '10000000-0000-0000-0000-' . bin2hex(random_bytes(6));
        $devices[] = ['udid' => $device, 'name' => "$model 16", 'isAvailable' => true];
        foreach (['connected' => 'Connected 1 ', 'reload' => 'Reloaded 2 '] as $stage => $text) {
            $screens[$stage] = ['text' => $text . $size, 'sha256' => iosScreenshotFixture($out, "$model-$stage")];
        }
        $delayUs = $model === 'iPad' ? 7_250_000 : 2_100_000;
        $pairing[$model] = compact('device', 'screens', 'delayUs')
        + ['unauthorized' => 401, 'pid' => 46, 'installed' => $installed + [RC_IOS_LAUNCHER => str_repeat('2', 64)]];
    }
    writeJson("$out/simulators.json", ['devices' => ['com.apple.CoreSimulator.SimRuntime.iOS-18-5' => $devices]]);
    $requests = array_map(static fn() => bin2hex(random_bytes(16)), array_flip(COMPONENT_REQUESTS));
    $components = [
        'pid' => 43,
        'device' => $pairing['iPhone']['device'],
        'screen' => iosScreenshotFixture($out, 'iPhone-components'),
        'installed' => $installed
            + [RC_IOS_LAUNCHER => hash_file('sha256', ROOT . '/tests/runtime/desktop-components/app.php')],
        'report' => expectedComponents('ios', 1, $requests),
    ];
    writeJson(
        "$out/ios-go.json",
        compact('plugins', 'original', 'pairing', 'components')
        + [
            'archive' => $go['archive'],
            'test' => hash_file('sha256', __DIR__ . '/ios-go.php'),
            'simulator' => hash_file('sha256', __DIR__ . '/simulator.php'),
            'launch' => hash_file('sha256', __DIR__ . '/ios-simulator.php'),
            'level' => 'emulator',
            'status' => 'PASS',
            'version' => $pins->go,
        ],
    );
    return readJson("$out/ios-go.json");
}

$out = workspace('ios-evidence');
$pins = readJson(ROOT . '/scripts/component-versions.json');
$uuid = '00000000-0000-0000-0000-000000000001';
ensure(rcIosUuid(iosHeader(1)) === $uuid, 'Unexpected binary identity');
foreach ([
    '',
    substr(iosHeader(1), 0, -1),
    iosHeader(1, 2),
    str_replace("\x1b", "\x1a", iosHeader(1)),
    str_replace(pack('V', 24), pack('V', 0), iosHeader(1)),
] as $bad) {
    rcRefuse(fn() => rcIosUuid($bad));
}
iosArchiveFixture($out, $pins, false);
$go = ['uuid' => $uuid, 'sdk' => '18.5', 'archive' => iosArchiveFixture($out, $pins, true)];
$report = iosReportFixture($out, $pins, $go);
$lines = [
    'iPad Connected 1 medium',
    '[Surface Go] INFO: tick response in 7.387s',
    '[Surface Go] INFO: Recovered preview poll with pending calls',
    '[Surface Go] INFO: snapshot response in 0.007s',
    '[Surface Go] INFO: event response in 0.001s',
    'iPad Reloaded 2 medium',
];
$trace = static fn(array $rows) => rcIosRecovery(
    implode("\r\n", array_map(static fn($line) => '2026-12-30T17:01:00.0000000Z ' . $line, $rows)),
    $report->pairing->iPad,
);
ensure($trace($lines) === ['pollMs' => 7387, 'replies' => 1], 'Wrong poll duration');
foreach (array_keys($lines) as $key) {
    rcRefuse(fn() => $trace(array_diff_key($lines, [$key => true])));
}
rcRefuse(fn() => $trace(array_replace($lines, [1 => '[Surface Go] INFO: tick response in 2.100s'])));
rcRefuse(fn() => $trace(array_replace($lines, [1 => '[Surface Go] INFO: tick response in 7.249s'])));
rcRefuse(fn() => $trace([...$lines, ...$lines]));
rcRefuse(fn() => $trace([$lines[0], $lines[1], $lines[4], $lines[2], $lines[3], $lines[5]]));
$smoke = [
    'ok' => true,
    'platform' => 'ios',
    'classCount' => 1,
    'animation' => true,
    'safeArea' => ['top' => 45, 'right' => 0, 'bottom' => 35, 'left' => 0],
];
writeJson("$out/ios-result.json", $smoke);
iosScreenshotFixture($out, 'ios');
iosScreenshotFixture($out, 'surface-go');
$resources = array_map(fn($digest) => hash('sha256', $digest), RC_MOBILE_RESOURCES);
rcRefuse(fn() => rcIosCheck($out), 'mobile resource');
$result = rcIosCheck($out, $resources);
ensure(
    count($result['go']['packages']) === 33
    && $result['go']['files'] > 500
    && count($result['operations']) === 12
    && $result['components']['packages'] === COMPONENT_PACKAGES
    && $result['components']['calls'] === 11,
    'Incomplete simulator verification',
);
$zip = new ZipArchive();
ensure($zip->open("$out/SurfaceGo.app.zip") === true, 'Cannot reopen fixture');
$zip->addFromString('SurfacePHP.app/' . RC_IOS_PROJECT . 'vendor/surfacephp/admob/composer.json', '{}');
ensure($zip->close(), 'Cannot change fixture');
rcRefuse(fn() => rcIosCheck($out, $resources), 'plugin sources');
foreach ([
    'plugins.operations.device' => 'other',
    'plugins.results.nfc' => 0,
    'plugins.classes.device' => 'Surface\\Native',
    'plugins.results.force_update.installed' => (float) androidVersionCode($pins->go),
    'plugins.installed.' . RC_IOS_PROBE => str_repeat('4', 64),
    'plugins.installed.' . RC_IOS_LAUNCHER => str_repeat('4', 64),
    'plugins.results.biometrics' => 0,
    'plugins.results.permissions.granted' => 1,
    'plugins.results.network.expensive' => 0,
    'plugins.results.force_update.required' => 0,
    'plugins.results.permissions.permission' => 'location',
    'plugins.installed.uuid' => '00000000-0000-0000-0000-000000000002',
    'plugins.results.network.connected' => 'true',
    'plugins.pid' => 46,
    'components.pid' => 42,
    'components.device' => $report->pairing->iPad->device,
    'components.screen' => $report->pairing->iPhone->screens->connected->sha256,
    'components.installed.' . RC_IOS_LAUNCHER => rcProbeLauncher(),
    'components.report.native.os' => 'macos',
    'components.report.native.rich' => '',
    'components.report.requests.write' => $report->components->report->requests->after,
    'components.report.dispatch' => [],
    'components.report.root.children' => [],
    'pairing.iPad.unauthorized' => 200,
    'pairing.iPhone.pid' => false,
    'pairing.iPad.device' => $report->pairing->iPhone->device,
    'pairing.iPhone.screens.reload.text' => 'Reloaded 1 compact',
    'pairing.iPad.screens.reload.sha256' => str_repeat('0', 64),
    'archive' => str_repeat('4', 64),
    'pairing.iPhone.installed.' . RC_IOS_TRANSPORT => str_repeat('0', 64),
    'pairing.iPad.installed.' . RC_IOS_CONNECTION => str_repeat('0', 64),
    'original.PreviewConnection.php' => str_repeat('0', 64),
    'pairing.iPad.delayUs' => 2_100_000,
    'pairing.iPhone.delayUs' => 0,
] as $path => $value) {
    $altered = readJson("$out/ios-go.json");
    $fields = preg_split('/\.(?!php$)/', $path);
    $field = array_pop($fields);
    $row = $altered;
    foreach ($fields as $key) {
        $row = $row->$key;
    }
    ensure(property_exists($row, $field), "Unknown mutation path: $path");
    $row->$field = $value;
    rcRefuse(fn() => rcIosObservations($out, $altered, $go, $pins));
}
copy("$out/iPad-connected.png", "$out/iPad-reload.png");
rcRefuse(fn() => rcIosObservations($out, $report, $go, $pins), 'reload evidence');
echo
    "PASS: synthetic simulator evidence, 33 packages, 12 operations, 11 component calls, altered observations and screenshots\n";

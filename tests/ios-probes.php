<?php

declare(strict_types=1);

require_once __DIR__ . '/apple-probe-sources.php';
require_once __DIR__ . '/ios-simulator.php';

const IOS_PROBES = [
    'background-tasks',
    'camera',
    'force-update',
    'location',
    'screenshots',
    'shortcuts',
    'biometrics',
    'device',
    'network',
    'secure-storage',
];

const IOS_PROBE_ID = 'dev.surfacephp.probes';

const IOS_PROBE_COMMON = ROOT . '/platform/apple/plugins';

function iosInputs(string $plugins, array &$report): array
{
    $common = realpath(IOS_PROBE_COMMON);
    $sources = ["$common/SurfaceApplePlugin.m", __DIR__ . '/ios-probes.m'];
    $files = [
        "$common/SurfaceApplePlugin.h",
        ...$sources,
        __FILE__,
        __DIR__ . '/apple-probe-sources.php',
        __DIR__ . '/ios-simulator.php',
    ];
    foreach (IOS_PROBES as $slug) {
        $native = "$plugins/$slug/native";
        $entry = "$native/apple-mobile/Plugin.m";
        appleSource($entry);
        $sources[] = $entry;
        array_push($files, $entry, ...glob("$native/*.h"), ...glob("$native/apple-mobile/*.h"));
        preg_match_all('/^#(?:include|import) "([^"]+)"/m', file_get_contents($entry), $headers);
        foreach ($headers[1] as $name) {
            if (!is_file("$native/apple-mobile/$name") && !is_file("$common/$name")) {
                throw new AppleProbeBlocked("$slug: missing $name");
            }
        }
    }
    foreach ($files as $file) {
        $report['inputSha256'][$file] = appleSource($file);
    }
    return $sources;
}

function probeMetadata(string $sdk): array
{
    return [
        'CFBundleIdentifier' => IOS_PROBE_ID,
        'CFBundleName' => 'Probe',
        'CFBundleVersion' => '17',
        'CFBundleShortVersionString' => '1.0',
        'CFBundleInfoDictionaryVersion' => '6.0',
        'CFBundleDisplayName' => 'Surface Probe',
        'CFBundlePackageType' => 'APPL',
        'CFBundleExecutable' => 'Probe',
        'CFBundleSupportedPlatforms' => ['iPhoneSimulator'],
        'LSRequiresIPhoneOS' => true,
        'DTPlatformName' => 'iphonesimulator',
        'DTPlatformVersion' => $sdk,
        'DTSDKName' => "iphonesimulator$sdk",
        'MinimumOSVersion' => '17.0',
        'UIDeviceFamily' => [1],
        'UILaunchScreen' => new stdClass(),
        'NSCameraUsageDescription' => 'Test camera availability',
        'NSFaceIDUsageDescription' => 'Test biometrics',
        'NSLocationWhenInUseUsageDescription' => 'Check a simulated location',
    ];
}

function probeEntitlements(string $xml, string $der): array
{
    $args = [];
    foreach (['__entitlements' => $xml, '__ents_der' => $der] as $section => $file) {
        foreach (['-sectcreate', '__TEXT', $section, $file] as $flag) {
            array_push($args, '-Xlinker', $flag);
        }
    }
    return $args;
}

// Write the same XML bytes on Linux (offline verification) and macOS (linker).
function probePlist(array $fields): string
{
    $encode = static function ($value) use (&$encode): string {
        if (is_string($value)) {
            return '<string>' . htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</string>';
        }
        if (is_int($value)) {
            return "<integer>$value</integer>";
        }
        if (is_bool($value)) {
            return $value ? '<true/>' : '<false/>';
        }
        if (is_array($value) && array_is_list($value)) {
            return '<array>' . implode('', array_map($encode, $value)) . '</array>';
        }
        $dict = (array) $value;
        ksort($dict);
        $xml = '<dict>';
        foreach ($dict as $key => $entry) {
            $xml .= '<key>' . htmlspecialchars($key, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</key>' . $encode($entry);
        }
        return $xml . '</dict>';
    };
    return (
        '<?xml version="1.0" encoding="UTF-8"?>'
        . "\n"
        . '<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">'
        . "\n"
        . '<plist version="1.0">'
        . $encode($fields)
        . "</plist>\n"
    );
}

function probeKeychain(): string
{
    $group = 'SURFACEDEV.' . IOS_PROBE_ID;
    return probePlist(['application-identifier' => $group, 'keychain-access-groups' => [$group]]);
}

function iosProbeBuild(string $work, array $sources, string $sdk, Closure $run, ?string $arch = null): array
{
    $app = "$work/Probe.app";
    mkdir($app, 0700);
    $xml = "$work/probe.plist";
    $der = "$work/probe.der";
    file_put_contents("$app/Info.plist", probePlist(probeMetadata($sdk)));
    file_put_contents($xml, probeKeychain());
    $run(['plutil', '-lint', "$app/Info.plist", $xml]);
    $run(['/usr/bin/derq', 'query', '-f', 'xml', '-i', $xml, '-o', $der, '--raw']);
    $binary = "$app/Probe";
    $arch ??= php_uname('m');
    $frameworks = [];
    foreach ([
        'UIKit',
        'CoreGraphics',
        'Foundation',
        'BackgroundTasks',
        'UserNotifications',
        'AVFoundation',
        'CoreLocation',
        'LocalAuthentication',
        'Network',
        'Security',
    ] as $framework) {
        array_push($frameworks, '-framework', $framework);
    }
    $xcrun = ['xcrun', '--sdk', 'iphonesimulator'];
    $root = $run([...$xcrun, '--show-sdk-path']);
    $run([
        ...$xcrun,
        'clang',
        '-target',
        "$arch-apple-ios17.0-simulator",
        '-isysroot',
        $root,
        '-fobjc-arc',
        '-fblocks',
        '-I',
        realpath(IOS_PROBE_COMMON),
        ...$sources,
        ...$frameworks,
        ...probeEntitlements($xml, $der),
        '-o',
        $binary,
    ]);
    $run(['codesign', '--force', '--sign', '-', $app]);
    $run(['codesign', '--verify', '--strict', $app]);
    $run(['xcrun', 'lipo', $binary, '-verify_arch', $arch]);
    $version = $run(['xcrun', 'vtool', '-show-build', $binary]);
    ensure((bool) preg_match('/^\s*platform\s+IOSSIMULATOR\s*$/m', $version), 'Probe not linked for simulator');
    $data = file_get_contents($binary);
    ensure(
        filesize($der) > 0
        && str_contains($data, file_get_contents($xml))
        && str_contains($data, file_get_contents($der)),
        'Missing embedded simulator entitlements',
    );
    return [
        'architecture' => $arch,
        'platform' => 'IOSSIMULATOR',
        'info' => appleSource("$app/Info.plist"),
        'xml' => appleSource($xml),
        'der' => appleSource($der),
        'executable' => appleSource($binary),
    ];
}

function iosPhone(array $runtimes, string $sdk): array
{
    $phones = [];
    foreach ($runtimes as $runtime) {
        foreach ($runtime->supportedDeviceTypes ?? [] as $model) {
            if (($runtime->isAvailable ?? false) && str_starts_with($model->name, 'iPhone ')) {
                $phones[$runtime->identifier] ??= $model->identifier;
            }
        }
    }
    $runtime = iosRuntime(array_keys($phones), $sdk);
    return [$phones[$runtime], $runtime];
}

function iosProbeExercise(string $work, array $sources, array &$report): void
{
    if (PHP_OS_FAMILY !== 'Darwin') {
        throw new AppleProbeBlocked('Native iOS probes require macOS with Xcode');
    }
    $run = static function (array $cmd, int $timeout = 90, bool $check = true) use (&$report): string {
        $report['commands'][] = $cmd;
        $start = hrtime(true);
        try {
            return trim(testProcess($cmd, $timeout, check: $check)[1]);
        } finally {
            $report['seconds'][] = round((hrtime(true) - $start) / 1e9, 3);
        }
    };
    $sim = static fn(array $args, int $timeout = 90, bool $check = true) => $run(
        ['xcrun', 'simctl', ...$args],
        $timeout,
        $check,
    );
    $sdk = $run(['xcrun', '--sdk', 'iphonesimulator', '--show-sdk-version']);
    $runtimes = json_decode($sim(['list', 'runtimes', '-j'], 240), flags: JSON_THROW_ON_ERROR)->runtimes;
    [$model, $runtime] = iosPhone($runtimes, $sdk);
    $report += compact('sdk', 'runtime', 'model') + ['xcode' => $run(['xcodebuild', '-version']), 'launches' => []];
    $report['build'] = iosProbeBuild($work, $sources, $sdk, $run);
    $device = $sim(['create', 'Surface-' . bin2hex(random_bytes(16)), $model, $runtime]);
    simulatorFixture($device, IOS_PROBE_ID);
    $report['created'] = $device;
    try {
        $sim(['bootstatus', $device, '-b'], 300);
        $sim(['install', $device, "$work/Probe.app"], 300);
        $installed = $sim(['get_app_container', $device, IOS_PROBE_ID, 'app']);
        $report['executable'] = appleSource("$installed/Probe");
        $metadata = $run(['plutil', '-convert', 'json', '-o', '-', "$installed/Info.plist"]);
        ensure(
            $report['executable'] === $report['build']['executable']
            && json_decode($metadata, flags: JSON_THROW_ON_ERROR) == (object) probeMetadata($sdk),
            'Wrong simulator installation',
        );
        foreach (['grant', 'revoke', 'grant-again'] as $stage) {
            $sim(['privacy', $device, $stage === 'revoke' ? 'revoke' : 'grant', 'location', IOS_PROBE_ID]);
            if ($stage !== 'revoke') {
                $sim(['location', $device, 'set', '52.5200,13.4050']);
            }
            $report['commands'][] = ['xcrun', 'simctl', 'launch', $device, IOS_PROBE_ID, $stage];
            $report['launches'][$stage] = [];
            $start = hrtime(true);
            try {
                iosLaunch($device, IOS_PROBE_ID, [$stage], $report['launches'][$stage]);
            } catch (RuntimeException $error) {
                $report['launchDiagnostic'] = simulatorDiagnostics($device, IOS_PROBE_ID);
                throw $error;
            } finally {
                $report['seconds'][] = round((hrtime(true) - $start) / 1e9, 3);
            }
            $file = $sim(['get_app_container', $device, IOS_PROBE_ID, 'data']) . "/Documents/$stage";
            $end = hrtime(true) + 100e9;
            while (!is_file($file)) {
                ensure(hrtime(true) < $end, "Timed out waiting for $stage");
                usleep(500000);
            }
            $report['stages'][$stage] = trim(file_get_contents($file));
            ensure($report['stages'][$stage] === 'PASS', "$stage: {$report['stages'][$stage]}");
            echo "$stage PASS\n";
            $sim(['terminate', $device, IOS_PROBE_ID]);
        }
    } finally {
        try {
            $sim(['shutdown', $device], check: false);
        } finally {
            $sim(['delete', $device]);
            $report['deleted'] = $device;
        }
    }
}

if (realpath($argv[0]) === __FILE__) {
    $args = options(['report', 'plugins'], ['check-sources']);
    ensure(!isset($args[0]), 'Unexpected positional argument');
    exit(appleProbe($args, IOS_PROBES, 'emulator', function ($plugins, $work, &$report) use ($args) {
        $report += ['packages' => IOS_PROBES, 'stages' => []];
        $sources = iosInputs($plugins, $report);
        if (!isset($args['check-sources'])) {
            iosProbeExercise($work, $sources, $report);
            foreach ($report['inputSha256'] as $path => $sha) {
                ensure(appleSource($path) === $sha, "Probe input changed during run: $path");
            }
        }
    }));
}

<?php

declare(strict_types=1);

require __DIR__ . '/support.php';
require __DIR__ . '/simulator.php';

function sim(string ...$args): string
{
    return trim(output(['xcrun', 'simctl', ...$args]));
}

function installGo(string $bundle, string $device): array
{
    run(['codesign', '--force', '--sign', '-', $bundle]);
    run(['codesign', '--verify', '--strict', $bundle]);
    sim('install', $device, $bundle);
    $installed = sim('get_app_container', $device, 'dev.surfacephp.go', 'app');
    $hashes = [];
    foreach (['surface', 'surface-app/app/project/app.php', 'surface-app/src/PreviewTransport.php'] as $path) {
        $hashes[$path] = hash_file('sha256', "$installed/$path");
        ensure($hashes[$path] === hash_file('sha256', "$bundle/$path"), "Different installed $path");
    }
    $uuid = output(['xcrun', 'dwarfdump', '--uuid', "$installed/surface"]);
    ensure((bool) preg_match('/^UUID: ([0-9a-f-]+) \((arm64|x86_64)\) /i', $uuid, $match), 'Missing Go UUID');
    $hashes['uuid'] = strtolower($match[1]);
    return $hashes;
}

function launchGo(string $device, string $result): array
{
    $data = sim('get_app_container', $device, 'dev.surfacephp.go', 'data');
    $path = "$data/Library/Application Support/SurfacePHP/$result";
    ensure(!file_exists($path), 'Unexpected prior test result in simulator');
    return [launchSimulator($device, 'dev.surfacephp.go'), $path];
}

function testPlugins(string $bundle, string $device): array
{
    $launcher = "$bundle/surface-app/app/project/app.php";
    $original = file_get_contents($launcher);
    $probe = <<<'APP'

        foreach ([
            ['device', 'info'], ['camera', 'isAvailable'], ['biometrics', 'isAvailable'],
            ['permissions', 'status', ['permission' => 'camera']], ['network', 'status'],
            ['force_update', 'check', ['minimum' => 1]], ['ble', 'state'], ['nfc', 'available'],
            ['text_to_speech', 'isSpeaking'], ['screenshots', 'isProtected'],
            ['background_tasks', 'drain'], ['shortcuts', 'ids'],
        ] as $check) {
            $saveResult = static function ($value) use ($check): void {
                file_put_contents(getenv('SURFACE_DATA_DIR').'/plugins.jsonl',
                    json_encode([$check[0], $check[1], $value], JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
            };
            \Surface\Native::request(...$check)->then($saveResult, static fn($error) => $saveResult($error->getMessage()));
        }
        APP;
    file_put_contents($launcher, $original . $probe);
    try {
        $installed = installGo($bundle, $device);
        [$pid, $file] = launchGo($device, 'plugins.jsonl');
        [$results, $operations] = until(
            function () use ($file) {
                $data = [];
                $methods = [];
                foreach (is_file($file) ? file($file) : [] as $line) {
                    if (str_ends_with($line, "\n")) {
                        [$name, $method, $value] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                        ensure(!array_key_exists($name, $data), "Duplicate simulator response: $name");
                        $data[$name] = $value;
                        $methods[$name] = $method;
                    }
                }
                return count($data) === 12 ? [$data, $methods] : null;
            },
            'Simulator plugin results',
            45,
        );
        $build = (int) output(['plutil', '-extract', 'CFBundleVersion', 'raw', "$bundle/Info.plist"]);
        ensure(
            $results['force_update'] == ['installed' => $build, 'minimum' => 1, 'required' => false],
            'Wrong update check',
        );
        ensure(
            $results['device']['platform'] === 'ios'
            && $results['ble'] === 'disconnected'
            && $results['background_tasks'] === []
            && $results['shortcuts'] === []
            && $results['permissions']['permission'] === 'camera'
            && is_bool($results['network']['connected']),
            'Invalid native responses',
        );
        foreach (['camera', 'biometrics', 'nfc', 'text_to_speech', 'screenshots'] as $key) {
            ensure(is_bool($results[$key]), $key);
        }
        sim('terminate', $device, 'dev.surfacephp.go');
        ensure(count(file($file)) === 12, 'Unexpected simulator response count');
        echo "iPhone: twelve native plugin operations verified\n";
        return compact('pid', 'installed', 'build', 'operations', 'results');
    } finally {
        file_put_contents($launcher, $original);
    }
}

function testPairing(string $bundle, string $device, string $model): array
{
    $dir = workspace('ios');
    $sdk = "$dir/sdk";
    mkdir($sdk);
    symlink(realpath(ROOT), "$sdk/sdk");
    symlink(PHP_BINARY, "$sdk/php.bin");
    foreach (['cli.php', 'preview-server.php', 'preview-worker.php', 'watch-project.php'] as $script) {
        copy(ROOT . "/scripts/$script", "$sdk/$script");
    }
    copy(ROOT . '/scripts/surface-cli.sh', "$sdk/surface");
    chmod("$sdk/surface", 0755);
    $project = "$dir/project";
    mkdir($project);
    $launcher = "$bundle/surface-app/app/project/app.php";
    $original = file_get_contents($launcher);
    $source = <<<'APP'
        <?php
        require getenv('SURFACE_AUTOLOAD');
        use Surface\{App, Nsh, Signal, Text};
        $count = new Signal(0, key: 'generation');
        $count->value++;
        // Exercise a worker restart longer than the input-event timeout.
        if ($count->value === 2) {
            usleep(2_100_000);
        }
        $os = new Signal('waiting', key: false);
        Nsh::call('Platform.info', [], static function ($info, $error) use ($os): void {
            $os->set($error ?? $info['os']);
        });
        App::run(static function () use ($count, $os) {
            $screen = App::screen();
            $label = 'Connected';
            if ($screen && $screen->safeArea['top'] > 0 && $os->get() === 'ios') {
                file_put_contents(__DIR__.'/result.tmp', "$label {$count->value} ".$screen->breakpoint());
            }
            return new Text('status', "$label {$count->value} ".$os->get(), class: 'text-xl p-4');
        });
        APP;
    file_put_contents("$project/app.php", $source);
    putenv('SURFACE_PREVIEW_TRACE=1');
    [$server, $url, $token, $pipes] = startPreview("$sdk/surface", $project);
    try {
        $app = file_get_contents(ROOT . '/apps/surface-go/app.php');
        $diagnostics = <<<'APP'
            $status->set($error->getMessage());
            $cause = $error->getPrevious() ?? $error;
            file_put_contents(getenv('SURFACE_DATA_DIR').'/pair-error.txt', json_encode([
                'exception' => $cause->getMessage(),
                'frames' => array_map(static fn($frame) => basename($frame['file'] ?? '').':'.($frame['line'] ?? 0),
                    array_slice($cause->getTrace(), 0, 8)),
                'http' => in_array('http', stream_get_wrappers()), 'fopen' => ini_get('allow_url_fopen'),
            ]));
            APP;
        $connect = <<<'APP'

            $manual->set(true);
            $address->set(getenv('GO_TEST_URL'));
            $token->set(getenv('GO_TEST_TOKEN'));
            Nsh::call('Platform.info', [], static function () use ($connect): void { $connect(); });
            APP;
        file_put_contents($launcher, str_replace('$status->set($error->getMessage());', $diagnostics, $app) . $connect);
        $installed = installGo($bundle, $device);
        $unauthorized = previewRequest($url, 'wrong')[0];
        ensure($unauthorized === 401, 'Unauthorized client accepted');
        putenv("SIMCTL_CHILD_GO_TEST_URL=$url");
        putenv("SIMCTL_CHILD_GO_TEST_TOKEN=$token");
        [$pid, $error] = launchGo($device, 'pair-error.txt');
        putenv('SIMCTL_CHILD_GO_TEST_URL');
        putenv('SIMCTL_CHILD_GO_TEST_TOKEN');
        $result = "$project/result.tmp";
        $screens = [];
        foreach (['connected' => 'Connected 1 ', 'reload' => 'Reloaded 2 '] as $label => $expected) {
            if ($label === 'reload') {
                file_put_contents("$project/update.tmp", str_replace('Connected', 'Reloaded', $source));
                rename("$project/update.tmp", "$project/app.php");
            }
            until(
                function () use ($result, $expected, $error, $token) {
                    if (is_file($error)) {
                        throw new RuntimeException(substr(
                            str_replace($token, '[redacted]', file_get_contents($error)),
                            0,
                            750,
                        ));
                    }
                    return is_file($result) && str_starts_with(file_get_contents($result), $expected);
                },
                $expected,
                45,
            );
            sleep(1);
            sim('io', $device, 'screenshot', "artifacts/$model-$label.png");
            $allowed = $model === 'iPhone' ? ['compact'] : ['medium', 'expanded', 'large'];
            $actual = file_get_contents($result);
            ensure(array_any($allowed, fn($size) => $actual === $expected . $size), $actual);
            $screens[$label] = [
                'text' => $actual,
                'sha256' => hash_file('sha256', "artifacts/$model-$label.png"),
            ];
            echo "$model $actual\n";
        }
        sim('terminate', $device, 'dev.surfacephp.go');
        return compact('device', 'installed', 'unauthorized', 'pid', 'screens');
    } finally {
        putenv('SIMCTL_CHILD_GO_TEST_URL');
        putenv('SIMCTL_CHILD_GO_TEST_TOKEN');
        stopTest($server);
        file_put_contents($launcher, $original);
    }
}

directory('artifacts');
$bundle = realpath($argv[1]);
ensure($bundle !== false && is_file("$bundle/surface"), 'Supply the extracted Go simulator bundle');
$version = "$bundle/surface-app/app/project/vendor/surface-version.txt";
$report = [
    'level' => 'emulator',
    'test' => hash_file('sha256', __FILE__),
    'simulator' => hash_file('sha256', __DIR__ . '/simulator.php'),
    'launch' => hash_file('sha256', __DIR__ . '/ios_simulator.py'),
    'version' => is_file($version) ? trim(file_get_contents($version)) : 'dev',
    'original' => [],
    'pairing' => [],
];
foreach (['app.php', 'Servers.php'] as $file) {
    $report['original'][$file] = hash_file('sha256', "$bundle/surface-app/app/project/$file");
}
$report['original']['PreviewTransport.php'] = hash_file('sha256', "$bundle/surface-app/src/PreviewTransport.php");
if (in_array('--candidate', $argv, true)) {
    ensure(in_array('--plugins', $argv, true), 'Candidate requires all plugin probes');
    foreach ($report['original'] as $name => $digest) {
        $folder = $name === 'PreviewTransport.php' ? 'src' : 'apps/surface-go';
        ensure($digest === hash_file('sha256', ROOT . "/$folder/$name"), "Stale Go source: $name");
    }
    $report['archive'] = hash_file('sha256', 'artifacts/SurfaceGo.app.zip');
} else {
    // A manually requested preview can use a runtime from a previous run.
    copy(ROOT . '/src/PreviewTransport.php', "$bundle/surface-app/src/PreviewTransport.php");
}
$devices = json_decode(sim('list', 'devices', 'available', '-j'), flags: JSON_THROW_ON_ERROR)->devices;
foreach (['iPhone', 'iPad'] as $model) {
    $device = simulator($devices, $model);
    try {
        sim('bootstatus', $device, '-b');
        if ($model === 'iPhone' && in_array('--plugins', $argv, true)) {
            $report['plugins'] = testPlugins($bundle, $device);
        }
        $report['pairing'][$model] = testPairing($bundle, $device, $model);
    } finally {
        sim('shutdown', $device);
    }
}
writeJson('artifacts/ios-go.json', $report + ['status' => 'PASS']);

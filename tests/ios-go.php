<?php

declare(strict_types=1);

require __DIR__ . '/support.php';
require __DIR__ . '/simulator.php';

function sim(string ...$args): string
{
    return trim(output(['xcrun', 'simctl', ...$args]));
}

function installGo(string $bundle, string $device): void
{
    run(['codesign', '--force', '--sign', '-', $bundle]);
    sim('install', $device, $bundle);
}

function launchGo(string $device): string
{
    launchSimulator($device, 'dev.surfacephp.go');
    return sim('get_app_container', $device, 'dev.surfacephp.go', 'data') . '/Library/Application Support/SurfacePHP';
}

function testPlugins(string $bundle, string $device): void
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
                    json_encode([$check[0], $value], JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
            };
            \Surface\Native::request(...$check)->then($saveResult, static fn($error) => $saveResult($error->getMessage()));
        }
        APP;
    file_put_contents($launcher, $original . $probe);
    try {
        installGo($bundle, $device);
        $file = launchGo($device) . '/plugins.jsonl';
        $results = until(
            function () use ($file) {
                $data = [];
                foreach (is_file($file) ? file($file) : [] as $line) {
                    if (str_ends_with($line, "\n")) {
                        [$name, $value] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                        $data[$name] = $value;
                    }
                }
                return count($data) === 12 ? $data : null;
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
    } finally {
        file_put_contents($launcher, $original);
    }
}

function testPairing(string $bundle, string $device, string $model): void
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
        $launcher = "$bundle/surface-app/app/project/app.php";
        copy(ROOT . '/src/PreviewTransport.php', "$bundle/surface-app/src/PreviewTransport.php");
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
        installGo($bundle, $device);
        ensure(previewRequest($url, 'wrong')[0] === 401, 'Unauthorized client accepted');
        putenv("SIMCTL_CHILD_GO_TEST_URL=$url");
        putenv("SIMCTL_CHILD_GO_TEST_TOKEN=$token");
        $error = launchGo($device) . '/pair-error.txt';
        $result = "$project/result.tmp";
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
            echo "$model $actual\n";
        }
    } finally {
        stopTest($server);
    }
}

directory('artifacts');
$devices = json_decode(sim('list', 'devices', 'available', '-j'), flags: JSON_THROW_ON_ERROR)->devices;
foreach (['iPhone', 'iPad'] as $model) {
    $device = simulator($devices, $model);
    try {
        sim('bootstatus', $device, '-b');
        if ($model === 'iPhone' && in_array('--plugins', $argv, true)) {
            testPlugins(realpath($argv[1]), $device);
        }
        testPairing(realpath($argv[1]), $device, $model);
    } finally {
        sim('shutdown', $device);
    }
}

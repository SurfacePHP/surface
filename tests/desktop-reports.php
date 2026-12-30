<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-support.php';
require_once ROOT . '/scripts/rc-desktop.php';

// Exercise the two sides of the report format against the actual Composer
// archives. These synthetic events are never accepted as hosted observations.
function desktopFixtureEvents(string $platform, int $pass): array
{
    $keys = [
        'device',
        'invalid-build',
        'invalid-task',
        'invalid-delay',
        'invalid-cancel',
        'invalid-pin',
        'restored',
        'schedule',
        'replace',
        'cancel',
        'cancel-again',
        'empty',
        'enqueue',
        'due',
        'consumed',
        ...($pass === 1 ? ['persist'] : []),
        'update-42',
        'update-43',
        'update-1',
        'write',
        'read',
        'idle',
        'stop',
        'still-idle',
        'ids',
        'take',
        'take-again',
        'pin-unavailable',
        'no-shortcut',
        'network-1',
        'access-1',
        'camera-1',
        'bio-1',
        'network-2',
        'access-2',
        'camera-2',
        'bio-2',
        'done-native',
        'written',
        'reset',
    ];
    foreach (['editor', 'rich', 'terminal', 'speech', 'photos', 'picker', 'push', 'thread'] as $key) {
        array_push($keys, $key, "done-$key");
    }
    return array_map(static fn($key) => [
        $key,
        true,
        match ($key) {
            'device' => $platform,
            'read' => hash('sha256', "fixture $pass"),
            'restored' => $pass === 1 ? [] : [391],
            'due' => [390],
            'update-42', 'update-1', 'camera-1', 'camera-2', 'bio-1', 'bio-2' => false,
            default => true,
        },
    ], $keys);
}

function desktopFixturePackages(string $root, string $catalog, string $name): array
{
    $index = readJson($catalog);
    $project = "$root/project";
    $entry = "$root/export/app.php";
    $cache = "$project/.surface/local/packages";
    directory($cache);
    directory("$project/vendor/composer");
    directory("$project/vendor/surfacephp");
    $pins = $rows = [];
    $selection = operationsSelection($name);
    foreach ($selection as $slug) {
        $package = "surfacephp/$slug";
        $version = $pins[$package] = $index->packages->$package->version;
        $file = "$slug-$version.zip";
        ensure(copy(dirname($catalog) . "/packages/$file", "$cache/$file"), 'Cannot copy test ZIP');
        rcUnpack("$cache/$file", "$project/vendor/$package", null, new RcStream());
        copyTree("$project/vendor/$package/src", "$root/export/vendor/$package/src");
        $rows[] = ['name' => $package, 'version' => $version];
    }
    writeJson("$project/composer.json", ['require' => $pins, 'provide' => ['surfacephp/surface' => $index->sdk]]);
    writeJson("$project/composer.lock", ['packages' => $rows]);
    writeJson("$project/vendor/composer/installed.json", ['packages' => $rows]);
    $read = static fn() => operationsPackages($project, $entry, $catalog, $selection);
    $result = $read();
    file_put_contents("$root/export/vendor/$package/src/extra.php", 'changed');
    rcRefuse($read, 'Changed exported files');
    unlink("$root/export/vendor/$package/src/extra.php");
    file_put_contents("$cache/$file", 'changed', FILE_APPEND);
    rcRefuse($read, 'Changed ZIP');
    return $result;
}

$work = workspace('desktop-reports');
$catalog = realpath($argv[1]) . '/catalog.json';
$digest = hash_file('sha256', $catalog);
$sdk = hash('sha256', 'test SDK');
foreach (['info', 'operations', 'components'] as $name) {
    $inventory = operationsInventory(dirname($catalog), $name, $digest);
    $packages = desktopFixturePackages("$work/$name", $catalog, $name);
    $metadata = [
        'id' => "dev.surfacephp.test.$name",
        'name' => 'Exported Probe',
        'version' => '1.2.3',
        'build' => 42,
        'development' => true,
    ];
    $input = (object) ['name' => $name, 'sdk' => $sdk, 'catalog' => $digest];
    $targets = $name === 'operations' ? ['windows-x64', 'macos-arm64'] : ['linux-x64', 'windows-x64', 'macos-arm64'];
    foreach ($targets as $target) {
        $hash = static function ($path) use ($target) {
            $hashes = rcSourceHashes(ROOT . "/$path", $target === 'windows-x64');
            return $hashes[array_key_last($hashes)];
        };
        $launches = [];
        foreach ([1, 2] as $pass) {
            $launch = ['pass' => $pass, 'exit' => 0];
            if ($name === 'info') {
                $out = "$work/$target-$pass";
                $home = "$work/$target";
                directory($out);
                directory($home);
                writeJson("$out/info.json", [
                    'ids' => ['one', 'two'],
                    'events' => [
                        'directory' => "$home/data",
                        'current' => ['info' => $metadata, 'display' => 'Exported Probe', 'label' => '1.2.3 (42)'],
                    ],
                ]);
                $launch['events'] = [];
                $launch += desktopInfoResult($out, $home, $pass, $hash('tests/runtime/desktop-info/app.php'));
            } elseif ($name === 'components') {
                $launch['events'] = [];
                $requests = array_map(static fn() => bin2hex(random_bytes(16)), array_flip(COMPONENT_REQUESTS));
                $launch['components'] = expectedComponents(explode('-', $target)[0], $pass, $requests);
            } else {
                $launch['events'] = desktopFixtureEvents(explode('-', $target)[0], $pass);
            }
            $launches[] = $launch;
        }
        $data = compact('target', 'sdk', 'packages', 'metadata', 'launches')
        + [
            'catalog' => $digest,
            'binary' => hash('sha256', $target),
            'exporter' => $hash('tests/desktop-export.ps1'),
            'fixture' => $hash("tests/runtime/desktop-$name/app.php"),
            'validator' => $hash('scripts/desktop-operations.php'),
        ];
        $report = json_decode(testReportJson($data), flags: JSON_THROW_ON_ERROR);
        $proof = operationsObservations($target, $input, $report, $inventory);
        if ($name === 'info') {
            ensure($proof['launches'] === 2 && !file_exists("$home/data/observed"), 'Incomplete app restart');
            $count = rejectInfoChanges($target, $input, $report, $inventory);
            ensure($count === 20, 'Incomplete metadata rejections');
        } elseif ($name === 'components') {
            ensure($proof['launches'] === 2 && $proof['components'][0]['views'] === 11, 'Missing component views');
            $count = rejectComponentChanges($target, $input, $report, $inventory);
            ensure($count === 29, 'Incomplete component rejections');
        } else {
            ensure($proof['observations'] === [56, 55] && $proof['packages'] === 16, 'Incomplete operations');
            $count = rejectOperationsChanges($target, $input, $report, $inventory);
            ensure($count === 152, 'Incomplete operations rejections');
        }
        echo "PASS fixture $target $name: $count altered reports rejected\n";
    }
}

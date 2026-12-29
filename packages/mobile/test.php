<?php

declare(strict_types=1);

require __DIR__ . '/../../tests/support.php';
require __DIR__ . '/check.php';
require_once ROOT . '/scripts/plugins.php';

$data = workspace('mobile-results');
$rejected = 0;
foreach ([1, 2] as $pass) {
    output([PHP_BINARY, __DIR__ . '/fixture.php', $argv[1]], null, [
        'SURFACE_AUTOLOAD' => ROOT . '/autoload.php',
        'SURFACE_DATA_DIR' => $data,
        'PROBE_PHASE' => (string) $pass,
    ] + getenv());
    $row = readJson("$data/probe-$pass.json");
    verifyMobile($row, 'android', $pass);
    ensure($pass === 1 || $row->opened === true, 'Wrong URL');
    $ios = clone $row;
    $ios->info = clone $row->info;
    $ios->info->version = '1.0';
    $ios->info->build = 1;
    $ios->battery = 'unavailable';
    $ios->review = 'storekit';
    $ios->sensors = (object) ['accelerometer' => false, 'gyroscope' => false];
    $ios->sample = 'unavailable';
    verifyMobile($ios, 'ios', $pass);
    $invalid = ['pass' => 0, 'battery' => 'unavailable', 'info' => null, 'directory' => null,
        'storage' => 'stale', 'qr' => 'wrong', 'error' => 'failed',
        'csv' => 'wrong', 'pdf' => 'wrong', 'route' => '', 'paths' => false, 'overlap' => [1730611800],
        'zone' => (object) ['id' => 'UTC', 'offsetSeconds' => 3600],
        'audio' => (object) ['state' => 'idle', 'granted' => true], 'pauseError' => 'busy',
        'geocoder' => 1, 'cancelGeo' => true, 'printing' => null, 'review' => 'storekit',
        'crop' => 'broken', 'sensors' => null, 'sample' => (object) ['x' => 1, 'y' => 0]];
    if ($pass === 2) {
        $invalid += ['opened' => false, 'urlError' => 'denied'];
    }
    foreach ($invalid + ['id' => 'stale', 'name' => '', 'version' => '1.0', 'build' => '71', 'development' => 1]
        as $key => $value) {
        $bad = clone $row;
        if (array_key_exists($key, $invalid)) {
            $bad->$key = $value;
        } else {
            $bad->info = clone $row->info;
            $bad->info->$key = $value;
        }
        try {
            verifyMobile($bad, 'android', $pass);
        } catch (RuntimeException) {
            ++$rejected;
            continue;
        }
        throw new RuntimeException("Accepted modified $key");
    }
}
ensure($rejected === 56, 'Missing negative fixture');
echo "Mobile fixture: two PHP processes, simulated callbacks, $rejected rejected reports\n";

$project = "$data/target";
directory("$project/vendor/composer");
$installed = "$project/vendor/composer/installed.json";
$tool = ['name' => 'example/tool', 'require' => ['ext-zip' => '*']];
writeJson($installed, ['packages' => [$tool], 'dev-package-names' => ['example/tool']]);
writeJson("$project/composer.json", ['require' => ['ext-filter' => '*'], 'require-dev' => ['ext-openssl' => '*']]);
foreach (['android', 'ios'] as $platform) {
    checkMobileExtensions($project, $platform);
}
writeJson($installed, ['packages' => [$tool]]);
foreach (['example/tool requires ext-zip', 'Project requires ext-openssl'] as $expected) {
    foreach (['android', 'ios'] as $platform) {
        try {
            checkMobileExtensions($project, $platform);
            throw new LogicException("Expected rejection on $platform: $expected");
        } catch (RuntimeException $error) {
            ensure(str_contains($error->getMessage(), $expected), $error->getMessage());
        }
    }
    writeJson($installed, ['packages' => []]);
    writeJson("$project/composer.json", ['require' => ['ext-openssl' => '*']]);
}
echo "Verified native mobile PHP requirements for project, production and development dependencies\n";

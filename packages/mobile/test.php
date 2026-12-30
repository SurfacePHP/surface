<?php

declare(strict_types=1);

require __DIR__ . '/../../tests/support.php';
require __DIR__ . '/check.php';
require_once ROOT . '/scripts/plugins.php';

$data = workspace('mobile-results');
$rejected = 0;
foreach ([1, 2] as $pass) {
    output([PHP_BINARY, '-d', 'openssl.cafile=', '-d', 'openssl.capath=', __DIR__ . '/fixture.php', $argv[1]], null, [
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
    $ios->label = '1.0 (1)';
    $ios->battery = 'unavailable';
    $ios->review = 'storekit';
    $ios->sensors = (object) ['accelerometer' => false, 'gyroscope' => false];
    $ios->sample = 'unavailable';
    verifyMobile($ios, 'ios', $pass);
    // In Objective-C @(a == b) can cross the bridge as 0/1. Exercise both
    // values, including the battery path absent on most simulators.
    $ios->geocoder = $pass === 1;
    $ios->battery = (object) ['percent' => 50, 'charging' => $pass === 2];
    verifyMobile($ios, 'ios', $pass);
    foreach (['geocoder', 'charging'] as $field) {
        $bad = clone $ios;
        $bad->battery = clone $ios->battery;
        if ($field === 'geocoder') {
            $bad->geocoder = (int) $ios->geocoder;
        } else {
            $bad->battery->charging = (int) $ios->battery->charging;
        }
        try {
            verifyMobile($bad, 'ios', $pass);
        } catch (RuntimeException $error) {
            ensure($error->getMessage() === ($field === 'geocoder' ? 'Wrong service capabilities' : 'Invalid iOS battery'),
                'Unexpected iOS rejection');
            ++$rejected;
            continue;
        }
        throw new RuntimeException("Accepted numeric iOS $field");
    }
    $invalid = ['portable' => array_slice($row->portable, 1), 'pass' => 0, 'battery' => 'unavailable', 'info' => null, 'directory' => null,
        'storage' => 'stale', 'qr' => 'wrong', 'error' => 'failed',
        'zip' => false, 'openssl' => false, 'archive' => 'wrong', 'websocket' => 'wrong', 'untrusted' => false,
        'zipLimit' => false, 'timeout' => 'connecting', 'binary' => 'stale', 'pong' => 'wrong',
        'invalidPing' => false, 'abort' => 'open',
        'csv' => 'wrong', 'pdf' => 'wrong', 'route' => '', 'paths' => false, 'overlap' => [1730611800],
        'zone' => (object) ['id' => 'UTC', 'offsetSeconds' => 3600],
        'audio' => (object) ['state' => 'idle', 'granted' => true], 'pauseError' => 'busy',
        'startError' => 'inactive', 'resumeError' => 'busy', 'stopError' => 'busy', 'cancelAudio' => true,
        'cancelSensors' => true, 'invalidInputs' => [], 'cacheCleared' => $pass === 1, 'grid' => 21,
        'west' => 90, 'distanceMeters' => 0, 'localTime' => '2024-01-01 00:00 +00:00',
        'display' => 'Wrong', 'label' => '1.0 (1)',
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
ensure($rejected === 110, 'Missing negative fixture');
echo "Mobile fixture: two PHP processes, simulated callbacks, $rejected rejected reports\n";

$project = "$data/target";
directory("$project/vendor/composer");
$installed = "$project/vendor/composer/installed.json";
$tool = ['name' => 'example/tool', 'require' => ['ext-imagick' => '*']];
writeJson($installed, ['packages' => [$tool], 'dev-package-names' => ['example/tool']]);
writeJson("$project/composer.json", ['require' => ['ext-filter' => '*', 'ext-zip' => '*', 'ext-openssl' => '*'],
    'require-dev' => ['ext-pcntl' => '*']]);
foreach (['android', 'ios'] as $platform) {
    checkMobileExtensions($project, $platform);
}
writeJson($installed, ['packages' => [$tool]]);
foreach (['example/tool requires ext-imagick', 'Project requires ext-pcntl'] as $expected) {
    foreach (['android', 'ios'] as $platform) {
        try {
            checkMobileExtensions($project, $platform);
            throw new LogicException("Expected rejection on $platform: $expected");
        } catch (RuntimeException $error) {
            ensure(str_contains($error->getMessage(), $expected), $error->getMessage());
        }
    }
    writeJson($installed, ['packages' => []]);
    writeJson("$project/composer.json", ['require' => ['ext-pcntl' => '*']]);
}
echo "Verified native mobile PHP requirements for project, production and development dependencies\n";

// Exercise the installed SDK stager before compiling the native runtime.
// AGP requires the package attribute to be absent from the input manifest.
$sdk = "$data/sdk";
directory("$sdk/android");
directory("$sdk/src");
directory("$sdk/vendor/composer");
foreach (['plugins.php', 'cli.php'] as $script) {
    ensure(copy(ROOT . "/scripts/$script", "$sdk/$script"), "Cannot stage $script");
}
ensure(copy(ROOT . '/platform/android/prepare-app.php', "$sdk/android/prepare-app.php"), 'Cannot stage builder');
file_put_contents("$sdk/autoload.php", "<?php\n");
file_put_contents("$sdk/vendor/composer/autoload_real.php", "<?php\n");
writeJson("$project/composer.json", ['name' => 'example/empty']);
file_put_contents("$project/app.php", "<?php\n");
foreach (['plain' => $project, 'maven' => $argv[1]] as $mode => $input) {
    $stage = "$data/stage-$mode";
    $id = "dev.surfacephp.test.$mode";
    directory("$stage/assets/surface-app/app");
    output([PHP_BINARY, "$sdk/android/prepare-app.php", $sdk, $stage, $input, ROOT . '/platform/android/AndroidManifest.xml'],
        null, ['SURFACE_ANDROID_APP_ID' => $id, 'SURFACE_ANDROID_LABEL' => 'Probe Ω',
            'SURFACE_ANDROID_VERSION_CODE' => '71', 'SURFACE_ANDROID_VERSION_NAME' => '2.3.1',
            'SURFACE_ANDROID_UNSIGNED' => '0', 'SURFACE_DEV_CLIENT' => '0', 'SURFACE_ANDROID_GO' => '0'] + getenv());
    $xml = new DOMDocument();
    ensure($xml->load("$stage/AndroidManifest.xml", LIBXML_NONET), 'Invalid staged Android manifest');
    $manifest = $xml->documentElement;
    if ($mode === 'maven') {
        ensure(!$manifest->hasAttribute('package') && file_get_contents("$stage/application-id") === $id
            && readJson("$stage/maven.json") === ['com.google.android.play:review:2.0.2'], 'Wrong Gradle inputs');
    } else {
        ensure($manifest->getAttribute('package') === $id && !file_exists("$stage/maven.json"), 'Wrong plain APK inputs');
    }
    $info = readJson("$stage/assets/surface-app/app/app-info.json");
    ensure($info->id === $id && $info->name === 'Probe Ω' && $info->version === '2.3.1'
        && $info->build === 71 && $info->development === true, "Lost Android metadata: $mode");
}
echo "Android App Info agrees with plain and Maven build inputs\n";

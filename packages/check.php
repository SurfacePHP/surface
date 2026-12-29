<?php

declare(strict_types=1);

require __DIR__ . '/../tests/support.php';
require __DIR__ . '/../scripts/package-catalog.php';

$root = workspace('candidate-catalog');
$versions = __DIR__ . '/versions.json';
$expected = [
    'surfacephp/app-info' => 'Surface\\AppInfo\\AppInfo',
    'surfacephp/archive' => 'Surface\\Archive\\Archive',
    'surfacephp/audio-recorder' => 'Surface\\AudioRecorder\\AudioRecorder',
    'surfacephp/battery' => 'Surface\\Battery\\Battery',
    'surfacephp/cache' => 'Surface\\Cache\\Cache',
    'surfacephp/csv' => 'Surface\\Csv\\Csv',
    'surfacephp/geo' => 'Surface\\Geo\\Geo',
    'surfacephp/geocoding' => 'Surface\\Geocoding\\Geocoding',
    'surfacephp/image-cropper' => 'Surface\\ImageCropper\\ImageCropper',
    'surfacephp/in-app-review' => 'Surface\\InAppReview\\InAppReview',
    'surfacephp/path-provider' => 'Surface\\PathProvider\\Paths',
    'surfacephp/pdf' => 'Surface\\Pdf\\Pdf',
    'surfacephp/preferences' => 'Surface\\Preferences\\Preferences',
    'surfacephp/printing' => 'Surface\\Printing\\Printing',
    'surfacephp/qr-generator' => 'Surface\\QrGenerator\\QrGenerator',
    'surfacephp/sensors' => 'Surface\\Sensors\\Sensors',
    'surfacephp/timezone' => 'Surface\\Timezone\\Timezone',
    'surfacephp/url-launcher' => 'Surface\\UrlLauncher\\UrlLauncher',
    'surfacephp/websocket' => 'Surface\\WebSocket\\WebSocket',
];
$portable = require __DIR__ . '/portable.php';
ensure(count($portable) === 31 && count(array_unique($portable)) === 31, 'Wrong portable package inventory');
foreach ($portable as $slug => $class) {
    $expected["surfacephp/$slug"] = $class;
}
ksort($expected);
$sources = array_keys((array) readJson($versions));
$discovered = array_map('dirname', glob('packages/*/composer.json'));
sort($discovered, SORT_STRING);
ensure($sources === $discovered, 'Candidate directories and version pins differ');
foreach ($sources as $source) {
    ensure(is_file("$source/tests/api.php"), "Missing PHP API test: $source");
}
foreach (['first', 'second'] as $pass) {
    buildCatalog(["$root/$pass", 'group' => 'embedded']);
}
ensure(file_get_contents("$root/first/catalog.json") === file_get_contents("$root/second/catalog.json"), 'Unstable catalog');
$catalog = readJson("$root/first/catalog.json");
ensure(array_keys((array) $catalog->packages) === array_keys($expected), 'Unexpected candidate set');

// Install from local archives only. The fixture provides the SDK version for dependency
// resolution; PHP API tests use the actual SDK checkout in separate processes.
$repos = [['packagist.org' => false]];
foreach ($catalog->packages as $name => $pin) {
    $path = "$root/first/packages/" . basename($name) . "-$pin->version.zip";
    ensure(hash_file('sha256', $path) === $pin->sha256, 'Archive changed');
    $zip = new ZipArchive();
    ensure($zip->open($path) === true, 'Cannot open archive');
    $manifest = json_decode($zip->getFromName('composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $source = 'packages/' . basename($name);
    $files = packageSources($source, readJson("$source/composer.json"));
    ensure($zip->numFiles === count($files) && $manifest['name'] === $name
        && $manifest['version'] === $pin->version, "Archive inventory mismatch: $name");
    foreach ($files as $entry => $file) {
        if ($entry !== 'composer.json') {
            ensure($zip->getFromName($entry) === file_get_contents($file), "Archive differs: $source/$entry");
        }
    }
    $zip->close();
    $manifest['dist'] = ['type' => 'zip', 'url' => "file://$path", 'shasum' => sha1_file($path)];
    $repos[] = ['type' => 'package', 'package' => $manifest];
}
if (PHP_OS_FAMILY !== 'Linux') {
    exit(0);
}
$groups = array_map(static fn($name) => [$name], array_keys($expected));
$groups[] = array_keys($expected);
foreach ($groups as $i => $group) {
    $project = "$root/project-$i";
    directory($project);
    $require = [];
    foreach ($group as $name) {
        $require[$name] = $catalog->packages->$name->version;
    }
    writeJson("$project/composer.json", [
        'name' => 'fixture/application',
        'provide' => ['surfacephp/surface' => $catalog->sdk],
        'repositories' => $repos,
        'require' => $require,
    ]);
    output(['composer', 'install', '--no-plugins', '--no-scripts', '--no-interaction', '--no-cache'], $project,
        ['COMPOSER_DISABLE_NETWORK' => '1', 'COMPOSER_HOME' => "$root/composer"] + getenv());
    $probe = 'require "vendor/autoload.php"; foreach (json_decode($argv[1], true) as $name => $class) {'
        . 'if (class_exists($class) !== in_array($name, array_slice($argv, 2), true)) exit(1); }';
    output([PHP_BINARY, '-r', $probe, json_encode($expected, JSON_THROW_ON_ERROR), ...$group], $project);
    $exercise = 'require "vendor/autoload.php"; foreach (array_slice($argv, 1) as $slug) {'
        . 'if ((static fn() => require "vendor/surfacephp/$slug/tests/api.php")() !== true) exit(1); }';
    $selected = array_intersect(array_keys($portable), array_map('basename', $group));
    if ($selected) {
        output([PHP_BINARY, '-r', $exercise, ...array_values($selected)], $project);
    }
    foreach ($group as $name) {
        $source = 'packages/' . basename($name);
        foreach (packageSources($source, readJson("$source/composer.json")) as $entry => $file) {
            if ($entry !== 'composer.json') {
                $installed = "$project/vendor/$name/$entry";
                ensure(is_file($installed) && !is_link($installed)
                    && hash_file('sha256', $file) === hash_file('sha256', $installed), "Wrong installed file: $name/$entry");
            }
        }
    }
    echo "Offline install and autoload passed: ", implode(', ', $group), "\n";
}

<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-support.php';
require_once __DIR__ . '/android-dependencies.php';
require_once __DIR__ . '/cross-plugins.php';
require_once __DIR__ . '/windows-cross.php';
require_once __DIR__ . '/windows-wine.php';

$work = workspace('platform-fixtures');
$base = "$work/windows/php-8.5.12";
$script = "\$version = '8.5.12'\n";
foreach (['runtime', 'devel'] as $name) {
    directory("$base/$name");
    file_put_contents("$base/$name/payload", $name);
    $path = "$base/$name-8.5.12.zip";
    rcFixtureZip($path, ['payload' => $name]);
    $digest = hash_file('sha256', $path);
    $script .= "Expand-VerifiedArchive \"$name-\$version.zip\" `\n    '$digest' \"\$work/$name\"\n";
}
ensure(verifyWindowsRuntime($work, $script) === [$base, '8.5.12'], 'Windows archive verification');
file_put_contents("$base/devel/payload", 'other');
rcRefuse(fn() => verifyWindowsRuntime($work, $script), 'Runtime differs');
file_put_contents("$base/runtime-8.5.12.zip", 'changed', FILE_APPEND);
rcRefuse(fn() => verifyWindowsRuntime($work, $script), 'Wrong checksum');
$env = [];
rcRefuse(fn() => wineRuntime("$base/runtime-8.5.12.zip", $work, $env), 'Expected VC_redist');

$symbols = "COFF-x86-64\nName: surface_plugin_id\nName: surface_plugin_abi_version\nName: surface_plugin_call\nName: surface_plugin_free\n";
ensure(count(crossExports($symbols)) === 4, 'Missing PE export');
foreach ([
    'COFF-x86-64',
    'surface_plugin_id',
    'surface_plugin_abi_version',
    'surface_plugin_call',
    'surface_plugin_free',
] as $symbol) {
    rcRefuse(fn() => crossExports(str_replace($symbol, 'other', $symbols)), 'Wrong PE');
}
$package = "$work/fixture";
directory("$package/native/macos/target");
writeJson("$package/composer.json", ['extra' => ['surfacephp' => ['plugin' => 'fixture']]]);
file_put_contents("$package/native/macos/build.sh", 'fixture');
$hash = crossSourceHash($package, 'macos');
file_put_contents("$package/native/macos/target/cache.rs", 'ignored');
ensure($hash === crossSourceHash($package, 'macos'), 'Included Cargo target');
file_put_contents("$package/native/macos/plugin.m", 'source');
ensure($hash !== crossSourceHash($package, 'macos'), 'Missed native source');
ensure(
    crossPlugin($package, 'macos', $work, $work, [])['status'] === 'BLOCKED'
    && crossPlugin($package, 'linux', $work, $work, [])['status'] === 'N/A',
    'Cross-platform status mismatch',
);

$catalog = "$work/catalog";
directory("$catalog/packages");
$packages = [];
$add = static function (string $slug, array $maven) use ($catalog, &$packages) {
    $name = "surfacephp/$slug";
    $version = '1.0.0-rc.2';
    $file = "$catalog/packages/$slug-$version.zip";
    $manifest = compact('name', 'version') + ['extra' => ['surfacephp' => ['android' => compact('maven')]]];
    rcFixtureZip($file, ['composer.json' => json_encode($manifest, JSON_THROW_ON_ERROR)]);
    $packages[$name] = compact('version') + ['sha256' => hash_file('sha256', $file)];
    writeJson("$catalog/catalog.json", compact('packages'));
};
$add('first', ['a:b:1.2']);
$add('same', ['a:b:1.2']);
$add('last', ['c:d:2.0']);
ensure(
    dependencyGraphs([$catalog]) === [
        'first,same' => ['a:b:1.2'],
        'last' => ['c:d:2.0'],
        'combined' => ['a:b:1.2', 'c:d:2.0'],
    ],
    'Wrong individual or combined dependency graphs',
);
rcRefuse(fn() => dependencyGraphs([$catalog, $catalog]), 'duplicate package');
foreach (['a:b:+', 'a:b:latest', 'a:b:1..2', 'a:b:1/path'] as $invalid) {
    $add('first', [$invalid]);
    rcRefuse(fn() => dependencyGraphs([$catalog]), 'pinned coordinate');
}
file_put_contents("$catalog/packages/first-1.0.0-rc.2.zip", 'changed', FILE_APPEND);
rcRefuse(fn() => dependencyGraphs([$catalog]), 'Wrong package checksum');
echo "PASS: Windows archives, VC runtime pin, PE exports, cross-build inputs and Android dependency graphs\n";

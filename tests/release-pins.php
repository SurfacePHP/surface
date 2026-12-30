<?php

declare(strict_types=1);

require __DIR__ . '/support.php';

// Exercise the real packager with small, intentionally different component
// versions. Keep the SDK marker understood by earlier updaters and installers.
$dir = workspace('pins');
foreach ([
    'scripts',
    'installer',
    'sdk/templates',
    'sdk/android',
    'catalog',
    'cache',
    'studio/config',
    'studio/public/build',
    'studio/templates',
    'studio/vendor',
    'studio/src',
] as $subdir) {
    directory("$dir/$subdir");
}
foreach ([
    'package-sdk-release.php',
    'build.php',
    'cli.php',
    'studio-revision',
    'studio-catalog.php',
    'studio-build.php',
    'source-policy.php',
] as $file) {
    copy(ROOT . "/scripts/$file", "$dir/scripts/$file");
}
copy(ROOT . '/installer/install.sh', "$dir/installer/install.sh");
$pins = [
    'sdk' => '1.1.0-rc.2',
    'studio' => '1.0.1',
    'dev-client' => '1.0.0-rc.3',
    'plugins' => ['device' => '1.0.0', 'charts' => '1.0.0-rc.1'],
];
writeJson("$dir/scripts/component-versions.json", $pins);
file_put_contents("$dir/sdk/sdk-version", $pins['sdk'] . "\n");
writeJson("$dir/sdk/templates/composer.json", ['name' => 'fixture/app']);
$android = "$dir/sdk/android";
$runtime = new ZipArchive();
ensure($runtime->open("$android/runtime.zip", ZipArchive::CREATE) === true, 'Cannot create runtime fixture');
$libraries = [];
foreach (['arm64-v8a', 'x86_64'] as $abi) {
    foreach (['libnsh.so', 'libphp.so'] as $file) {
        $member = "lib/$abi/$file";
        $libraries[$member] = hash('sha256', $member);
        $runtime->addFromString($member, $member);
    }
}
ensure($runtime->close(), 'Cannot write runtime fixture');
$runtimePin = ['sha256' => hash_file('sha256', "$android/runtime.zip"), 'libraries' => $libraries];
writeJson("$android/runtime.json", $runtimePin);
touch("$android/surface-android-libraries");
chmod("$android/surface-android-libraries", 0755);
foreach ([
    'vendor/autoload.php',
    'public/build/app.js',
    'public/build/app.css',
    'public/index.php',
    'start.php',
    'mcp.php',
    'composer.json',
    'LICENSE',
] as $name) {
    file_put_contents("$dir/studio/$name", 'fixture');
}
$url = 'https://github.com/SurfacePHP/surface/releases/download/v';
file_put_contents("$dir/studio/templates/surface-build.yml", $url . "0.0.1\n");
$packages = [];
foreach ($pins['plugins'] + ['dev-client' => $pins['dev-client']] as $name => $version) {
    $packages["surfacephp/$name"] = ['version' => $version];
}
$catalog = ['sdk' => $pins['sdk'], 'schema' => 1, 'packages' => $packages];
putenv("SURFACE_PLUGIN_CACHE=$dir/cache");
putenv("SURFACE_STUDIO_SOURCE=$dir/studio");
putenv('SURFACE_STUDIO_REVISION=' . trim(file_get_contents("$dir/scripts/studio-revision")));
$pack = static function (string $name, ?array $index, ?string $failure = null, string $mode = '--with-studio') use (
    $dir,
): void {
    putenv($index === null ? 'SURFACE_LOCAL_CATALOG' : "SURFACE_LOCAL_CATALOG=$dir/catalog");
    if ($index !== null) {
        writeJson("$dir/catalog/catalog.json", $index);
    }
    $cmd = [PHP_BINARY, "$dir/scripts/package-sdk-release.php", "$dir/sdk", 'linux-x64', "$dir/$name", $mode];
    // This fixture packages its own component versions outside the checkout.
    // Never stamp it with the parent workflow's integration identity.
    $env = array_intersect_key(getenv(), array_flip([
        'PATH',
        'HOME',
        'TMPDIR',
        'SURFACE_PLUGIN_CACHE',
        'SURFACE_STUDIO_SOURCE',
        'SURFACE_STUDIO_REVISION',
        'SURFACE_LOCAL_CATALOG',
    ]));
    $process = proc_open($cmd, [STDIN, STDOUT, ['pipe', 'w']], $pipes, $dir, $env);
    $message = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $code = proc_close($process);
    if ($failure === null) {
        ensure($code === 0, $message);
        return;
    }
    ensure($code !== 0 && str_contains($message, $failure), "Expected rejection: $failure; got $message");
    ensure(!glob("$dir/$name/*"), "Incomplete release files after $name");
};
$pack('release', null);
$zip = new ZipArchive();
ensure($zip->open("$dir/release/surface-sdk-linux-x64.zip") === true, 'Missing fixture ZIP');
ensure(
    $zip->locateName('integration-commit') === false
    && !property_exists(readJson("$dir/release/release-index.json"), 'integration'),
    'Fixture inherited integration identity',
);
foreach ([
    'sdk-version' => 'sdk',
    'studio/studio-version' => 'sdk',
    'studio/component-version' => 'studio',
] as $file => $key) {
    ensure(trim((string) $zip->getFromName($file)) === $pins[$key], "Wrong pin: $file");
}
ensure($zip->getFromName('studio/templates/surface-build.yml') === $url . $pins['sdk'] . "\n", 'Wrong workflow pin');
ensure(
    json_decode($zip->getFromName('templates/composer.json'))->provide->{'surfacephp/surface'} === $pins['sdk'],
    'Wrong project pin',
);
ensure(
    $zip->statName('android/runtime.zip')['comp_method'] === ZipArchive::CM_STORE
    && hash('sha256', $zip->getFromName('android/runtime.zip')) === $runtimePin['sha256'],
    'Changed Android archive',
);
$zip->close();
$pack('missing-tools', $catalog, 'Missing offline Studio plugin tools');
touch("$dir/sdk/local-plugins.php");
$pack('missing-phar', $catalog, 'Missing offline Studio plugin tools');
touch("$dir/sdk/composer.phar");
file_put_contents("$dir/studio/src/Release.php", '<?php // unrecognized Studio worker');
$pack('unknown-worker', $catalog, 'Unexpected Studio Release.php');
$pack('offline', $catalog, mode: '--sdk-only');
ensure($zip->open("$dir/offline/surface-sdk-linux-x64.zip") === true, 'Missing offline SDK');
ensure(
    trim($zip->getFromName('catalog.sha256')) === hash_file('sha256', "$dir/catalog/catalog.json"),
    'Wrong catalog pin',
);
$zip->close();
$bad = $runtimePin;
$bad['libraries']['lib/x86_64/libphp.so'] = str_repeat('0', 64);
writeJson("$android/runtime.json", $bad);
$pack('wrong-runtime', $catalog, 'Incorrect Android runtime library: lib/x86_64/libphp.so');
writeJson("$android/runtime.json", ['sha256' => str_repeat('0', 64)] + $runtimePin);
$pack('wrong-archive', $catalog, 'Incorrect Android runtime index');
unlink("$android/runtime.json");
$pack('missing-runtime', $catalog, 'Incomplete or mixed Android runtime template');
writeJson("$android/runtime.json", $runtimePin);
$interrupted = "$dir/sdk/.android-template.unfinished";
directory($interrupted);
file_put_contents("$interrupted/runtime.zip", 'stale');
$pack('interrupted-template', $catalog, 'Interrupted Android template');
removeTree($interrupted);
$interrupted = "$android/.web.unfinished";
directory($interrupted);
file_put_contents("$interrupted/classes.dex", 'stale');
$pack('interrupted-web', $catalog, 'Interrupted Android template');
removeTree($interrupted);
foreach (array_keys($packages) as $name) {
    $wrong = $catalog;
    $wrong['packages'][$name]['version'] = $pins['sdk'];
    $pack('wrong-' . basename($name), $wrong, "Catalog version mismatch: $name");
}
unset($catalog['packages']['surfacephp/dev-client']);
$pack('no-client', $catalog, mode: '--sdk-only');
unset($catalog['packages']['surfacephp/charts']);
$pack('incomplete', $catalog, 'incomplete or contains unexpected packages');
echo "Verified independent component versions, workflow, templates, stored runtime and twelve rejections\n";

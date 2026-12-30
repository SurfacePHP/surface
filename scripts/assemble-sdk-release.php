<?php

declare(strict_types=1);

require __DIR__ . '/build.php';
require __DIR__ . '/studio-catalog.php';
[, $version, $artifacts, $out] = $argv;
$targets = ['linux-sdk' => 'linux-x64', 'windows-sdk' => 'windows-x64', 'macos-native-smoke' => 'macos-arm64'];
$installer = "$artifacts/linux-sdk/release/install.sh";
$installerText = static fn(string $path): string => str_replace("\r\n", "\n", file_get_contents($path));
$files = [$installer];
$revision = trim(file_get_contents(ROOT . '/scripts/studio-revision'));
$studioVersion = readJson(__DIR__ . '/component-versions.json')->studio;
ensure((bool) preg_match('/^[0-9a-f]{40}$/D', $revision), 'Invalid Studio pin');
ensure(!file_exists($out), 'Use a fresh release output directory');
foreach ($targets as $job => $target) {
    $dir = "$artifacts/$job/release";
    $name = "surface-sdk-$target.zip";
    $manifest = "$dir/install-$target.txt";
    $digest = hash_file('sha256', "$dir/$name");
    $entries[$target] = ['url' => $name, 'sha256' => $digest];
    $expected = ['schema' => 1, 'releases' => [['version' => $version, 'artifacts' => [$target => $entries[$target]]]]];
    ensure(
        json_decode(file_get_contents("$dir/release-index.json"), true, flags: JSON_THROW_ON_ERROR) == $expected,
        "$target: inconsistent release index",
    );
    ensure(
        preg_split('/\s+/', trim(file_get_contents($manifest))) === [$version, $digest],
        "$target: inconsistent installer manifest",
    );
    ensure($installerText($installer) === $installerText("$dir/install.sh"), "$target: inconsistent installer");
    $zip = new ZipArchive();
    ensure(
        $zip->open("$dir/$name", ZipArchive::CHECKCONS) === true && trim($zip->getFromName('sdk-version')) === $version,
        "Invalid $name",
    );
    ensure($zip->locateName('integration-commit') === false, 'Integration builds cannot be distributed');
    for ($i = 0; $i < $zip->numFiles; ++$i) {
        $item = $zip->statIndex($i);
        $stream = $zip->getStreamIndex($i);
        $hash = hash_init('crc32b');
        hash_update_stream($hash, $stream);
        ensure(hash_final($hash) === sprintf('%08x', $item['crc']), "Corrupt $name: " . $item['name']);
        fclose($stream);
        ensure(
            !preg_match('~^(packages|plugins)/|(?:^|/)(?:lib)?surface_plugin_\w+\.(so|dll|dylib)$~', $item['name']),
            "$target: plugin bundled in SDK",
        );
    }
    ensure(
        trim((string) $zip->getFromName('studio/studio-version')) === $version,
        "$target: Studio missing or incompatible",
    );
    ensure(trim((string) $zip->getFromName('studio/studio-revision')) === $revision, "$target: wrong Studio revision");
    ensure(
        trim((string) $zip->getFromName('studio/component-version')) === $studioVersion,
        "$target: wrong Studio component version",
    );
    if ($zip->locateName('catalog.sha256') !== false) {
        ensure(
            $zip->locateName('local-plugins.php') !== false
            && hash('sha256', (string) $zip->getFromName('studio/src/Release.php')) === STUDIO_CATALOG_WORKER,
            "$target: missing offline Studio integration",
        );
    }
    ensure(
        str_contains(
            (string) $zip->getFromName('studio/templates/surface-build.yml'),
            "https://github.com/SurfacePHP/surface/releases/download/v$version\n",
        ),
        "$target: incorrect SDK version in the Studio workflow",
    );
    foreach ([
        'start.php',
        'mcp.php',
        'public/index.php',
        'public/build/app.js',
        'public/build/app.css',
        'vendor/autoload.php',
        'templates/surface-build.yml',
    ] as $required) {
        ensure($zip->locateName("studio/$required") !== false, "$target: missing Studio file $required");
    }
    $template = json_decode($zip->getFromName('templates/composer.json'), flags: JSON_THROW_ON_ERROR);
    ensure(
        !isset($template->repositories) && $template->provide->{'surfacephp/surface'} === $version,
        "$target: invalid Composer template",
    );
    $assets = json_decode($zip->getFromName('plugin-assets.json'), true, flags: JSON_THROW_ON_ERROR);
    $device = match ($target) {
        'linux-x64' => 'linux/libsurface_plugin_device.so',
        'macos-arm64' => 'macos/arm64/libsurface_plugin_device.dylib',
        'windows-x64' => 'windows/x64/surface_plugin_device.dll',
    };
    ensure(isset($assets[$device]), "$target: missing Device download");
    foreach ($assets as $key => $hash) {
        $asset = str_replace('/', '-', $key);
        ensure(
            preg_match('/^[\w.-]+$/D', $asset) && hash_file('sha256', "$dir/$asset") === $hash,
            "Invalid asset: $asset",
        );
        $files[] = "$dir/$asset";
    }
    $executables = match ($target) {
        'linux-x64' => ['surface', 'php.bin', 'surface.bin', 'surface-watch', 'android/build-apk.sh',
            'android/surface-android-libraries'],
        'macos-arm64' => ['surface', 'Surface.app/Contents/MacOS/php', 'Surface.app/Contents/MacOS/surface.bin'],
        default => [],
    };
    foreach ($executables as $file) {
        ensure(
            $zip->getExternalAttributesName($file, $os, $attributes) && (($attributes >> 16) & 0100) !== 0,
            "$target: missing or non-executable $file",
        );
    }
    if ($target === 'linux-x64') {
        foreach ([
            'android/build-apk.sh',
            'android/res/xml/surface_network_security.xml',
            'android/host-api.jar',
            'android/runtime.json',
            'android/runtime.zip',
        ] as $path) {
            ensure($zip->locateName($path) !== false, "Missing $path");
        }
        ensure(
            $zip->statName('android/runtime.zip')['comp_method'] === ZipArchive::CM_STORE,
            'Android runtime was compressed twice',
        );
        foreach (['arm64-v8a', 'x86_64'] as $abi) {
            ensure(isset($assets["android/$abi/libsurface_plugin_device.so"]), "Missing Android Device for $abi");
        }
    }
    $zip->close();
    array_push($files, "$dir/$name", $manifest);
}
mkdir($out, 0755, true);
foreach ($files as $file) {
    copy($file, "$out/" . basename($file));
}
writeJson("$out/release-index.json", ['schema' => 1, 'releases' => [['version' => $version, 'artifacts' => $entries]]]);

<?php

declare(strict_types=1);

require __DIR__ . '/build.php';
[, $sdk, $target, $out] = $argv;
ensure((bool) preg_match('/^(linux|macos|windows)-(x64|arm64)$/D', $target), 'Invalid release target');
$version = trim(file_get_contents("$sdk/sdk-version"));
ensure(!is_dir("$sdk/packages"), 'Remove the legacy offline catalog before packaging');
ensure(
    glob("$sdk/.android-template.*") === [] && glob("$sdk/android/.web.*") === [],
    'Interrupted Android template in SDK. Rebuild in a clean directory.',
);
$cache = getenv('SURFACE_PLUGIN_CACHE') ?: ROOT . '/.surface/plugins';
$components = readJson(__DIR__ . '/component-versions.json');
$allowed = array_map(static fn($name) => str_replace('-', '_', $name), array_keys((array) $components->plugins));
$platforms = match ($target) {
    'linux-x64' => is_dir("$sdk/android") ? ['linux', 'android/arm64-v8a', 'android/x86_64'] : ['linux'],
    'windows-x64' => ['windows/x64'],
    'macos-arm64' => ['macos/arm64'],
    'macos-x64' => ['macos/x86_64'],
    default => throw new RuntimeException("Unsupported release target $target"),
};
// Reject a shared or stale build cache before creating any release files.
$assets = [];
foreach ($platforms as $platform) {
    foreach (glob("$cache/$platform/*surface_plugin_*") as $path) {
        $key = "$platform/" . basename($path);
        ensure(
            is_file($path)
            && !is_link($path)
            && preg_match('~^(?:lib)?surface_plugin_([a-z0-9_]+)\.(?:so|dll|dylib)$~D', basename($path), $match) === 1
            && in_array($match[1], $allowed, true),
            'Unexpected plugin in public cache. Build into a clean SURFACE_PLUGIN_CACHE.',
        );
        $assets[$key] = hash_file('sha256', $path);
    }
}
ensure(!is_dir("$sdk/plugins"), 'Native plugins must be staged outside the SDK');
if (is_file("$sdk/android/build-apk.sh")) {
    foreach (['arm64-v8a', 'x86_64'] as $abi) {
        ensure(is_file("$cache/android/$abi/libsurface_plugin_device.so"), "Missing Android Device library for $abi");
    }
}
if (is_file("$sdk/android/runtime.json") || is_file("$sdk/android/runtime.zip")) {
    $runtime = "$sdk/android/runtime.zip";
    ensure(
        is_file($runtime) && is_file("$sdk/android/runtime.json") && is_executable("$sdk/android/surface-android-libraries")
        && !file_exists("$sdk/android/lib"),
        'Incomplete or mixed Android runtime template',
    );
    $runtimeIndex = readJson("$sdk/android/runtime.json");
    ensure(
        hash_file('sha256', $runtime) === ($runtimeIndex->sha256 ?? null)
        && count((array) ($runtimeIndex->libraries ?? [])) === 4,
        'Incorrect Android runtime index or archive checksum',
    );
    $archive = new ZipArchive();
    ensure(
        $archive->open($runtime, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true && $archive->numFiles === 4,
        'Invalid Android runtime archive',
    );
    foreach (['arm64-v8a', 'x86_64'] as $abi) {
        foreach (['libnsh.so', 'libphp.so'] as $file) {
            $member = "lib/$abi/$file";
            $stream = $archive->getStream($member);
            $hash = hash_init('sha256');
            ensure(
                is_resource($stream) && hash_update_stream($hash, $stream) > 0
                && hash_final($hash) === ($runtimeIndex->libraries->$member ?? null),
                "Incorrect Android runtime library: $member",
            );
            fclose($stream);
        }
    }
    $archive->close();
}
directory($out);
$mode = $argv[4] ?? '';
ensure(in_array($mode, ['', '--with-studio', '--sdk-only'], true), 'Unknown SDK packaging option');
$withStudio = $mode !== '--sdk-only';
ensure(!glob("$out/surface-studio-*.zip"), 'Use a clean release directory without old companion ZIPs');
if ($withStudio) {
    $studio = getenv('SURFACE_STUDIO_SOURCE') ?: ROOT . '/apps/studio';
    $revision = trim(file_get_contents(ROOT . '/scripts/studio-revision'));
    ensure((bool) preg_match('/^[0-9a-f]{40}$/D', $revision), 'Invalid Studio pin');
    $source = is_dir("$studio/.git") || is_file("$studio/.git")
        ? trim(output(['git', 'rev-parse', 'HEAD'], $studio))
        : getenv('SURFACE_STUDIO_REVISION');
    ensure($source === $revision, 'Studio checkout does not match scripts/studio-revision');
    foreach ([
        'vendor/autoload.php',
        'public/build/app.js',
        'public/build/app.css',
        'public/index.php',
        'start.php',
        'mcp.php',
        'templates/surface-build.yml',
    ] as $required) {
        ensure(is_file("$studio/$required"), 'Build apps/studio first. --sdk-only is for SDK smoke tests only.');
    }
}
$name = "surface-sdk-$target.zip";
$files = iterator_to_array(filesIn(realpath($sdk)));
ensure(!isset($files['integration-commit']), 'Cannot repackage an integration SDK');
$integration = null;
if (getenv('GITHUB_REF_NAME') === 'ci/v1-integration') {
    $integration = getenv('GITHUB_SHA');
    ensure(getenv('GITHUB_REPOSITORY') === 'SurfacePHP/surface'
        && is_string($integration) && preg_match('/^[0-9a-f]{40}$/D', $integration)
        && trim(output(['git', 'rev-parse', 'HEAD'], ROOT)) === $integration, 'Unknown integration commit');
}
ensure(!file_exists("$sdk/studio") && !isset($files['studio.sha256']), 'Package a clean SDK without installed Studio');
if ($catalog = getenv('SURFACE_LOCAL_CATALOG')) {
    $index = "$catalog/catalog.json";
    $data = file_get_contents($index);
    $local = json_decode($data, flags: JSON_THROW_ON_ERROR);
    $packages = array_keys((array) $local->packages);
    $public = array_map(static fn($key) => "surfacephp/$key", array_keys((array) $components->plugins));
    ensure(
        $local->schema === 1 && $local->sdk === $version && $version === $components->sdk
        && !array_diff($public, $packages)
        && !array_diff($packages, $public, ['surfacephp/dev-client']),
        'Local release catalog is incomplete or contains unexpected packages',
    );
    foreach ($local->packages as $package => $record) {
        $slug = substr($package, strlen('surfacephp/'));
        $expected = $slug === 'dev-client' ? $components->{'dev-client'} : $components->plugins->$slug;
        ensure(($record->version ?? null) === $expected, "Catalog version mismatch: $package");
    }
    if ($withStudio) {
        ensure(isset($files['local-plugins.php'], $files['composer.phar']), 'Missing offline Studio plugin tools');
        require_once __DIR__ . '/studio-catalog.php';
        $worker = studioCatalogWorker(file_get_contents("$studio/src/Release.php"));
    }
}
$zip = new ZipArchive();
ensure($zip->open("$out/$name", ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, "Cannot create $name");
if ($integration !== null) {
    ensure($zip->addFromString('integration-commit', "$integration\n"), 'Cannot mark integration build');
    $zip->setExternalAttributesName('integration-commit', ZipArchive::OPSYS_UNIX, 0100644 << 16);
}
if ($catalog) {
    ensure($zip->addFromString('catalog.sha256', hash('sha256', $data) . "\n"), 'Cannot pin local catalog');
}
if ($withStudio) {
    require_once __DIR__ . '/studio-build.php';
    foreach (['config', 'public', 'src', 'templates', 'vendor'] as $folder) {
        foreach (filesIn("$studio/$folder") as $entry => $path) {
            if (isset($worker) && $folder === 'src' && $entry === 'Release.php') {
                ensure($zip->addFromString("studio/$folder/$entry", $worker), 'Cannot add Studio catalog worker');
                continue;
            }
            if ($folder === 'src' && $entry === 'Workspace.php') {
                ensure($zip->addFromString("studio/$folder/$entry", studioBuildSource("$folder/$entry", file_get_contents($path))),
                    'Cannot add Studio workspace');
                continue;
            }
            if ($folder === 'templates' && $entry === 'surface-build.yml') {
                // Studio and the SDK have separate revisions. Generated builds need this SDK.
                $base = 'https://github.com/SurfacePHP/surface/releases/download/v';
                $workflow = preg_replace(
                    '~' . preg_quote($base, '~') . '[0-9][0-9A-Za-z.-]*~',
                    $base . $version,
                    studioBuildSource("$folder/$entry", file_get_contents($path)),
                    count: $count,
                );
                ensure($count === 1, 'Expected one pinned SDK URL in the Studio workflow');
                ensure($zip->addFromString("studio/$folder/$entry", $workflow), "Cannot add $entry");
                continue;
            }
            ensure($zip->addFile($path, "studio/$folder/$entry"), "Cannot add $entry");
        }
    }
    foreach (['composer.json', 'start.php', 'mcp.php', 'LICENSE'] as $entry) {
        ensure($zip->addFile("$studio/$entry", "studio/$entry"), "Cannot add $entry");
    }
    // Earlier installers and updaters compare this compatibility marker to sdk-version.
    ensure($zip->addFromString('studio/studio-version', $version), 'Cannot write Studio SDK version');
    ensure($zip->addFromString('studio/component-version', $components->studio), 'Cannot write Studio version');
    ensure($zip->addFromString('studio/studio-revision', $revision), 'Cannot write Studio revision');
}
ksort($files);
foreach ($assets as $key => $sha) {
    $file = "$out/" . str_replace('/', '-', $key);
    ensure(copy("$cache/$key", $file) && hash_file('sha256', $file) === $sha, "Changed plugin file $key");
}
foreach ($files as $entry => $path) {
    if ($entry === 'templates/composer.json') {
        $template = readJson($path);
        $template->provide = ['surfacephp/surface' => $version];
        ensure(!isset($template->repositories), 'User templates must resolve plugins through Composer');
        ensure(
            $zip->addFromString(
                $entry,
                json_encode($template, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
            ),
            'Cannot add template',
        );
        $zip->setExternalAttributesName($entry, ZipArchive::OPSYS_UNIX, 0100644 << 16);
        continue;
    }
    ensure($zip->addFile($path, $entry), "Cannot add $entry");
    if ($entry === 'android/runtime.zip') {
        ensure($zip->setCompressionName($entry, ZipArchive::CM_STORE), 'Cannot store precompressed Android runtime');
    }
    $zip->setExternalAttributesName($entry, ZipArchive::OPSYS_UNIX, fileperms($path) << 16);
}
if ($assets) {
    ensure(
        $zip->addFromString('plugin-assets.json', json_encode($assets, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
        'Cannot add plugin checksums',
    );
    $zip->setExternalAttributesName('plugin-assets.json', ZipArchive::OPSYS_UNIX, 0100644 << 16);
}
ensure($zip->close(), "Cannot write $name");
require_once __DIR__ . '/source-policy.php';
try {
    checkSourceZip("$out/$name");
} catch (Throwable $error) {
    unlink("$out/$name");
    throw $error;
}
$hash = hash_file('sha256', "$out/$name");
file_put_contents("$out/install-$target.txt", "$version $hash\n");
writeJson("$out/release-index.json", [
    'schema' => 1,
    ...($integration === null ? [] : ['integration' => $integration]),
    'releases' => [[
        'version' => $version,
        'artifacts' => [$target => ['url' => $name, 'sha256' => $hash]],
    ]],
]);
copy(ROOT . '/installer/install.sh', "$out/install.sh");
chmod("$out/install.sh", 0755);
if ($target === 'windows-x64') {
    copy(ROOT . '/installer/install.ps1', "$out/install.ps1");
}

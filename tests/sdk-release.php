<?php

declare(strict_types=1);

require __DIR__ . '/support.php';
require __DIR__ . '/../scripts/studio-catalog.php';

function verifyCatalog(object $api): void
{
    ensure(
        count($api->services) === 256 && count(array_unique($api->services)) === 256,
        message: 'Service count mismatch',
    );
    foreach (['listenMouseMove', 'listenScroll', 'listenWheel'] as $name) {
        ensure(in_array("Element.$name", $api->services, true), "Missing Element.$name");
    }
    foreach ([
        'keepAwake',
        'navigationBar',
        'immersive',
        'brightness',
        'gestureExclusion',
        'pictureInPicture',
        'preventScreenshots',
        'privacyShield',
        'homeIndicatorAutoHidden',
    ] as $name) {
        ensure(in_array("Screen.$name", $api->services, true), "Missing Screen.$name");
    }
    foreach ([
        ['components', 'methods',   123, 130],
        ['classes',    'members',   51,  216],
        ['modules',    'functions', 39,  241],
    ] as [$group, $field, $count, $total]) {
        $entries = $api->$group;
        ensure(count($entries) === $count && count(array_unique(array_column($entries, 'name'))) === $count, $group);
        foreach ($entries as $entry) {
            $seen = [];
            foreach ($entry->$field as $member) {
                $key = ($member->kind ?? '') . ':' . $member->name;
                ensure(!isset($seen[$key]) && ($group !== 'modules' || $member->dispatchable === true), "$group $key");
                $seen[$key] = true;
                --$total;
            }
        }
        ensure($total === 0, "$group member count mismatch (expected minus actual: $total)");
    }
    $classes = array_column($api->classes, null, 'name');
    $decoration = $classes['RichDecorationViewProps'] ?? throw new RuntimeException('Missing RichDecorationViewProps');
    $members = array_column($decoration->members, 'kind', 'name');
    ensure(
        ($members['editor'] ?? null) === 'getter' && ($members['getPos'] ?? null) === 'method',
        'RichDecorationViewProps API mismatch',
    );
    $names = array_column($api->components, 'name');
    $components = array_combine($names, $api->components);
    foreach ([
        'View' => [
            ['dragValue', 'canDrop', 'claimTouches', 'keepTouches', 'sharedScope', 'sharedResize', 'contextMenu'],
            [
                'auxClick',
                'dragEnter',
                'dragOver',
                'dragLeave',
                'drop',
                'fileDragOver',
                'responderGrant',
                'responderReject',
                'responderStart',
                'responderMove',
                'responderEnd',
                'responderRelease',
                'responderTerminate',
            ],
            ['dragPreview'],
        ],
        'Input' => [
            ['defaultValue', 'maxLength', 'selectedRange', 'inputAccessoryViewID', 'spellCheck'],
            ['keyPress', 'selectionChange', 'caretMove', 'compositionChange', 'contentSizeChange'],
            [],
        ],
        'NavPage' => [
            ['animation',       'headerBackgroundOnScroll', 'headerTitleAlign'],
            ['transitionStart', 'transitionEnd',            'gestureCancel'],
            ['headerLeft',      'headerRight',              'headerTitle'],
        ],
        'Overlay' => [['closing'], [], []],
        'GpuView' => [['renderer'], ['native', 'error'], []],
        'WebView' => [['urlSchemes'], ['resourceRequest', 'downloadPending', 'download'], []],
        'Scroll' => [['fadingEdgeLength', 'smoothWheel', 'wheelMomentum'], [], []],
        'List' => [
            ['fadingEdgeLength', 'followEndAnimated', 'smoothWheel', 'wheelMomentum'],
            [],
            ['header', 'footer', 'empty'],
        ],
        'ShortcutInput' => [['defaultValue', 'disabled', 'placeholder'], ['change', 'focus', 'blur'], []],
    ] as $name => [$attributes, $events, $slots]) {
        $component = $components[$name] ?? throw new RuntimeException("Missing $name");
        ensure(!array_diff($attributes, array_column($component->props, 'name')), "$name props");
        ensure(!array_diff($events, $component->events), "$name events");
        ensure(!array_diff($slots, $component->slots), "$name slots");
    }
    ensure(
        !array_diff(['NavStack', 'NavPage', 'Dialog', 'List'], $names)
        && !array_intersect(['Stack', 'Screen', 'Modal', 'VirtualList'], $names),
        'Incorrect components',
    );
    $props = array_merge(...array_column($api->components, 'props'));
    $modules = array_column($api->modules, null, 'name');
    foreach ([
        'FileDialog' => ['openFile', 'openFiles', 'openFolder', 'openFolders', 'saveFile'],
        'Photos' => ['pickVideo'],
        'MediaSession' => ['metadata', 'setMetadata', 'playbackState', 'setPlaybackState', 'setActionHandler'],
    ] as $name => $functions) {
        ensure(!array_diff($functions, array_column($modules[$name]->functions, 'name')), "$name functions");
    }
    ensure(count(array_filter($props, fn($p) => $p->kind === 'renderer')) === 39, 'Renderer count mismatch');
}

function selectedPlugin(string $cli, string $work, string $system, string $release): void
{
    $project = "$work/selected plugin";
    run([$cli, 'new', $project]);
    ensure(!is_dir("$project/.surface/packages"), 'New project contains a plugin catalog');
    $manifest = readJson("$project/composer.json");
    ensure(
        !isset($manifest->repositories) && isset($manifest->provide->{'surfacephp/surface'}),
        'Invalid Composer template',
    );
    // Use a single local Composer fixture to avoid network access during release checks.
    $manifest->repositories = [
        [
            'type' => 'path',
            'url' => ROOT . '/plugins/device',
            'options' => ['symlink' => false, 'versions' => ['surfacephp/device' => '0.1.0']],
        ],
        ['packagist.org' => false],
    ];
    writeJson("$project/composer.json", $manifest);
    putenv('COMPOSER_DISABLE_NETWORK=1');
    putenv('SURFACE_PLUGIN_CACHE');
    putenv('SURFACE_PLUGIN_ASSETS=' . realpath($release));
    putenv("SURFACE_PLUGIN_DOWNLOAD_CACHE=$work/cache");
    run([
        ...composerCommand(),
        'require',
        'surfacephp/device',
        '--no-plugins',
        '--no-scripts',
        '--no-interaction',
        '--no-audit',
    ], $project);
    file_put_contents("$project/app.php", <<<'APP'
        <?php
        require getenv('SURFACE_AUTOLOAD');
        require __DIR__.'/vendor/autoload.php';
        $info = Surface\Device\Device::info();
        Surface\App::run(new Surface\Text('device', 'Device plugin: '.$info['platform']));
        APP);
    ensure(str_contains(output([$cli, 'check', $project]), 'Device plugin:'), 'Offline device dispatch failed');
    $out = "$work/Device" . ($system === 'macos' ? '.app' : '');
    run([$cli, 'build', $project, $out]);
    $libraries = [];
    foreach (filesIn($out) as $name => $path) {
        ensure(!str_contains($name, '.surface/'), 'Private catalog leaked into standalone app');
        if (str_contains(basename($name), 'surface_plugin_')) {
            $libraries[] = basename($name);
        }
    }
    ensure(
        $libraries === [match ($system) {
            'linux' => 'libsurface_plugin_device.so',
            'windows' => 'surface_plugin_device.dll',
            'macos' => 'libsurface_plugin_device.dylib',
        }],
        'Incorrect native libraries',
    );
    ensure(count(glob("$work/cache/*/*")) === 1, 'Expected only the selected native library');
    putenv("SURFACE_PLUGIN_ASSETS=$work/unavailable");
    ensure(str_contains(output([$cli, 'check', $project]), 'Device plugin:'), 'Cached device dispatch failed');
}

[, $source, $release] = $argv;
$index = realpath("$release/release-index.json");
$releases = readJson($index)->releases;
ensure(count($releases) === 1, 'Expected one release');
$system = match (PHP_OS_FAMILY) {
    'Linux' => 'linux',
    'Darwin' => 'macos',
    'Windows' => 'windows',
};
$targets = array_filter(array_keys((array) $releases[0]->artifacts), fn($name) => str_starts_with($name, "$system-"));
ensure(count($targets) === 1, 'Missing or ambiguous target');
$target = reset($targets);
$version = trim(file_get_contents("$source/sdk-version"));
$digest = $releases[0]->artifacts->$target->sha256;
ensure(
    $releases[0]->version === $version
    && trim(file_get_contents("$release/install-$target.txt")) === "$version $digest",
    'Installer mismatch',
);
$dir = workspace('release');
$sdk = "$dir/previous sdk";
copyTree($source, $sdk);
file_put_contents("$sdk/sdk-version", "0.0.0\n");
$marker = "$sdk/previous-install";
touch($marker);
$package = new ZipArchive();
ensure($package->open("$release/surface-sdk-$target.zip") === true, 'Invalid SDK archive');
$integration = getenv('GITHUB_REF_NAME') === 'ci/v1-integration' ? getenv('GITHUB_SHA') : null;
ensure(
    (readJson($index)->integration ?? null) === $integration
    && $package->getFromName('integration-commit') === ($integration === null ? false : "$integration\n"),
    'SDK and index channels differ',
);
$withStudio = $package->locateName('studio/start.php') !== false;
if ($withStudio) {
    $studioVersion = readJson(ROOT . '/scripts/component-versions.json')->studio;
    ensure($package->getFromName('studio/component-version') === $studioVersion, 'Wrong Studio component version');
    if ($package->locateName('catalog.sha256') !== false) {
        ensure(
            $package->locateName('local-plugins.php') !== false
            && hash('sha256', (string) $package->getFromName('studio/src/Release.php')) === STUDIO_CATALOG_WORKER,
            'Missing offline Studio integration',
        );
    }
}
if (is_file("$source/android/runtime.json")) {
    ensure(
        $package->statName('android/runtime.zip')['comp_method'] === ZipArchive::CM_STORE,
        'Compressed the Android runtime twice',
    );
}
$package->close();
ensure($withStudio || ($argv[3] ?? '') === '--sdk-only', 'Release must include Studio');
if ($withStudio) {
    directory("$sdk/studio");
    file_put_contents("$sdk/studio/studio-version", '0.0.0');
}
putenv("SURFACE_RELEASE_INDEX=$index");
$cli = realpath("$sdk/surface" . ($system === 'windows' ? '.cmd' : ''));
foreach (['--check' => '0.0.0', $version => $version] as $action => $expected) {
    $args = $action === '--check' && str_contains($version, '-') ? ['--check', $version] : [$action];
    run([$cli, 'upgrade', ...$args]);
    clearstatcache();
    ensure(
        is_file($marker) === ($expected === '0.0.0') && trim(file_get_contents("$sdk/sdk-version")) === $expected,
        'Update mismatch',
    );
    if ($withStudio) {
        ensure(trim(file_get_contents("$sdk/studio/studio-version")) === $expected, 'Studio update mismatch');
        if ($action !== '--check') {
            ensure(file_get_contents("$sdk/studio/component-version") === $studioVersion, 'Wrong Studio after upgrade');
        }
    }
}
if ($withStudio) {
    ensure(is_file("$sdk/studio/start.php") && is_file("$sdk/studio/public/build/app.js"), 'Studio is incomplete');
} else {
    ensure(!is_dir("$sdk/studio") && !is_file("$sdk/studio.sha256"), 'Unexpected private Studio content');
}
if (is_file("$source/android/runtime.json")) {
    $index = readJson("$sdk/android/runtime.json");
    ensure(
        is_executable("$sdk/android/surface-android-libraries")
        && is_executable("$sdk/surface-watch")
        && hash_file('sha256', "$sdk/surface-watch") === hash_file('sha256', "$source/surface-watch")
        && is_file("$sdk/android/host-api.jar")
        && hash_file('sha256', "$sdk/android/host-api.jar") === hash_file('sha256', "$source/android/host-api.jar")
        && hash_file('sha256', "$sdk/android/runtime.zip") === $index->sha256
        && count((array) $index->libraries) === 4
        && !is_dir("$sdk/android/lib"),
        'Incorrect installed Android runtime',
    );
    $runtime = new ZipArchive();
    ensure(
        $runtime->open("$sdk/android/runtime.zip", ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true
        && $runtime->numFiles === 4,
        'Invalid Android runtime archive',
    );
    foreach (['arm64-v8a', 'x86_64'] as $abi) {
        foreach (['libnsh.so', 'libphp.so'] as $file) {
            $name = "lib/$abi/$file";
            $entry = $runtime->getStream($name);
            $hash = hash_init('sha256');
            ensure(
                is_resource($entry)
                && hash_update_stream($hash, $entry) > 0
                && hash_final($hash) === $index->libraries->$name,
                "Incorrect Android runtime library: $name",
            );
            fclose($entry);
        }
    }
    $runtime->close();
}
verifyCatalog(json_decode(output([$cli, '--nsh-api']), flags: JSON_THROW_ON_ERROR));
run([$cli, 'check', 'templates']);
$bundle = "$dir/Minimal" . ($system === 'macos' ? '.app' : '');
run([$cli, 'build', "$sdk/templates", $bundle]);
$runner =
    $bundle . '/' . match ($system) {
        'windows' => 'app.exe',
        'linux' => 'surface.bin',
        'macos' => 'Contents/MacOS/surface.bin',
    };
$core = "$sdk/surface-core." . ($system === 'windows' ? 'exe' : 'bin');
ensure(is_file($runner) && is_file($core), 'Missing application runner');
if ($system === 'macos') {
    run(['codesign', '--verify', '--deep', '--strict', $bundle]);
    ensure(
        filesize($runner) < filesize("$sdk/Surface.app/Contents/MacOS/surface.bin"),
        'Minimal build includes full runtime',
    );
} else {
    ensure(hash_file('sha256', $runner) === hash_file('sha256', $core), 'Wrong runner');
}
// We also keep both SDK versions for rollback. Free the verified minimal
// app before building a second standalone copy with a native library.
removeTree($bundle);
ensure(!is_dir("$sdk/packages") && !is_dir("$sdk/plugins"), 'SDK bundled optional plugins');
if (is_file("$sdk/plugin-assets.json")) {
    selectedPlugin($cli, $dir, $system, $release);
}
run([$cli, 'update', '--rollback']);
clearstatcache();
ensure(is_file($marker) && trim(file_get_contents("$sdk/sdk-version")) === '0.0.0', 'Rollback failed');
if ($withStudio) {
    ensure(trim(file_get_contents("$sdk/studio/studio-version")) === '0.0.0', 'Studio rollback failed');
    ensure(!file_exists("$sdk/studio/component-version"), 'Stale Studio marker after rollback');
}
echo "$target: ZIP upgrade, native catalog, CLI and rollback passed\n";

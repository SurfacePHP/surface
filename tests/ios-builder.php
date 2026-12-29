<?php

declare(strict_types=1);

require __DIR__ . '/process.php';
require ROOT . '/platform/macos/stage-ios.php';
require ROOT . '/scripts/restore-source.php';

function verifyBuilder(string $root, string $stage, string $work): array
{
    mkdir($stage, 0700);
    testProcess(['bash', 'platform/macos/stage-ios.sh', $stage], 90, $root);
    $archive = "$stage/ios-builder.tar.gz";
    $hash = hash_file('sha256', $archive);
    $files = [];
    foreach (iosBuilderSources() as $name => $file) {
        ensure(!preg_match('~\.git|fixture|vendor/|target/~', $name), "Unexpected source: $name");
        $files[$name] = hash_file('sha256', "$root/$name");
    }
    foreach ([
        'Cargo.toml',
        'Cargo.lock',
        'nsh-backend/Cargo.toml',
        'nsh-backend/src/lib.rs',
        'runtime/php_bridge.c',
        'runtime/build.rs',
        'runtime/ios_screen.m',
        'src/DevClient.php',
        'src/PreviewPlugins.php',
        'platform/apple/prepare-app.php',
        'platform/apple/build-php-libs.sh',
        'platform/apple/plugins/SurfaceApplePlugin.h',
        'platform/apple/plugins/SurfaceApplePlugin.m',
        'platform/apple/plugins/select.php',
        'platform/apple/plugins/generate-registry.php',
        'scripts/mobile.php',
        'scripts/mobile-ca.sh',
        'scripts/prepare-nsh.php',
        'scripts/build.php',
        'scripts/cli.php',
        'scripts/plugins.php',
        'examples/counter.php',
        'composer.json',
        'composer.lock',
        'autoload.php',
        'LICENSE',
        'NSH-LICENSE',
    ] as $name) {
        ensure(isset($files[$name]), "Missing source: $name");
    }
    $tree = "$stage/source";
    restorePart($archive, $tree, (object) ['sha256' => $hash, 'files' => $files]);
    $cargo = output(
        ['cargo', 'metadata', '--format-version', '1', '--no-deps', '--locked'],
        $tree,
        array_replace(getenv(), ['CARGO_NET_OFFLINE' => 'true', 'CARGO_TARGET_DIR' => "$work/target"]),
    );
    ensure(
        json_decode($cargo, flags: JSON_THROW_ON_ERROR)->packages[0]->version
        === readJson(ROOT . '/scripts/component-versions.json')->sdk,
        'Wrong SDK version',
    );
    $registry = output([PHP_BINARY, 'platform/apple/plugins/generate-registry.php', 'files', 'device'], $tree);
    ensure(
        str_contains($registry, 'surface_plugin_files_call')
        && str_contains($registry, 'surface_plugin_device_call')
        && is_executable("$stage/build-ios.sh"),
        'Missing registry or launcher',
    );
    echo count($files), " files, SHA-256 $hash\n";
    return [$tree, $hash];
}

$work = temporary(sys_get_temp_dir(), 'apple-builder-');
try {
    [$tree, $first] = verifyBuilder(ROOT, "$work/SDK one", $work);
    copyTree(ROOT . '/platform/macos', "$tree/platform/macos", fn($file) => $file->getFilename() !== 'target');
    foreach ([
        'scripts/auth.json',
        'platform/apple/.env.fixture',
        'nsh-backend/target/fixture.rs',
        'platform/apple/plugins/fixture.key',
        'src/.fixture.php',
        'runtime/cache/fixture.bin',
    ] as $name) {
        directory(dirname("$tree/$name"));
        file_put_contents("$tree/$name", 'synthetic, exclude');
    }
    ensure(verifyBuilder($tree, "$work/SDK two", $work)[1] === $first, 'Inconsistent output');
    unlink("$tree/runtime/php_bridge.c");
    symlink(ROOT . '/runtime/php_bridge.c', "$tree/runtime/php_bridge.c");
    mkdir("$work/rejected");
    [$exit] = testProcess(['bash', 'platform/macos/stage-ios.sh', "$work/rejected"], 90, $tree, check: false);
    ensure($exit !== 0 && !file_exists("$work/rejected/ios-builder.tar.gz"), 'Followed a linked source');
} finally {
    removeTree($work);
}

<?php

declare(strict_types=1);

require __DIR__ . '/process.php';
require __DIR__ . '/android-libraries.php';

function memberHash(ZipArchive $archive, string $path): string
{
    $stream = $archive->getStream($path);
    $hash = hash_init('sha256');
    ensure(hash_update_stream($hash, $stream) === $archive->statName($path)['size'], "Truncated entry: $path");
    fclose($stream);
    return hash_final($hash);
}

[$apk, $template] = array_splice($argv, 1, 2);
$args = options(['source', 'report'], ['build-outputs']);
$source = $args['source'] ?? ROOT;
$version = readJson("$source/scripts/component-versions.json")->sdk;
$tools = (getenv('ANDROID_SDK_ROOT') ?: getenv('ANDROID_HOME')) . '/build-tools/36.0.0';
$id = 'dev.surfacephp.app';
$manifest = verifyBadging(
    output(["$tools/aapt", 'dump', 'badging', $apk]),
    androidSettings($version) + ['SURFACE_ANDROID_APP_ID' => $id],
);
testProcess(["$tools/apksigner", 'verify', $apk], 90);
testProcess(["$tools/zipalign", '-c', '4', $apk], 30);
$zip = apkFile($apk);
$entries = array_keys(apkEntries($zip));
$runtime = templateRuntime($template);
ensure($runtime !== [] && count(preg_grep('~^lib/~', $entries)) === 4, 'Unexpected native contents');
$result = $manifest
+ [
    'id' => $id,
    'apkSha256' => hash_file('sha256', $apk),
    'testSha256' => hash_file('sha256', __FILE__),
    'libraryChecksSha256' => hash_file('sha256', __DIR__ . '/android-libraries.php'),
    'level' => 'build',
    'runtimeArchiveSha256' => hash_file('sha256', "$template/runtime.zip"),
    'apiJarSha256' => hash_file('sha256', "$template/host-api.jar"),
    'compressedRuntimeSha256' => verifyRuntime($zip, $runtime),
];
$api = apkFile("$template/host-api.jar");
$classes = array_values(array_filter(array_keys(apkEntries($api)), fn($name) => !str_ends_with($name, '/')));
sort($classes);
ensure(
    $classes === ['dev/surfacephp/app/SurfacePlugin$WindowProtection.class', 'dev/surfacephp/app/SurfacePlugin.class'],
    'Unexpected compile-only classes',
);
foreach ($classes as $name) {
    $data = $api->getFromName($name);
    ensure(crc32($data) === $api->statName($name)['crc'], "Invalid class: $name");
}
ensure(
    hash_file('sha256', "$template/SurfacePlugin.java") === hash_file(
        'sha256',
        "$source/platform/android/SurfacePlugin.java",
    ),
    'Changed Android API',
);
ensure(
    trim($zip->getFromName('assets/surface-runtime-features')) === 'full'
    && json_decode($zip->getFromName('assets/surface-plugins.json'), flags: JSON_THROW_ON_ERROR) == new stdClass(),
    'Expected plugin-free host',
);
$files = ['autoload.php', 'composer.json', 'composer.lock'];
foreach (filesIn("$source/src") as $file => $_) {
    if (!in_array($file, ['Container.php', 'ContainerException.php', 'ContainerNotFoundException.php'], true)) {
        $files[] = "src/$file";
    }
}
ensure(
    in_array('src/PreviewConnection.php', $files, true)
    && in_array('src/App.php', $files, true)
    && count(preg_grep('~^assets/surface-app/src/~', $entries)) === (count($files) - 3),
    'Different SDK inventory',
);
sort($files);
foreach ($files as $name) {
    $digest = hash_file('sha256', "$source/$name");
    ensure(!is_link("$source/$name") && memberHash($zip, "assets/surface-app/$name") === $digest, "Stale PHP: $name");
    $result['sources'][$name] = $digest;
}
$result['dexCount'] = verifyDex($zip, ['dev.surfacephp.app.SurfaceActivity'], false);
foreach (preg_grep('/^classes\d*\.dex$/D', $entries) as $name) {
    $result['dex'][$name] = memberHash($zip, $name);
}
foreach ([
    'assets/surface-runtime-features',
    'assets/PHP-LICENSE',
    'assets/LIBZIP-LICENSE',
    'assets/OPENSSL-LICENSE',
    'assets/MOZILLA-CA-LICENSE',
    'assets/surface-app/cacert.crt',
    'assets/NSH-LICENSE',
    'assets/SurfacePHP-LICENSE',
    ...array_keys($result['dex']),
] as $name) {
    ensure(hash_file('sha256', "$template/$name") === memberHash($zip, $name), "Template differs: $name");
}
foreach (RUNTIME_LIBS as $name) {
    $result['libraries'][$name] = memberHash($zip, $name);
}
ensure($result['libraries'] == (array) readJson("$template/runtime.json")->libraries, 'Different runtime index');
if (isset($args['build-outputs'])) {
    $strip = getenv('ANDROID_NDK_HOME') . '/toolchains/llvm/prebuilt/linux-x86_64/bin/llvm-strip';
    $cargo = getenv('CARGO_TARGET_DIR') ?: ROOT . '/target';
    $php = getenv('SURFACE_ANDROID_PHP_ROOT') ?: ROOT . '/.surface/android/php-8.5.12';
    $work = temporary(sys_get_temp_dir(), 'host-');
    try {
        foreach (['arm64-v8a' => 'aarch64-linux-android', 'x86_64' => 'x86_64-linux-android'] as $abi => $target) {
            foreach ([
                'libphp.so' => "$php/$abi/install/lib/libphp.so",
                'libnsh.so' => "$cargo/$target/release/libsurface.so",
            ] as $lib => $binary) {
                $key = "lib/$abi/$lib";
                testProcess([$strip, '--strip-unneeded', '-o', "$work/$lib", $binary], 90);
                ensure(
                    hash_file('sha256', "$work/$lib") === $result['libraries'][$key],
                    "Different compiler output: $key",
                );
                $result['buildInputs'][$key] = hash_file('sha256', $binary);
                unlink("$work/$lib");
            }
        }
    } finally {
        removeTree($work);
    }
}
testReport($args['report'], $result);
echo "Verified $id $version, report SHA-256: ", hash_file('sha256', $args['report']), "\n";

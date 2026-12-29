<?php

declare(strict_types=1);

require __DIR__ . '/../../scripts/build.php';
[, $file, $dest, $res, $manifest] = $argv;
$helper = $argv[5] ?? null;
$runtime = [];
$apk = new ZipArchive();
ensure($apk->open($file) === true, 'Invalid APK');
$required = ['classes.dex'];
foreach (['arm64-v8a', 'x86_64'] as $abi) {
    array_push($required, "lib/$abi/libnsh.so", "lib/$abi/libphp.so");
}
$allowed = [
    ...$required,
    'assets/SurfacePHP-LICENSE',
    'assets/NSH-LICENSE',
    'assets/PHP-LICENSE',
    'assets/OPENSSL-LICENSE',
    'assets/LIBZIP-LICENSE',
    'assets/MOZILLA-CA-LICENSE',
    'assets/surface-app/cacert.crt',
    'assets/surface-runtime-features',
];
$names = [];
$host = false;
$protection = false;
for ($i = 0; $i < $apk->numFiles; ++$i) {
    $name = $apk->getNameIndex($i);
    ensure(!isset($names[$name]), "Duplicate entry: $name");
    $names[$name] = true;
    ensure(!preg_match('~^lib/[^/]+/libsurface_plugin_.*\.so$~', $name), 'Template contains native plugins');
    if ($name === 'assets/surface-plugins.json') {
        ensure(
            !json_decode($apk->getFromIndex($i), true, flags: JSON_THROW_ON_ERROR),
            'Template contains Java plugins',
        );
    }
    if ($helper && str_starts_with($name, 'lib/') && in_array($name, $required, true)) {
        $stream = $apk->getStreamIndex($i);
        ensure(is_resource($stream), "Cannot read $name");
        $hash = hash_init('sha256');
        $size = hash_update_stream($hash, $stream);
        fclose($stream);
        ensure($size > 0 && $size === $apk->statIndex($i)['size'], "Truncated runtime: $name");
        $runtime[$name] = hash_final($hash);
        continue;
    }
    if (in_array($name, $allowed, true) || preg_match('/^classes(?:[2-9]\d*|1\d+)?\.dex$/D', $name)) {
        $data = $apk->getFromIndex($i);
        ensure(is_string($data) && strlen($data) === $apk->statIndex($i)['size'], "Cannot read $name");
        $host = $host || str_ends_with($name, '.dex') && str_contains($data, 'Ldev/surfacephp/app/SurfacePlugin;');
        $protection = $protection || str_ends_with($name, '.dex')
            && str_contains($data, 'Ldev/surfacephp/app/SurfacePlugin$WindowProtection;')
            && str_contains($data, 'setPluginProtection');
        directory(dirname("$dest/$name"));
        ensure(file_put_contents("$dest/$name", $data) === strlen($data), "Cannot export $name");
    }
}
ensure(!array_diff($required, array_keys($names)), 'Missing dual-ABI source APK payload');
if ($helper) {
    ensure(count($runtime) === 4, 'Expected both Android runtime architectures');
    run([$helper, '--export-runtime', $file, "$dest/runtime.zip"]);
    writeJson("$dest/runtime.json", ['sha256' => hash_file('sha256', "$dest/runtime.zip"), 'libraries' => $runtime]);
}
if ($host && isset($names['assets/surface-plugins.json'])) {
    ensure($protection, 'Outdated Android host. Rebuild the dual-ABI APK before exporting the template.');
    copy(dirname($manifest) . '/SurfacePlugin.java', "$dest/SurfacePlugin.java");
}
if ($res && is_dir($res)) {
    copyTree($res, "$dest/res");
}
copyTree(__DIR__ . '/res', "$dest/res");
copy($manifest, "$dest/AndroidManifest.xml");

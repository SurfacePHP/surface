<?php

declare(strict_types=1);

require __DIR__ . '/android-apps.php';

function webEntries(ZipArchive $zip): array
{
    $entries = apkEntries($zip);
    foreach ($entries as $name => $index) {
        if (str_ends_with($name, '/')) {
            continue;
        }
        $file = $zip->getStreamIndex($index);
        $crc = hash_init('crc32b');
        $stat = $zip->statIndex($index);
        ensure(
            hash_update_stream($crc, $file) === $stat['size'] && hexdec(hash_final($crc)) === $stat['crc'],
            "Damaged entry: $name",
        );
        fclose($file);
    }
    return array_keys($entries);
}

function webApp(string $name, string $out, array $env): array
{
    $sdk = dirname($env['SURFACE_SDK']);
    $id = "dev.surfacephp.$name";
    $apk = "$out/$name.apk";
    $script = __DIR__ . '/web-frameworks/android.sh';
    testProcess(['bash', $script, $name, $apk], 300, $out, $env);
    $tools = $env['ANDROID_HOME'] . '/build-tools/36.0.0';
    testProcess(["$tools/apksigner", 'verify', $apk], 90, $out, $env);
    $dump = output(["$tools/aapt", 'dump', 'badging', $apk], $out, $env);
    $version = verifyBadging($dump, ['SURFACE_ANDROID_APP_ID' => $id] + $env);
    ensure(
        str_contains(explode("\n", $dump, 2)[0], "compileSdkVersion='36'")
        && str_contains($dump, "name='dev.surfacephp.web.WebActivity'"),
        'Wrong WebView activity or compile SDK',
    );
    $perms = output(["$tools/aapt", 'dump', 'permissions', $apk], $out, $env);
    ensure(
        substr_count($perms, 'uses-permission:') === 1 && str_contains($perms, 'android.permission.INTERNET'),
        'Unexpected permissions',
    );
    $zip = apkFile($apk);
    $paths = webEntries($zip);
    $libs = preg_grep('~^lib/.*[^/]$~D', $paths);
    ensure(count($libs) === 2, 'Unexpected WebView native library set');
    foreach (['arm64-v8a', 'x86_64'] as $arch) {
        $path = "lib/$arch/libsurface_php_cli.so";
        $libraries[$arch] = hash('sha256', $zip->getFromName($path));
        ensure($libraries[$arch] === hash_file('sha256', "$sdk/android/web/$path"), "Wrong PHP CLI: $arch");
    }
    $dex = $zip->getFromName('classes.dex');
    ensure(
        array_values(preg_grep('/\.dex$/D', $paths)) === ['classes.dex']
        && $dex === file_get_contents("$sdk/android/web/dex/classes.dex")
        && array_count_values(iterator_to_array(dexClasses($dex)))['Ldev/surfacephp/web/WebActivity;'] === 1,
        'Wrong WebView DEX',
    );
    ensure(
        $zip->getFromName('assets/web-router.php') === file_get_contents("$sdk/sdk/web-router.php")
        && str_contains($zip->getFromName('assets/router.php'), "'unsafe-eval'") === ($name === 'laravel'),
        'Wrong router or CSP',
    );
    $file = $env['TMPDIR'] . "/$name.zip";
    $stream = $zip->getStream('assets/project.zip');
    ensure(file_put_contents($file, $stream) === $zip->statName('assets/project.zip')['size'], 'Truncated project');
    fclose($stream);
    $project = hash_file('sha256', $file);
    ensure(
        json_decode($zip->getFromName('assets/config.json'), true, flags: JSON_THROW_ON_ERROR) == [
            'public' => 'public',
            'entry' => 'index.php',
            'version' => $project,
        ],
        'Wrong configuration',
    );
    $files = webEntries(apkFile($file));
    $required = $name === 'webplain'
        ? ['public/assets/app.js', 'public/assets/app.css']
        : ['vendor/autoload.php', 'public/upload.js', 'report.php'];
    if ($name === 'symfony') {
        array_push($required, 'public/stimulus.js', 'public/live.js');
    }
    ensure(
        !array_diff(['public/index.php', ...$required], $files)
        && !preg_grep('~^(?:\.surface/|\.git/|\.env|node_modules/)|\.(?:keystore|jks)$~D', $files),
        'Missing assets or leaked development files',
    );
    return (
        $version
        + compact('id', 'libraries', 'project')
        + [
            'status' => 'PASS',
            'files' => count($files),
            'apkSha256' => hash_file('sha256', $apk),
            'script' => hash_file('sha256', $script),
        ]
    );
}

[$cli, $out, $apps, $env] = appArguments($argv, ['webplain', 'laravel', 'symfony'], true);
$version = trim(file_get_contents(dirname($cli) . '/sdk-version'));
$result = [
    'host' => php_uname(),
    'sdkSha256' => hash_file('sha256', $cli),
    'sdk' => $version,
    'command' => $argv,
    'runnerSha256' => hash_file('sha256', __FILE__),
];
$work = temporary(sys_get_temp_dir(), 'Surface Web Ω ');
$failed = false;
try {
    $env =
        [
            'HOME' => $work,
            'TMPDIR' => $work,
            'XDG_CACHE_HOME' => "$work/cache",
            'COMPOSER_HOME' => "$work/composer",
            'LANG' => 'C.UTF-8',
        ]
        + androidSettings($version)
        + $env;
    foreach ($apps as $name) {
        try {
            $row = webApp($name, $out, $env);
        } catch (Throwable $error) {
            $failed = true;
            $row = ['status' => 'FAIL', 'reason' => $error->getMessage()];
        }
        $result['cases'][$name] = $row;
        echo "$name ", json_encode($row, JSON_THROW_ON_ERROR), "\n";
        writeJson("$out/results.json", $result);
    }
} finally {
    removeTree($work);
}
exit((int) $failed);

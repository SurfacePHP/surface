<?php

declare(strict_types=1);

function checkAndroidProject(Acceptance $session, string $project, string $group): array
{
    $id = 'dev.surfacephp.test.p' . str_replace('-', '', $group);
    $admob = 'ca-app-pub-3940256099942544~3347511713';
    $env =
        ['SURFACE_ANDROID_APP_ID' => $id, 'SURFACE_ANDROID_LABEL' => 'Surface Test', 'SURFACE_ADMOB_APP_ID' => $admob]
        + androidSettings($session->report['version'])
        + array_intersect_key(getenv(), array_flip([
            'ANDROID_HOME',
            'ANDROID_SDK_ROOT',
            'JAVA_HOME',
            'GRADLE',
            'GRADLE_USER_HOME',
        ]));
    $cmd = [$session->cli, 'check', $project, '--platform', 'android'];
    $registry = $native = [];
    $expected = ['android.permission.INTERNET'];
    $deps = false;
    foreach ($session->entries as $name => $meta) {
        if (!isset($meta->android)) {
            if (isset($meta->plugin)) {
                $native[] = $meta->plugin;
            }
            continue;
        }
        $registry[$meta->plugin] = $meta->android->class;
        $deps = $deps || ($meta->android->maven ?? false);
        array_push($expected, ...$meta->android->permissions ?? []);
        if ($meta->android->generatedLibraries ?? false) {
            $fixture = $session->fixtures['android'][$name] ?? null;
            if (!$fixture) {
                throw new AcceptanceBlocked("Supply synthetic $name resources via --fixtures");
            }
            $session->command($cmd, env: $env, expect: 'Missing or unsafe Android library');
            $input = dirname($project) . '/input.json';
            file_put_contents($input, str_replace(
                '%APPLICATION_ID%',
                $id,
                json_encode($fixture['input'], JSON_THROW_ON_ERROR),
            ));
            $tool = $fixture['command'];
            ensure((bool) preg_match('/^[a-z][a-z0-9-]+$/D', $tool), 'Invalid configuration tool');
            $session->php("$project/vendor/surfacephp/$name/bin/$tool", [$input, $id], $env, $project);
            $session->command(
                $cmd,
                env: ['SURFACE_ANDROID_APP_ID' => "$id.other"] + $env,
                expect: 'Missing or unsafe Android library',
            );
        }
    }
    sort($native);
    if (isset($session->entries['admob'])) {
        $session->command(
            $cmd,
            env: ['SURFACE_ADMOB_APP_ID' => 'invalid'] + $env,
            expect: 'Missing or invalid SURFACE_ADMOB_APP_ID',
        );
    }
    ensure(str_contains($session->command($cmd, env: $env), 'Android plugin configuration OK'), 'Android check failed');
    $discovered = json_decode($session->php('plugins.php', ['discover', $project], $env), flags: JSON_THROW_ON_ERROR);
    $java = $rust = [];
    foreach ($discovered as $plugin => $spec) {
        if ($spec) {
            $java[$plugin] = $spec->class;
        } else {
            $rust[] = $plugin;
        }
    }
    sort($rust);
    ensure($java == $registry && $rust === $native, 'Android discovery mismatch');
    $result = ['registry' => (object) $registry, 'native' => $native, 'id' => $id];
    if (isset($session->args['check-only'])) {
        return $result;
    }
    $sdk = $env['ANDROID_SDK_ROOT'] ?? $env['ANDROID_HOME'] ?? '';
    if (!$sdk || !is_file("$sdk/platforms/android-36/android.jar")) {
        throw new AcceptanceBlocked('Set ANDROID_HOME to a local Android SDK 36 installation');
    }
    if (
        $deps
        && testProcess(['sh', '-c', 'command -v "$1"', 'check', $env['GRADLE'] ?? 'gradle'], 5, check: false)[0] !== 0
    ) {
        throw new AcceptanceBlocked('Set GRADLE to Gradle 8.14.5 and prefetch dependencies');
    }
    $apk = dirname($project) . "/$group.apk";
    $session->command([$session->cli, 'build', $project, $apk, '--platform', 'android'], env: $env, timeout: 720);
    $tools = "$sdk/build-tools/36.0.0";
    $session->command(["$tools/apksigner", 'verify', $apk], env: $env);
    $zip = apkFile($apk);
    $result['compressedRuntimeSha256'] = verifyRuntime($zip, (array) $session->report['androidRuntime']);
    $result += verifyBadging($session->command(["$tools/aapt", 'dump', 'badging', $apk]), $env);
    $dump = $session->command(["$tools/aapt", 'dump', 'permissions', $apk]);
    $tree = $session->command(["$tools/aapt", 'dump', 'xmltree', $apk, 'AndroidManifest.xml']);
    ensure(in_array("package: $id", explode("\n", $dump), true), 'Wrong APK ID');
    preg_match_all("/uses-permission: name='([^']+)'/", $dump, $matches);
    $permissions = array_unique($matches[1]);
    sort($permissions);
    foreach (['push' => 'POST_NOTIFICATIONS', 'speech' => 'RECORD_AUDIO'] as $plugin => $permission) {
        if (isset($session->entries[$plugin])) {
            $expected[] = "android.permission.$permission";
        }
    }
    $unexpected = array_values(array_diff($permissions, $expected));
    $sensitive = [
        'READ_PHONE_STATE',
        'READ_EXTERNAL_STORAGE',
        'WRITE_EXTERNAL_STORAGE',
        'READ_CONTACTS',
        'WRITE_CONTACTS',
        'ACCESS_FINE_LOCATION',
        'ACCESS_COARSE_LOCATION',
        'ACCESS_BACKGROUND_LOCATION',
        'CAMERA',
        'RECORD_AUDIO',
        'BLUETOOTH_SCAN',
        'BLUETOOTH_CONNECT',
        'NFC',
        'VIBRATE',
    ];
    ensure(
        !array_diff($expected, $permissions)
        && !array_intersect($unexpected, array_map(fn($p) => "android.permission.$p", $sensitive)),
        'Missing permission or undeclared sensitive permission',
    );
    $services = substr_count($tree, 'E: service ');
    ensure(
        $deps || !$unexpected && $services === (int) isset($registry['background_tasks']),
        'Unexpected service or permission',
    );
    ensure(
        str_contains($tree, 'dev.surfacephp.plugins.background_tasks.DeferredJob')
            === isset($registry['background_tasks'])
        && str_contains($tree, $admob) === isset($registry['admob']),
        'Service or AdMob configuration mismatch',
    );
    $paths = array_keys(apkEntries($zip));
    $base = 'assets/surface-app/app/project/';
    foreach ($paths as $path) {
        ensure(
            basename($path) !== 'host-api.jar'
            && (
                !str_starts_with($path, $base)
                || !preg_match('~^\.surface/|^\.env|\.(aar|jar|dex|keystore|jks|key)$~D', substr($path, strlen($base)))
            ),
            "Leaked input: $path",
        );
    }
    ensure(
        json_decode($zip->getFromName('assets/surface-plugins.json'), flags: JSON_THROW_ON_ERROR) == (object) $registry,
        'Unexpected Java registry',
    );
    foreach ($session->entries ? ['app.php', 'vendor/composer/installed.json'] : ['app.php'] as $file) {
        ensure($zip->getFromName($base . $file) === file_get_contents("$project/$file"), "Changed APK contents: $file");
    }
    $result['dexCount'] = verifyDex($zip, array_values($registry), isset($registry['qr_scanner']));
    $extraJni = [];
    foreach (['arm64-v8a', 'x86_64'] as $abi) {
        $libs = array_map('basename', preg_grep("~^lib/$abi/~", $paths));
        $required = ['libphp.so', 'libnsh.so'];
        foreach ($native as $plugin) {
            $file = "libsurface_plugin_$plugin.so";
            $required[] = $file;
            ensure(
                hash('sha256', $zip->getFromName("lib/$abi/$file")) === $session->libraries["android/$abi/$file"],
                "Changed library: $file",
            );
        }
        $extra = array_diff($libs, $required);
        ensure(
            !array_diff($required, $libs) && !preg_grep('/^libsurface_plugin_/', $extra) && (!$extra || $deps),
            "Unexpected $abi libraries",
        );
        sort($extra);
        $extraJni[$abi] = $extra;
    }
    $zip->close();
    if (isset($session->args['keep-apks'])) {
        directory("$session->out/apks");
        copy($apk, "$session->out/apks/$group.apk");
    }
    return (
        $result
        + compact('permissions', 'extraJni', 'services')
        + ['mergedPermissions' => $unexpected, 'bytes' => filesize($apk), 'apkSha256' => hash_file('sha256', $apk)]
    );
}

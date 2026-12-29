<?php

declare(strict_types=1);

require_once __DIR__ . '/process.php';
require_once __DIR__ . '/android-libraries.php';

const GO_SOURCE = ROOT . '/apps/surface-go';

const APP_SOURCES = [
    'counter' => ['app', null, []],
    'device' => ['device', ROOT . '/examples/device', ['device']],
    'native' => ['nativeapi', ROOT . '/examples/nsh-native.php', []],
    'todo' => ['todo', ROOT . '/examples/todo', []],
    'window' => ['window', ROOT . '/examples/window', []],
    'adaptive' => ['adaptive', ROOT . '/examples/adaptive', []],
    'plugins' => [
        'plugins',
        __DIR__ . '/runtime/android-plugins',
        ['background-tasks', 'ble', 'device', 'force-update', 'nfc', 'screenshots', 'shortcuts', 'text-to-speech'],
    ],
    'intents' => ['intents', __DIR__ . '/runtime/android-intents', null],
    'features' => [
        'features',
        __DIR__ . '/runtime/android-features',
        [
            'editor',
            'rich-editor',
            'terminal',
            'charts',
            'math',
            'syntax-highlight',
            'emoji-picker',
            'push',
            'photos',
            'speech',
        ],
    ],
    'actions' => [
        'actions',
        __DIR__ . '/runtime/android-actions',
        [
            'background-tasks',
            'ble',
            'camera',
            'clipboard',
            'force-update',
            'location',
            'native-maps',
            'network',
            'nfc',
            'notifications',
            'permissions',
            'qr-scanner',
            'share',
            'shortcuts',
            'text-to-speech',
        ],
    ],
    'checks' => ['checks', __DIR__ . '/runtime/android-checks', null],
    'extensions' => [
        'extensions',
        __DIR__ . '/runtime/plugin-extensions',
        ['files', 'haptics', 'screenshots', 'share'],
    ],
    'storage' => ['teststorage', __DIR__ . '/runtime/secure-storage', ['secure-storage']],
    'admob' => ['demoannouncements', __DIR__ . '/runtime/admob', ['admob']],
    'biometrics' => ['bioprobe', __DIR__ . '/runtime/biometrics', ['biometrics']],
    'radio' => ['pluginsprobe', __DIR__ . '/runtime/android-radio', null],
    'go' => ['go', GO_SOURCE, null],
    'dev' => ['client', null, ['qr-scanner', 'force-update', 'device']],
    'custom' => ['custom', null, ['qr-scanner', 'force-update', 'device', 'dev-client']],
];

function appArguments(array $argv, array $names, bool $web): array
{
    ensure(count($argv) >= 3, 'Expected SDK and output directory');
    $cli = realpath($argv[1]);
    ensure(
        $cli && is_executable($cli) && is_file(dirname($cli) . '/android/build-apk.sh'),
        'Missing SDK or Android template',
    );
    $out = $argv[2];
    $selected = [];
    $fixtures = getenv('SURFACE_WEB_FIXTURES');
    for ($i = 3; $i < count($argv); $i += 2) {
        $value = $argv[$i + 1];
        if ($web && $argv[$i] === '--fixtures') {
            $fixtures = $value;
        } else {
            ensure(
                $argv[$i] === '--app' && in_array($value, $names, true) && !in_array($value, $selected, true),
                'Invalid app selection',
            );
            $selected[] = $value;
        }
    }
    $selected = $selected ?: $names;
    ensure(!$web || !array_diff($selected, ['webplain']) || $fixtures && is_dir($fixtures), 'Supply --fixtures');
    umask(0077);
    ensure(
        $out !== '' && !is_link($out) && !file_exists($out) && mkdir($out, 0700, true),
        'Supply a new output folder',
    );
    $env = array_intersect_key(getenv(), array_flip([
        'ANDROID_HOME',
        'ANDROID_SDK_ROOT',
        'JAVA_HOME',
        'LANG',
        'PATH',
        'TMPDIR',
        'GRADLE',
        'GRADLE_USER_HOME',
        'SURFACE_LOCAL_RELEASE',
    ]));
    $env['ANDROID_HOME'] ??= $env['ANDROID_SDK_ROOT'];
    if ($web && $fixtures) {
        $env['SURFACE_WEB_FIXTURES'] = realpath($fixtures);
    }
    $env['SURFACE_SDK'] = $cli;
    $env['COMPOSER_DISABLE_NETWORK'] = '1';
    return [$cli, realpath($out), $selected, $env];
}

function inspectAndroidApp(string $apk, string $project, string $name, array $env, array $required): array
{
    $tools = $env['ANDROID_HOME'] . '/build-tools/36.0.0';
    $sdk = dirname($env['SURFACE_SDK']);
    $dump = output(["$tools/aapt", 'dump', 'badging', $apk]);
    $result = verifyBadging($dump, $env);
    $zip = apkFile($apk);
    $paths = array_keys(apkEntries($zip));
    $result['compressedRuntimeSha256'] = verifyRuntime($zip, templateRuntime("$sdk/android"));
    if (in_array($name, ['admob', 'go', 'counter'], true)) {
        $manifest = output(["$tools/aapt", 'dump', 'xmltree', $apk, 'AndroidManifest.xml']);
        foreach (['com.google.android.gms.ads.APPLICATION_ID', 'ca-app-pub-3940256099942544~3347511713'] as $marker) {
            ensure(str_contains($manifest, $marker) === ($name === 'admob'), 'Incorrect AdMob metadata');
        }
    }
    $packages = $java = $native = [];
    foreach ($required ? readJson("$project/vendor/composer/installed.json")->packages : [] as $item) {
        ensure(!isset($packages[$item->name]), 'Duplicate Composer package');
        $packages[$item->name] = $item->version;
        $meta = $item->extra->surfacephp ?? null;
        if (isset($meta->android)) {
            $java[$meta->plugin] = $meta->android->class;
        } elseif (isset($meta->plugin)) {
            $native[] = $meta->plugin;
        }
    }
    sort($native);
    ensure(
        count($packages) === count($required) && !array_diff($required, array_keys($packages)),
        'Unexpected Composer packages',
    );
    ensure(
        json_decode($zip->getFromName('assets/surface-plugins.json'), flags: JSON_THROW_ON_ERROR) == (object) $java,
        'Unexpected Java registry',
    );
    $result['dexCount'] = verifyDex($zip, array_values($java), isset($java['qr_scanner']));
    $libs = ['libnsh.so', 'libphp.so', ...array_map(fn($key) => "libsurface_plugin_$key.so", $native)];
    foreach (['arm64-v8a', 'x86_64'] as $abi) {
        $actual = array_map('basename', preg_grep("~^lib/$abi/~", $paths));
        ensure(count($actual) === count($libs) && !array_diff($libs, $actual), "Wrong libraries for $abi");
    }
    $base = 'assets/surface-app/';
    $app = $base . 'app/project/';
    if ($name === 'custom' || $name === 'dev') {
        ensure(
            in_array($base . 'app/dev.php', $paths, true) && !preg_grep("~^$app~", $paths),
            'Leaked project into Dev Client',
        );
        $launcher = $name === 'custom' ? "$project/vendor/surfacephp/dev-client" : "$sdk/sdk";
        ensure(
            $zip->getFromName($base . 'src/DevClient.php') === file_get_contents("$launcher/src/DevClient.php")
            && str_contains($dump, 'application-icon-') === ($name === 'custom'),
            'Wrong launcher or icon',
        );
    } else {
        ensure($zip->getFromName($app . 'app.php') === file_get_contents("$project/app.php"), 'Missing project entry');
    }
    if ($name === 'checks' || $name === 'plugins') {
        ensure(
            trim($zip->getFromName($app . 'vendor/surface-test-build.txt')) === (string) $result['versionCode'],
            'Wrong test build',
        );
    }
    if ($name === 'go') {
        ensure(
            count($java) === 22
            && $native === ['device']
            && count($packages) === 33
            && str_contains($dump, 'application-icon-')
            && trim($zip->getFromName($app . 'vendor/surface-version.txt')) === $result['versionName'],
            'Wrong Go catalog, icon or version',
        );
    }
    if ($name === 'counter') {
        $perms = output(["$tools/aapt", 'dump', 'permissions', $apk]);
        ensure(
            substr_count($perms, 'uses-permission:') === 1
            && str_contains($perms, 'android.permission.INTERNET')
            && !str_contains($manifest, 'E: service ')
            && !preg_grep('/ZXing/', $paths),
            'Unused plugin permissions, services or ZXing',
        );
    }
    return $result
    + [
        'id' => $env['SURFACE_ANDROID_APP_ID'],
        'apkSha256' => hash_file('sha256', $apk),
        'registry' => (object) $java,
        'packages' => (object) $packages,
        'native' => $native,
    ];
}

function buildAndroidApp(string $cli, string $out, string $name, array $env): array
{
    [$suffix, $source, $packages] = APP_SOURCES[$name];
    $project = "$out/Проект $name";
    $sdk = dirname($cli);
    $apk = "$out/$name.apk";
    ensure(!file_exists($apk) && !is_link($apk), 'Use a new APK path');
    $env += androidSettings(trim(file_get_contents("$sdk/sdk-version")));
    $env['SURFACE_ANDROID_APP_ID'] = "dev.surfacephp.$suffix";
    $env['SURFACE_ANDROID_LABEL'] = 'Surface ' . ucfirst($name);
    testProcess([$cli, 'new', $project], 120, $out, $env);
    if ($source) {
        copy(is_dir($source) ? "$source/app.php" : $source, "$project/app.php");
    }
    if (in_array($name, ['actions', 'admob', 'biometrics'], true)) {
        copy(__DIR__ . '/runtime/operations.php', "$project/operations.php");
    }
    if ($name === 'admob') {
        $env['SURFACE_ADMOB_APP_ID'] = 'ca-app-pub-3940256099942544~3347511713';
    }
    $packages ??= preg_grep('~^surfacephp/~', array_keys((array) readJson("$source/composer.json")->require));
    $required = array_values(array_map(fn($p) => str_contains($p, '/') ? $p : "surfacephp/$p", $packages));
    if ($required) {
        testProcess([$cli, 'plugin', 'add', ...$required], 180, $project, $env);
    }
    if ($name === 'checks' || $name === 'plugins') {
        file_put_contents("$project/vendor/surface-test-build.txt", $env['SURFACE_ANDROID_VERSION_CODE'] . "\n");
    }
    $trace = $name === 'window' && is_file(__DIR__ . '/runtime/fold-probe/composer.json');
    if ($trace) {
        $file = "$project/app.php";
        $observer = <<<'PHP'
            $screen = App::screen();
                $trace = getenv('SURFACE_DATA_DIR') . '/fold-count';
                $features = $screen?->foldingFeatures ?? [];
                file_put_contents($trace, (string) count($features));
            PHP;
        $code = str_replace('$screen = App::screen();', $observer, file_get_contents($file), $hits);
        ensure($hits === 1, 'Window example changed');
        $request = "\\Surface\\Native::request('test_folds', 'observe')->then(static fn() => null);";
        file_put_contents($file, "$code\n$request\n");
    }
    if ($name === 'storage' || $trace) {
        $helper = $trace ? 'fixture/test-folds' : 'fixture/test-storage';
        $folder = basename($helper);
        copyTree(__DIR__ . '/runtime/' . ($trace ? 'fold-probe' : 'keystore-fixture'), "$out/$folder");
        $manifest = readJson("$project/composer.json");
        // Window starts without managed packages, repositories or a lock file.
        if ($trace) {
            ensure(!$required && !file_exists("$project/composer.lock"), 'Unexpected window dependencies');
            $manifest->repositories = [['packagist.org' => false]];
            $manifest->provide = ['surfacephp/surface' => trim(file_get_contents("$sdk/sdk-version"))];
        }
        array_unshift($manifest->repositories, [
            'type' => 'path',
            'url' => "../$folder",
            'options' => ['symlink' => false, 'reference' => 'config', 'versions' => [$helper => '1.0.0']],
        ]);
        $manifest->require->$helper = '1.0.0';
        writeJson("$project/composer.json", $manifest);
        testProcess(
            [
                "$sdk/php.bin",
                '-n',
                "$sdk/composer.phar",
                'update',
                ...($trace ? [] : [$helper]),
                '--no-scripts',
                '--no-plugins',
                '--no-cache',
                '--no-audit',
            ],
            120,
            $project,
            ['LD_LIBRARY_PATH' => "$sdk/lib", 'COMPOSER_ROOT_VERSION' => 'dev-main'] + $env,
        );
        $required[] = $helper;
    }
    $dev = $name === 'dev' || $name === 'custom';
    if ($name === 'go') {
        copy(GO_SOURCE . '/Servers.php', "$project/Servers.php");
        copyTree(GO_SOURCE . '/branding/android', "$project/branding/android");
        $pair = output(
            [
                'bash',
                '-euc',
                'root="$1"; project="$2"; source "$3"; echo "$version $code"',
                'version',
                ROOT,
                $project,
                GO_SOURCE . '/version.sh',
            ],
            $out,
            $env,
        );
        [$version, $code] = explode(' ', trim($pair));
        ensure((string) androidVersionCode($version) === $code, 'Go version mismatch');
        $env =
            ['SURFACE_ANDROID_GO' => '1', 'SURFACE_FULL_RUNTIME' => '1', 'SURFACE_ANDROID_LABEL' => 'Surface Go']
            + androidSettings($version)
            + $env;
    } elseif ($dev) {
        $env['SURFACE_ANDROID_LABEL'] = 'Probe';
        if ($name === 'custom') {
            $versions = array_column(readJson("$project/vendor/composer/installed.json")->packages, 'version', 'name');
            $env = androidSettings($versions['surfacephp/dev-client']) + $env;
        }
    }
    testProcess([$cli, 'check', $project, '--platform', 'android'], 120, $out, $env);
    testProcess([$cli, 'build', $project, $apk, '--platform', 'android', ...($dev ? ['--dev'] : [])], 480, $out, $env);
    return inspectAndroidApp($apk, $project, $name, $env, $required);
}

if (realpath($argv[0]) === __FILE__) {
    [$cli, $out, $apps, $env] = appArguments($argv, array_keys(APP_SOURCES), false);
    mkdir("$out/home", 0700);
    $env += ['HOME' => "$out/home", 'XDG_CACHE_HOME' => "$out/home/.cache", 'COMPOSER_HOME' => "$out/home/composer"];
    $failed = false;
    foreach ($apps as $name) {
        echo "Building $name\n";
        try {
            $results[$name] = ['status' => 'PASS'] + buildAndroidApp($cli, $out, $name, $env);
        } catch (Throwable $error) {
            $failed = true;
            $results[$name] = ['status' => 'FAIL', 'error' => $error->getMessage()];
            fwrite(STDERR, "$error\n");
        }
        writeJson("$out/results.json", $results);
        echo "$name {$results[$name]['status']}\n";
    }
    exit((int) $failed);
}

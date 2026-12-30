<?php

declare(strict_types=1);

require_once __DIR__ . '/ios-probes.php';

function privacyValue(DOMElement $node): mixed
{
    if ($node->tagName === 'dict') {
        $result = new stdClass();
        for ($key = $node->firstElementChild; $key; $key = $value->nextElementSibling) {
            $value = $key->nextElementSibling;
            ensure(
                $key->tagName === 'key' && $value && !property_exists($result, $key->textContent),
                'Malformed plist entry',
            );
            $result->{$key->textContent} = privacyValue($value);
        }
        return $result;
    }
    if ($node->tagName === 'array') {
        $list = [];
        for ($child = $node->firstElementChild; $child; $child = $child->nextElementSibling) {
            $list[] = privacyValue($child);
        }
        return $list;
    }
    return match ($node->tagName) {
        'string' => $node->textContent,
        'integer' => (int) $node->textContent,
        'true' => true,
        'false' => false,
        default => throw new RuntimeException('Unsupported plist value'),
    };
}

function privacyInfo(string $file): object
{
    $doc = new DOMDocument();
    ensure($doc->load($file, LIBXML_NONET) && $doc->documentElement->tagName === 'plist', 'Invalid Info.plist');
    return privacyValue($doc->documentElement->firstElementChild);
}

function privacyTool(string $name, array $args): void
{
    $root = getenv('FIXTURE');
    $file = realpath(array_pop($args));
    ensure(
        $root && $file && is_file("$root/.fixture") && str_starts_with($file, "$root/"),
        'Invalid synthetic SDK path',
    );
    if ($name === 'codesign') {
        ensure(
            in_array(
                $args,
                [
                    ['--force',  '--sign', '-'],
                    ['--verify', '--deep', '--strict'],
                ],
                true,
            ),
            'Unexpected signing request',
        );
        return;
    }
    ensure($name === 'plutil' && basename($file) === 'Info.plist', 'Expected plist tool');
    if ($args === ['-convert', 'xml1']) {
        $info = readJson($file);
    } else {
        $info = privacyInfo($file);
        [$op, $key] = $args;
        if ($op === '-remove') {
            ensure(count($args) === 2 && property_exists($info, $key), 'Missing plist key');
            unset($info->$key);
        } else {
            ensure(
                in_array($op, ['-insert', '-replace'], true)
                && count($args) === 4
                && property_exists($info, $key) === ($op === '-replace'),
                'Unexpected plist operation',
            );
            $info->$key = match ($args[2]) {
                '-string' => $args[3],
                '-json' => json_decode($args[3], flags: JSON_THROW_ON_ERROR),
                '-bool' => $args[3] === 'YES',
            };
        }
    }
    file_put_contents($file, probePlist((array) $info));
}

function privacyPackaging(string $work, ?string $runtime): void
{
    $sdk = "$work/sdk";
    $template = "$sdk/Surface.app";
    $app = "$template/Contents";
    touch("$work/.fixture");
    foreach (['MacOS', 'Resources/app', 'Frameworks'] as $name) {
        directory("$app/$name");
    }
    foreach (['plugins.php', 'cli.php'] as $name) {
        copy(ROOT . "/scripts/$name", "$sdk/$name");
    }
    copy(ROOT . '/platform/macos/package.php', "$sdk/package.php");
    copy(ROOT . '/platform/macos/Info.plist', "$app/Info.plist");
    file_put_contents("$sdk/surface-core.bin", 'core');
    file_put_contents("$app/MacOS/surface.bin", 'full');
    foreach (['plutil', 'codesign'] as $tool) {
        file_put_contents(
            "$sdk/$tool",
            "#!/bin/sh\nexec "
            . escapeshellarg(PHP_BINARY)
            . ' '
            . escapeshellarg(__FILE__)
            . " --tool $tool \"\$@\"\n",
        );
        chmod("$sdk/$tool", 0700);
    }
    file_put_contents("$sdk/composer", "#!/bin/sh\ntouch \"\$FIXTURE/composer-invoked\"\nexit 90\n");
    chmod("$sdk/composer", 0700);
    $files = ['autoload.php', 'vendor/autoload.php', 'vendor/composer/autoload_real.php', 'src/App.php'];
    if ($runtime === null) {
        $runtime = "$app/Resources/sdk";
        foreach ($files as $name) {
            directory(dirname("$runtime/$name"));
            file_put_contents("$runtime/$name", "<?php // prebuilt $name");
        }
    }
    $runtime = realpath($runtime);
    ensure($runtime !== false, 'Missing PHP runtime');
    foreach ($files as $name) {
        $inputs[$name] = hash_file('sha256', "$runtime/$name");
    }
    echo 'Runtime files: ', json_encode($inputs, JSON_THROW_ON_ERROR), "\n";
    $cache = "$sdk/plugins/macos/" . php_uname('m');
    directory($cache);
    $project = "$work/Fixture Ω";
    directory("$project/vendor/composer");
    file_put_contents("$project/app.php", '<?php');
    file_put_contents("$project/.env.local", 'fixture');
    $env = [
        'HOME' => $work,
        'TMPDIR' => $work,
        'FIXTURE' => $work,
        'COMPOSER_DISABLE_NETWORK' => '1',
        'PATH' => "$sdk:" . getenv('PATH'),
    ];
    $count = 0;
    $package = static function (
        string $target,
        array $plugins,
        array $settings,
        array $expected,
        ?string $forbidden = null,
    ) use (&$count, $cache, $project, $work, $sdk, $template, $runtime, $env, $inputs): void {
        ++$count;
        $packages = $libs = [];
        foreach ($plugins as $slug) {
            $folder = in_array($slug, ['audio-recorder', 'sensors'], true) ? 'packages' : 'plugins';
            $packages[] = $item = readJson(ROOT . "/$folder/$slug/composer.json");
            if ($id = $item->extra->surfacephp->plugin ?? null) {
                $libs[] = $name = "libsurface_plugin_$id.dylib";
                file_put_contents("$cache/$name", 'inert library');
            }
        }
        writeJson("$project/vendor/composer/installed.json", compact('packages'));
        $bundle = "$work/Application $count.app";
        if ($target === 'macos') {
            $cmd = [PHP_BINARY, "$sdk/package.php", $template, $project, $bundle];
            $plist = "$bundle/Contents/Info.plist";
        } else {
            mkdir($bundle, 0700);
            $cmd = [
                PHP_BINARY,
                ROOT . '/platform/apple/prepare-app.php',
                ROOT,
                $bundle,
                $project,
                'iPhoneSimulator',
                '17.0',
                '18.0',
                $runtime,
            ];
            $plist = "$bundle/Info.plist";
        }
        [$code, , $err] = testProcess($cmd, 60, $work, $settings + $env, false);
        ensure(!file_exists("$work/composer-invoked"), 'Installed SDK invoked Composer');
        if ($forbidden !== null) {
            ensure(
                $code > 0 && str_contains($err, $forbidden) && !file_exists($plist),
                "Expected rejection: $target $forbidden: $err",
            );
            echo "$target rejected $forbidden\n";
            return;
        }
        ensure($code === 0, "$target case $count: $err");
        $info = privacyInfo($plist);
        $reasons = array_filter(
            (array) $info,
            fn($key) => str_ends_with($key, 'UsageDescription'),
            ARRAY_FILTER_USE_KEY,
        );
        ensure(
            !array_diff_key($expected, $reasons) && !array_diff_key($reasons, $expected),
            "Unexpected usage descriptions: $target $count",
        );
        foreach ($reasons as $key => $text) {
            ensure(
                trim($text) !== '' && ($expected[$key] === null || $text === $expected[$key]),
                "Unexpected description: $key",
            );
        }
        $actual = [];
        foreach (filesIn($bundle) as $name => $file) {
            ensure(basename($name) !== '.env.local', 'Bundled environment file');
            if (str_starts_with($name, 'Contents/Frameworks/')) {
                ensure(str_ends_with($name, '.dylib'), "Non-code in Frameworks: $name");
            }
            if (str_ends_with($name, '.dylib')) {
                ensure(dirname($name) === 'Contents/Frameworks/plugins', 'Plugin outside signed code directory');
                $actual[] = basename($name);
            }
        }
        if ($target === 'macos') {
            sort($actual);
            sort($libs);
            ensure($actual === $libs, 'Unexpected plugins');
            $metadata = readJson("$bundle/Contents/Resources/app-info.json");
            ensure(
                $metadata->id === $info->CFBundleIdentifier
                && $metadata->name === $info->CFBundleDisplayName
                && $metadata->version === $info->CFBundleShortVersionString
                && $metadata->build === (int) $info->CFBundleVersion
                && $metadata->development === (($settings['SURFACE_APPLE_RELEASE'] ?? '') !== '1'),
                'Desktop App.info disagrees with Info.plist',
            );
            $update = "$bundle/Contents/Resources/plugins/force-update.json";
            $build = $settings['SURFACE_APP_BUILD'] ?? null;
            if ($build !== null && in_array('force-update', $plugins, true)) {
                ensure(
                    (array) readJson($update) === [
                        'build' => $build,
                        'url' => $settings['SURFACE_UPDATE_URL'],
                    ],
                    'Different packaged update settings',
                );
            } else {
                ensure(!file_exists($update), 'Unexpected update settings');
            }
            $full = array_intersect($plugins, ['speech', 'charts']);
            ensure(
                file_get_contents("$bundle/Contents/MacOS/surface.bin") === ($full ? 'full' : 'core'),
                'Wrong runtime',
            );
        } else {
            foreach ($inputs as $name => $digest) {
                ensure(hash_file('sha256', "$bundle/surface-app/$name") === $digest, 'Wrong staged PHP runtime');
            }
            ensure(!file_exists("$bundle/surface-app/composer.lock"), 'Staged Composer build inputs');
            $metadata = readJson("$bundle/surface-app/app/app-info.json");
            ensure(
                $metadata->id === $info->CFBundleIdentifier
                && $metadata->name === $info->CFBundleDisplayName
                && $metadata->version === $info->CFBundleShortVersionString
                && $metadata->build === (int) $info->CFBundleVersion
                && $metadata->development === (($settings['SURFACE_APPLE_RELEASE'] ?? '') !== '1'),
                'App.info disagrees with Info.plist',
            );
            $store = in_array('force-update', $plugins, true) ? $settings['SURFACE_APP_STORE_ID'] ?? null : null;
            ensure(($info->SurfaceAppStoreID ?? null) === $store, 'Unexpected App Store ID');
            $refresh = in_array('background-tasks', $plugins, true);
            ensure(
                in_array('fetch', $info->UIBackgroundModes ?? [], true) === $refresh
                && ($info->BGTaskSchedulerPermittedIdentifiers ?? [])
                    === ($refresh ? ["$info->CFBundleIdentifier.refresh"] : []),
                'Unexpected background task registration',
            );
        }
        echo "$target ", implode(',', $plugins), ': ', implode(',', array_keys($reasons)), "\n";
    };
    $camera = 'NSCameraUsageDescription';
    $mic = 'NSMicrophoneUsageDescription';
    $loc = 'NSLocationUsageDescription';
    $when = 'NSLocationWhenInUseUsageDescription';
    $speech = 'NSSpeechRecognitionUsageDescription';
    $bt = 'NSBluetoothAlwaysUsageDescription';
    $nfc = 'NFCReaderUsageDescription';
    $reasons = [
        'SURFACE_MACOS_CAMERA_REASON' => 'Scan Ω',
        'SURFACE_MACOS_LOCATION_REASON' => 'Find me',
        'SURFACE_MACOS_MICROPHONE_REASON' => 'Record note',
    ];
    $all = [$camera => 'Scan Ω', $loc => 'Find me', $when => 'Find me', $mic => 'Record note'];
    foreach ([[], ['charts'], ['device']] as $plugins) {
        $package('macos', $plugins, $reasons, []);
    }
    $package('macos', ['permissions'], [], []);
    $update = ['SURFACE_APP_BUILD' => '42', 'SURFACE_UPDATE_URL' => 'https://example.org/update'];
    $package('macos', ['force-update'], [], []);
    $package('macos', ['force-update', 'device'], $update, []);
    $package('macos', ['device'], $update, []);
    $package('macos', ['force-update'], ['SURFACE_UPDATE_URL' => 'http://example.org'], [], 'SURFACE_UPDATE_URL');
    $package('macos', ['permissions'], $reasons, $all);
    $package('macos', ['permissions'], ['SURFACE_MACOS_CAMERA_REASON' => 'Scan'], [$camera => 'Scan']);
    $package('macos', ['speech'], [], [$mic => null, $speech => null]);
    $package('macos', ['location', 'ble', 'camera'], [], [$loc => null, $when => null, $bt => null, $camera => null]);
    $package('macos', ['permissions', 'location', 'speech', 'camera'], $reasons, $all + [$speech => null]);
    foreach (array_keys($reasons) as $name) {
        $package('macos', ['permissions'], [$name => " \n "], [], $name);
    }
    $ios = [$camera => 'Scan Ω', $mic => 'Record note', 'NSContactsUsageDescription' => 'Choose'];
    $settings = static fn($values) => array_combine(
        array_map(fn($key) => "SURFACE_APPLE_$key", array_keys($values)),
        $values,
    );
    $package(
        'ios',
        [],
        $settings($ios)
        + [
            'SURFACE_APPLE_RELEASE' => '1',
            'SURFACE_APPLE_LABEL' => 'Probe Ω',
            'SURFACE_APP_VERSION' => '2.3.1',
            'SURFACE_APP_BUILD' => '71',
        ],
        [],
    );
    $package('ios', ['permissions'], [], []);
    $package('ios', ['permissions'], $settings($ios), $ios);
    $motion = 'NSMotionUsageDescription';
    $package('ios', ['audio-recorder', 'sensors'], [], [$mic => null, $motion => null]);
    $package('ios', ['audio-recorder', 'speech'], [], [$mic => null, $speech => null]);
    $package('ios', ['audio-recorder', 'permissions', 'speech'], $settings($ios), $ios + [$speech => null]);
    $package('ios', ['sensors'], $settings([$motion => ' ']), [], $motion);
    $package('ios', ['camera', 'permissions', 'contacts', 'qr-scanner'], $settings($ios), $ios);
    foreach (array_keys($ios) as $key) {
        $package('ios', ['permissions'], ["SURFACE_APPLE_$key" => " \t"], [], $key);
    }
    foreach ([$bt => 'ble', $nfc => 'nfc'] as $key => $slug) {
        $package('ios', [$slug], [], [$key => null]);
        $package('ios', [$slug], ["SURFACE_APPLE_$key" => ' '], [], $key);
    }
    $radio = [$bt => 'Find a peripheral', $nfc => 'Read a tag'];
    $package('ios', ['nfc', 'ble'], $settings($radio), $radio);
    $package('ios', [], ['SURFACE_APP_STORE_ID' => '1234567890'], []);
    $package('ios', ['force-update'], [], []);
    $package('ios', ['force-update', 'background-tasks'], ['SURFACE_APP_STORE_ID' => '1234567890'], []);
    foreach (['0', '-1', '123?ref=fixture', '４２', '9223372036854775808', "12\n"] as $value) {
        $package('ios', ['force-update'], ['SURFACE_APP_STORE_ID' => $value], [], 'SURFACE_APP_STORE_ID');
    }
    ensure($count === 41, 'Missing packaging cases');
    echo "PASS $count packaging checks; local plutil and codesign doubles only\n";
}

if (($argv[1] ?? '') === '--tool') {
    privacyTool($argv[2], array_slice($argv, 3));
} else {
    umask(0077);
    $args = options(['php-sdk']);
    ensure(!isset($args[0]), 'Unexpected argument');
    $work = temporary(realpath(sys_get_temp_dir()), 'apple-privacy-');
    try {
        privacyPackaging($work, $args['php-sdk'] ?? null);
    } finally {
        removeTree($work);
    }
}

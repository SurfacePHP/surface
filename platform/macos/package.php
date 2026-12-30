<?php

declare(strict_types=1);

require __DIR__ . '/plugins.php';

[, $template, $source, $output] = $argv;
$project = realpath($source);
ensure(
    $project && is_file("$project/app.php") && !file_exists("$project/surface.web.json"),
    'Expected a native project containing app.php',
);
$format = $argv[4] ?? 'app';
ensure(in_array($format, ['app', 'dmg', 'pkg'], true) && str_ends_with($output, ".$format")
    && !file_exists($output) && !is_link($output), "Output must be a new .$format path");
$identifier = getenv('SURFACE_MACOS_APP_ID') ?: 'dev.surfacephp.app';
ensure((bool) preg_match('/^[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+$/D', $identifier), 'Invalid SURFACE_MACOS_APP_ID');
$label = getenv('SURFACE_MACOS_LABEL') ?: (getenv('SURFACE_APP_LABEL') ?: basename($output, ".$format"));
ensure(!preg_match('/[\/:\x00-\x1f]/D', $label) && trim($label, ' .') !== '', 'Invalid macOS app name');
$version = getenv('SURFACE_APP_VERSION') ?: '0.1.0';
$number = getenv('SURFACE_APP_BUILD') ?: '1';
ensure(preg_match('/^\d+\.\d+\.\d+$/D', $version) && preg_match('/^[1-9]\d*$/D', $number), 'Invalid app version or build');
$installer = getenv('SURFACE_MACOS_INSTALLER_IDENTITY');
$release = getenv('SURFACE_APPLE_RELEASE') === '1';
$identity = $release ? getenv('SURFACE_MACOS_SIGN_IDENTITY') : '-';
if ($release) {
    ensure((bool) getenv('SURFACE_MACOS_APP_ID'), 'Set SURFACE_MACOS_APP_ID');
    ensure(is_string($identity) && str_starts_with($identity, 'Developer ID Application: '),
        'Set SURFACE_MACOS_SIGN_IDENTITY to your Developer ID Application identity');
    ensure($format !== 'pkg' || ($installer && str_starts_with($installer, 'Developer ID Installer: ')),
        'Set SURFACE_MACOS_INSTALLER_IDENTITY to your Developer ID Installer identity');
}
$sign = ['codesign', '--force', '--sign', $identity];
if ($release) {
    array_push($sign, '--options', 'runtime', '--timestamp');
}
directory(dirname($output));
$temp = temporary(realpath(dirname($output)), '.surface-build-');
try {
    $payload = "$temp/payload";
    mkdir($payload);
    $build = $payload . '/' . ($format === 'app' ? basename($output) : "$label.app");
    copyTree($template, $build);
    $core = __DIR__ . '/surface-core.bin';
    $features = array_fill_keys(nativeFeatures($project), true);
    $minimal = getenv('SURFACE_FULL_RUNTIME') !== '1' && is_file($core) && !$features;
    if ($minimal) {
        copy($core, "$build/Contents/MacOS/surface.bin");
    }
    // Everything under Frameworks is nested code to codesign. Put app-specific
    // settings in the sealed resource envelope, including force-update.json.
    $plugins = "$build/Contents/Frameworks/plugins";
    stagePlugins($project, 'macos/' . php_uname('m'), $plugins, __DIR__ . '/plugins',
        "$build/Contents/Resources/plugins");
    foreach (new FilesystemIterator($plugins) as $lib) {
        ensure($lib->isFile() && !$lib->isLink()
            && preg_match('/^libsurface_plugin_[a-z][a-z0-9_]*\.dylib$/D', $lib->getFilename()),
            'Unexpected file in the macOS plugin code directory');
        run([...$sign, $lib->getPathname()]);
    }
    $app = "$build/Contents/Resources/app";
    removeTree($app);
    copyTree($project, $app, static function (SplFileInfo $item) use ($temp, $project): bool {
        return $item->getPathname() !== $temp
            && !str_ends_with($item->getFilename(), '.app')
            && !in_array(strtolower($item->getExtension()), ['dmg', 'pkg', 'ipa'], true)
            && bundleFile($project, $item);
    });
    $plist = "$build/Contents/Info.plist";
    if ($icon = getenv('SURFACE_MACOS_ICON')) {
        ensure(is_file($icon) && !is_link($icon) && file_get_contents($icon, false, null, 0, 4) === 'icns',
            'SURFACE_MACOS_ICON must be an ICNS file');
        copy($icon, "$build/Contents/Resources/Application.icns");
        run(['plutil', '-insert', 'CFBundleIconFile', '-string', 'Application.icns', $plist]);
    }
    if (is_file("$plugins/libsurface_plugin_firebase.dylib")) {
        run(['plutil', '-insert', 'FirebaseAppDelegateProxyEnabled', '-bool', 'NO', $plist]);
        run(['plutil', '-insert', 'FirebaseMessagingAutoInitEnabled', '-bool', 'NO', $plist]);
    }
    ensure(strlen($identifier) <= 255, 'macOS app identifier too long');
    file_put_contents("$build/Contents/Resources/app-id", $identifier);
    stageDesktopInfo("$build/Contents/Resources", $identifier, $label, $version, $release);
    // Even a chart needs the full runtime. Select privacy descriptions
    // from the installed features, independently of the binary size.
    $permissions = is_file("$plugins/libsurface_plugin_permissions.dylib");
    $speech = isset($features['speech']);
    $camera = isset($features['camera']) || is_file("$plugins/libsurface_plugin_camera.dylib");
    $location = isset($features['location']) || is_file("$plugins/libsurface_plugin_location.dylib");
    foreach ([
        'CAMERA' => [$camera, ['NSCameraUsageDescription'], "$label takes a photo when you request one."],
        'MICROPHONE' => [$speech, ['NSMicrophoneUsageDescription'], "$label listens when you start speech recognition."],
        'LOCATION' => [$location, ['NSLocationUsageDescription', 'NSLocationWhenInUseUsageDescription'],
            "$label uses your location while you use the app."],
        'SPEECH' => [$speech, ['NSSpeechRecognitionUsageDescription'], "$label turns your speech into text."],
        'BLUETOOTH' => [is_file("$plugins/libsurface_plugin_ble.dylib"), ['NSBluetoothAlwaysUsageDescription'],
            "$label connects to nearby Bluetooth devices."],
    ] as $name => [$enabled, $keys, $default]) {
        $env = "SURFACE_MACOS_{$name}_REASON";
        $reason = getenv($env);
        $prompt = $permissions && in_array($name, ['CAMERA', 'MICROPHONE', 'LOCATION'], true) && $reason !== false;
        $inTemplate = !in_array($name, ['CAMERA', 'BLUETOOTH'], true);
        foreach ($keys as $key) {
            if ($enabled || $prompt) {
                $text = $reason === false ? $default : $reason;
                ensure(preg_match('/\S/u', $text) === 1, "Set a non-empty $env");
                run(['plutil', $inTemplate ? '-replace' : '-insert', $key, '-string', $text, $plist]);
            } elseif ($inTemplate) {
                run(['plutil', '-remove', $key, $plist]);
            }
        }
    }
    if (is_file("$plugins/libsurface_plugin_widgets.dylib")) {
        $group = getenv('SURFACE_WIDGETS_GROUP');
        ensure($group && preg_match('/^[A-Za-z0-9.-]+$/D', $group), 'Set SURFACE_WIDGETS_GROUP');
        run(['plutil', '-insert', 'SurfaceWidgetGroup', '-string', $group, $plist]);
    }
    if (is_file("$plugins/libsurface_plugin_share_target.dylib")) {
        $group = getenv('SURFACE_SHARE_TARGET_GROUP');
        ensure($group && preg_match('/^[A-Za-z0-9.-]+$/D', $group), 'Set SURFACE_SHARE_TARGET_GROUP');
        run(['plutil', '-insert', 'SurfaceShareGroup', '-string', $group, $plist]);
    }
    if (is_file("$plugins/libsurface_plugin_deep_links.dylib")) {
        ensure((bool) preg_match('/^[a-zA-Z][a-zA-Z0-9.-]+$/D', $identifier), 'Invalid URL scheme');
        run(['plutil', '-insert', 'CFBundleURLTypes', '-json', json_encode([
            ['CFBundleURLSchemes' => [$identifier]],
        ], JSON_THROW_ON_ERROR), $plist]);
    }
    foreach ([
        'CFBundleIdentifier' => $identifier,
        'CFBundleName' => $label,
        'CFBundleDisplayName' => $label,
        'CFBundleVersion' => $number,
        'CFBundleShortVersionString' => $version,
    ] as $key => $value) {
        run(['plutil', $key === 'CFBundleDisplayName' ? '-insert' : '-replace', $key, '-string', $value, $plist]);
    }
    if ($release) {
        foreach (['Frameworks/libphp.dylib', 'MacOS/php', 'MacOS/surface.bin'] as $binary) {
            run([...$sign, "$build/Contents/$binary"]);
        }
    }
    run([...$sign, $build]);
    run(['codesign', '--verify', '--deep', '--strict', $build]);
    if ($release) {
        run(['codesign', '--verify', '-R=anchor apple generic and certificate leaf[field.1.2.840.113635.100.6.1.13] exists', $build]);
    }
    $artifact = $build;
    if ($format === 'dmg') {
        $artifact = "$temp/image.dmg";
        symlink('/Applications', "$payload/Applications");
        run(['hdiutil', 'create', '-format', 'UDZO', '-fs', 'HFS+', '-volname', $label, '-srcfolder', $payload, $artifact]);
        if ($release) {
            run(['codesign', '--timestamp', '--sign', $identity, $artifact]);
            run(['codesign', '--verify', '--strict', $artifact]);
        }
        run(['hdiutil', 'verify', $artifact]);
    } elseif ($format === 'pkg') {
        $artifact = "$temp/installer.pkg";
        $args = ['pkgbuild', '--component', $build, '--install-location', '/Applications',
            '--identifier', $identifier, '--version', "$version.$number"];
        if ($release) {
            array_push($args, '--sign', $installer, '--timestamp');
        }
        run([...$args, $artifact]);
        run(['pkgutil', '--payload-files', $artifact]);
        if ($release) {
            run(['pkgutil', '--check-signature', $artifact]);
        }
    }
    ensure(!file_exists($output) && !is_link($output), 'Output already exists');
    rename($artifact, $output);
    echo "$output\n";
} finally {
    removeTree($temp);
}

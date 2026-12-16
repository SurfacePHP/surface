<?php

declare(strict_types=1);

require __DIR__ . '/../../scripts/plugins.php';
[, $root, $bundle, $project, $platform, $minimum, $sdk] = $argv;
$id = getenv('SURFACE_APPLE_APP_ID') ?: 'dev.surfacephp.app';
$label = getenv('SURFACE_APPLE_LABEL') ?: 'SurfacePHP';
ensure(
    preg_match('/^[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+$/D', $id) && trim($label) !== '',
    'Invalid Apple bundle identifier or display name',
);
$app = "$bundle/surface-app";
stagePhpSdk($root, $app, false);
directory("$app/app");
if ($project !== '') {
    ensure(is_file("$project/app.php"), 'Project must contain app.php');
    copyTree($project, "$app/app/project", static function (SplFileInfo $file) use ($project): bool {
        $name = $file->getFilename();
        return (
            !in_array($name, ['.git', '.env', 'target'], true)
            && !str_starts_with($name, '.env.')
            && !($file->getPath() === $project && in_array($name, ['dist', 'build', '.surface'], true))
        );
    });
    $entry = 'project/app.php';
} else {
    copy(getenv('SURFACE_APPLE_APP') ?: "$root/examples/counter.php", "$app/app/counter.php");
    $entry = 'counter.php';
}
file_put_contents("$app/app/main.php", <<<PHP
    <?php
    declare(strict_types=1);

    putenv('SURFACE_AUTOLOAD='.dirname(__DIR__).'/autoload.php');
    \$entry = __DIR__.'/$entry';
    chdir(dirname(\$entry));
    require \$entry;

    PHP);
$info = [
    'CFBundleIdentifier' => $id,
    'CFBundleDisplayName' => $label,
    'CFBundleName' => $label,
    'CFBundleExecutable' => 'surface',
    'CFBundlePackageType' => 'APPL',
    'CFBundleInfoDictionaryVersion' => '6.0',
    'CFBundleVersion' => '1',
    'CFBundleShortVersionString' => '1.0',
    'CFBundleSupportedPlatforms' => [$platform],
    'MinimumOSVersion' => $minimum,
    'DTPlatformVersion' => $sdk,
    'LSRequiresIPhoneOS' => true,
    'UIDeviceFamily' => str_starts_with($platform, 'AppleTV') ? [3] : [1, 2],
    'UILaunchScreen' => new stdClass(),
];
if (str_starts_with($platform, 'iPhone')) {
    $enabled = array_fill_keys(
        !$project || getenv('SURFACE_FULL_RUNTIME') === '1' ? FEATURES : nativeFeatures($project),
        true,
    );
    $pluginInfo = [];
    foreach (installedPackages($project) as $package) {
        if (isset($package->extra->surfacephp->plugin)) {
            $meta = $package->extra->surfacephp;
            $enabled[$meta->plugin] = true;
            foreach (pluginSettings($meta->plugin, $meta->ios->infoPlist ?? new stdClass()) as $key => $value) {
                ensure(!isset($pluginInfo[$key]) || $pluginInfo[$key] === $value, "Conflicting Info.plist key: $key");
                $pluginInfo[$key] = $value;
            }
        }
    }
    if (isset($enabled['force_update']) && getenv('SURFACE_APP_STORE_ID')) {
        $info['SurfaceAppStoreID'] = getenv('SURFACE_APP_STORE_ID');
    }
    if (isset($enabled['permissions'])) {
        foreach (['NSCameraUsageDescription', 'NSMicrophoneUsageDescription', 'NSContactsUsageDescription'] as $key) {
            if ($value = getenv("SURFACE_APPLE_$key")) {
                $info[$key] = $value;
            }
        }
    }
    if (getenv('SURFACE_APPLE_GO') === '1') {
        $info['NSLocalNetworkUsageDescription'] = 'Connect to your SurfacePHP development server over the local network.';
        $info['NSAppTransportSecurity'] = ['NSAllowsLocalNetworking' => true];
        $info['CFBundleShortVersionString'] = getenv('SURFACE_GO_VERSION');
        $info['CFBundleVersion'] = getenv('SURFACE_GO_BUILD');
        ensure($info['CFBundleShortVersionString'] && $info['CFBundleVersion'], 'Missing Go version or build');
    }
    foreach ([
        [
            'qr_scanner',
            'NSCameraUsageDescription',
            'uses the camera to scan codes' . (isset($enabled['camera']) ? ' and take photos.' : '.'),
        ],
        ['camera', 'NSCameraUsageDescription', 'takes photos you choose to capture.'],
        ['ble', 'NSBluetoothAlwaysUsageDescription', 'connects to nearby Bluetooth devices you select.'],
        ['nfc', 'NFCReaderUsageDescription', 'reads and writes tags when you start a scan.'],
        ['contacts', 'NSContactsUsageDescription', 'lets you select or add a contact.'],
        ['photos', 'NSPhotoLibraryUsageDescription', 'lets you select photos from your library.'],
        ['location', 'NSLocationWhenInUseUsageDescription', 'uses your location while you use the app.'],
        ['speech', 'NSMicrophoneUsageDescription', 'listens when you start speech recognition.'],
        ['speech', 'NSSpeechRecognitionUsageDescription', 'turns your speech into text.'],
    ] as [$feature, $key, $reason]) {
        if (isset($enabled[$feature])) {
            $info[$key] ??= getenv("SURFACE_APPLE_$key") ?: "$label $reason";
        }
    }
    if (isset($enabled['push'])) {
        $info['UIBackgroundModes'][] = 'remote-notification';
    }
    if (isset($enabled['background_tasks'])) {
        $info['UIBackgroundModes'][] = 'fetch';
        $info['BGTaskSchedulerPermittedIdentifiers'] = ["$id.refresh"];
    }
    if (isset($enabled['biometrics'])) {
        $info['NSFaceIDUsageDescription'] = getenv('SURFACE_APPLE_FACE_ID_REASON')
        ?: "$label uses Face ID to authenticate you.";
    }
    $info['UIApplicationSupportsMultipleScenes'] = false;
    $info['UIApplicationSceneManifest'] = [
        'UIApplicationSupportsMultipleScenes' => false,
        'UISceneConfigurations' => new stdClass(),
    ];
    $info['CADisableMinimumFrameDurationOnPhone'] = true;
    $info['UISupportedInterfaceOrientations'] = [
        'UIInterfaceOrientationPortrait',
        'UIInterfaceOrientationLandscapeLeft',
        'UIInterfaceOrientationLandscapeRight',
    ];
    $info['UISupportedInterfaceOrientations~ipad'] = [
        ...$info['UISupportedInterfaceOrientations'],
        'UIInterfaceOrientationPortraitUpsideDown',
    ];
    foreach ($pluginInfo as $key => $value) {
        ensure(!isset($info[$key]) && !preg_match('/^(CFBundle|NSAppTransportSecurity)/', $key),
            "Reserved Info.plist key: $key");
        $info[$key] = $value;
    }
}
writeJson("$bundle/Info.plist", $info);
run(['plutil', '-convert', 'xml1', "$bundle/Info.plist"]);

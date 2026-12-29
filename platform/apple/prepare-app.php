<?php

declare(strict_types=1);

require __DIR__ . '/../../scripts/plugins.php';
[, $root, $bundle, $project, $platform, $minimum, $sdk] = $argv;
$id = getenv('SURFACE_APPLE_APP_ID') ?: 'dev.surfacephp.app';
$label = getenv('SURFACE_APPLE_LABEL') ?: 'SurfacePHP';
$devClient = getenv('SURFACE_DEV_CLIENT') === '1';
if ($devClient) {
    $label .= ' (Dev)';
} elseif (str_starts_with($platform, 'iPhone')) {
    checkMobileExtensions($project, 'ios');
}
ensure(
    preg_match('/^[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+$/D', $id) && trim($label) !== '',
    'Invalid Apple bundle identifier or display name',
);
$app = "$bundle/surface-app";
// The installed SDK already contains the production Composer tree. A source
// build without a prebuilt runtime still installs from its own lock file.
$runtime = $argv[7] ?? '';
stagePhpSdk($runtime !== '' ? $runtime : $root, $app, $runtime !== '');
$trust = '';
if (str_starts_with($platform, 'iPhone')) {
    $caHash = 'e356a5219f234da64b8589947e3a6f1ed9fc0906358c8d354d804bf3c0ff2f12';
    // Native builds pass the CA from the target PHP prefix, even with a prebuilt SDK.
    if (isset($argv[8])) {
        ensure(is_file($argv[8]) && copy($argv[8], "$app/cacert.crt")
            && hash_file('sha256', "$app/cacert.crt") === $caHash, 'Missing or invalid iOS CA bundle');
    }
    $trust = <<<PHP
        if (!is_file(dirname(__DIR__).'/cacert.crt')
            || hash_file('sha256', dirname(__DIR__).'/cacert.crt') !== '$caHash'
            || !putenv('SSL_CERT_FILE='.dirname(__DIR__).'/cacert.crt')) {
            throw new RuntimeException('Cannot initialize the iOS CA bundle');
        }
        PHP;
}
directory("$app/app");
if ($devClient) {
    stageDevClient($project, $app, $label);
    $entry = 'dev.php';
} elseif ($project !== '') {
    ensure(is_file("$project/app.php"), 'Project must contain app.php');
    stageProject($project, "$app/app/project");
    $entry = 'project/app.php';
} else {
    copy(getenv('SURFACE_APPLE_APP') ?: "$root/examples/counter.php", "$app/app/counter.php");
    $entry = 'counter.php';
}
file_put_contents("$app/app/main.php", <<<PHP
    <?php
    declare(strict_types=1);

    $trust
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
    'CFBundleVersion' => getenv('SURFACE_APPLE_RELEASE') === '1' ? getenv('SURFACE_APP_BUILD') : '1',
    'CFBundleShortVersionString' => getenv('SURFACE_APPLE_RELEASE') === '1' ? getenv('SURFACE_APP_VERSION') : '1.0',
    'CFBundleSupportedPlatforms' => [$platform],
    'MinimumOSVersion' => $minimum,
    'DTPlatformVersion' => $sdk,
    'LSRequiresIPhoneOS' => true,
    'UIDeviceFamily' => str_starts_with($platform, 'AppleTV') ? [3] : [1, 2],
    'UILaunchScreen' => new stdClass(),
];
if (str_starts_with($platform, 'iPhone')) {
    if ($devClient && ($branding = devClientBranding($project)) !== null) {
        stageDevIcons("$branding/ios", $bundle, [
            'SurfaceDev60@2x.png', 'SurfaceDev60@3x.png', 'SurfaceDev76@2x.png', 'SurfaceDev83.5@2x.png',
        ]);
        $info['CFBundleIcons'] = ['CFBundlePrimaryIcon' => ['CFBundleIconFiles' => ['SurfaceDev60']]];
        $info['CFBundleIcons~ipad'] = ['CFBundlePrimaryIcon' => [
            'CFBundleIconFiles' => ['SurfaceDev76', 'SurfaceDev83.5'],
        ]];
    }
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
    if (isset($enabled['deep_links'])) {
        ensure((bool) preg_match('/^[a-zA-Z][a-zA-Z0-9.-]+$/D', $id), 'Invalid URL scheme');
        $info['CFBundleURLTypes'] = [['CFBundleURLSchemes' => [$id]]];
    }
    if (isset($enabled['firebase'])) {
        $info['FirebaseAppDelegateProxyEnabled'] = false;
        $info['FirebaseMessagingAutoInitEnabled'] = false;
        $enabled['push'] = true;
    }
    if (isset($enabled['force_update']) && ($storeId = getenv('SURFACE_APP_STORE_ID')) !== false) {
        ensure(
            (bool) preg_match('/^[1-9][0-9]*$/D', $storeId) && (string) (int) $storeId === $storeId,
            'SURFACE_APP_STORE_ID must be a positive integer',
        );
        $info['SurfaceAppStoreID'] = $storeId;
    }
    if (isset($enabled['permissions'])) {
        foreach (['NSCameraUsageDescription', 'NSMicrophoneUsageDescription', 'NSContactsUsageDescription'] as $key) {
            if (($value = getenv("SURFACE_APPLE_$key")) !== false) {
                $info[$key] = $value;
            }
        }
    }
    if ($devClient || getenv('SURFACE_APPLE_GO') === '1') {
        $info['NSLocalNetworkUsageDescription'] = 'Connect to your SurfacePHP development server over the local network.';
        $info['NSAppTransportSecurity'] = ['NSAllowsLocalNetworking' => true];
    }
    if (getenv('SURFACE_APPLE_GO') === '1') {
        foreach (['Go60@2x', 'Go60@3x', 'Go76@2x', 'Go83.5@2x'] as $icon) {
            ensure(copy("$project/branding/ios/$icon.png", "$bundle/$icon.png"), "Cannot package $icon");
        }
        $info['CFBundleIcons'] = ['CFBundlePrimaryIcon' => ['CFBundleIconFiles' => ['Go60']]];
        $info['CFBundleIcons~ipad'] = ['CFBundlePrimaryIcon' => ['CFBundleIconFiles' => ['Go76', 'Go83.5']]];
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
            $purpose = getenv("SURFACE_APPLE_$key");
            $info[$key] ??= $purpose === false ? "$label $reason" : $purpose;
        }
    }
    if (isset($enabled['push'])) {
        $info['UIBackgroundModes'][] = 'remote-notification';
    }
    if (getenv('SURFACE_APPLE_BACKGROUND_AUDIO') === '1') {
        $info['UIBackgroundModes'][] = 'audio';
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
        if (in_array($key, ['NSCameraUsageDescription', 'NSMicrophoneUsageDescription', 'NSMotionUsageDescription',
            'NSLocationWhenInUseUsageDescription',
            'NSLocationAlwaysAndWhenInUseUsageDescription'], true)) {
            ensure(is_string($value) && trim($value) !== '', "Missing privacy description: $key");
            // Multiple features can share a permission. The app can explain all uses together.
            $purpose = getenv("SURFACE_APPLE_$key");
            if ($key === 'NSMicrophoneUsageDescription' && isset($info[$key]) && $purpose === false) {
                $info[$key] .= ' ' . $value;
            } else {
                $info[$key] = $purpose === false ? ($info[$key] ?? $value) : $purpose;
            }
            continue;
        }
        ensure(!isset($info[$key]) && !preg_match('/^(CFBundle|NSAppTransportSecurity)/', $key),
            "Reserved Info.plist key: $key");
        $info[$key] = $value;
    }
    foreach ($info as $key => $value) {
        if (str_ends_with($key, 'UsageDescription')) {
            ensure(is_string($value) && preg_match('/\S/u', $value) === 1, "Missing privacy description: $key");
        }
    }
}
// Use the final bundle values, including Surface Go's independent version.
writeJson("$app/app/app-info.json", [
    'id' => $info['CFBundleIdentifier'],
    'name' => $info['CFBundleDisplayName'],
    'version' => $info['CFBundleShortVersionString'],
    'build' => ctype_digit($info['CFBundleVersion']) ? (int) $info['CFBundleVersion'] : null,
    'development' => getenv('SURFACE_APPLE_RELEASE') !== '1',
]);
writeJson("$bundle/Info.plist", $info);
run(['plutil', '-convert', 'xml1', "$bundle/Info.plist"]);

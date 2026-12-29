<?php

declare(strict_types=1);

[, $root, $stage, $project] = $argv;
$prebuilt = isset($argv[4]);
require ($prebuilt ? dirname(__DIR__) : "$root/scripts") . '/plugins.php';

const ANDROID_NS = 'http://schemas.android.com/apk/res/android';
const ANDROID_CA_SHA256 = 'e356a5219f234da64b8589947e3a6f1ed9fc0906358c8d354d804bf3c0ff2f12';

function element(DOMElement $parent, string $name, array $attributes = []): DOMElement
{
    $node = $parent->ownerDocument->createElement($name);
    $parent->appendChild($node);
    foreach ($attributes as $key => $value) {
        $node->setAttributeNS(ANDROID_NS, "android:$key", $value);
    }
    return $node;
}

function stageZxing(string $stage): void
{
    $cache = (getenv('XDG_CACHE_HOME') ?: getenv('HOME') . '/.cache') . '/surfacephp/android';
    $file = 'zxing-core-3.5.3.jar';
    $jar = is_file(__DIR__ . "/$file") ? __DIR__ . "/$file" : "$cache/$file";
    $digest = '8d8064c1636fdaef7189dd9055c7d59950a8940a12f2293956446ec3c109fd82';
    if (!is_file($jar)) {
        directory($cache);
        $temp = temporary($cache, '.zxing-');
        try {
            foreach (['repo.maven.apache.org', 'maven-central.storage-download.googleapis.com'] as $host) {
                $url = "https://$host/maven2/com/google/zxing/core/3.5.3/core-3.5.3.jar";
                $process = proc_open(
                    ['curl', '--proto', '=https', '-fsSL', '--retry', '2', '--max-time', '45', '-o', "$temp/core.jar", $url],
                    [STDIN, STDOUT, STDERR],
                    $pipes,
                );
                if (proc_close($process) === 0) {
                    ensure(
                        hash_file('sha256', "$temp/core.jar") === $digest,
                        'ZXing Core download failed SHA-256 verification',
                    );
                    rename("$temp/core.jar", $jar);
                    break;
                }
            }
            ensure(is_file($jar), 'ZXing Core download failed on Maven Central and its Google mirror');
        } finally {
            removeTree($temp);
        }
    }
    $data = file_get_contents($jar);
    ensure(hash('sha256', $data) === $digest, "Invalid ZXing Core SHA-256: $jar");
    directory("$stage/plugin-jars");
    file_put_contents("$stage/plugin-jars/" . basename($jar), $data);
    if (is_file(__DIR__ . '/ZXing-LICENSE')) {
        copy(__DIR__ . '/ZXing-LICENSE', "$stage/assets/ZXing-LICENSE");
    }
}

$appId = getenv('SURFACE_ANDROID_APP_ID') === false ? 'dev.surfacephp.app' : getenv('SURFACE_ANDROID_APP_ID');
$label = getenv('SURFACE_ANDROID_LABEL') === false ? 'SurfacePHP' : getenv('SURFACE_ANDROID_LABEL');
ensure(trim($label) !== '', 'Android application label must not be empty');
$devClient = getenv('SURFACE_DEV_CLIENT') === '1';
if ($devClient) {
    $label .= ' (Dev)';
} else {
    checkMobileExtensions($project, 'android');
}
ensure(
    (bool) preg_match('/^[a-zA-Z][a-zA-Z0-9_]*(?:\.[a-zA-Z][a-zA-Z0-9_]*)+$/D', $appId),
    "Invalid Android application ID: $appId",
);
$xml = new DOMDocument();
$xml->load($argv[4] ?? "$root/platform/android/AndroidManifest.xml");
$manifest = $xml->documentElement;
$manifest->setAttribute('package', $appId);
if (getenv('SURFACE_ANDROID_UNSIGNED') === '1') {
    $manifest->getElementsByTagName('uses-sdk')->item(0)->setAttributeNS(ANDROID_NS, 'android:targetSdkVersion', '36');
}
$application = $manifest->getElementsByTagName('application')->item(0);
$application->setAttributeNS(ANDROID_NS, 'android:label', $label);
if ($devClient && ($branding = devClientBranding($project)) !== null) {
    stageDevIcons("$branding/android", "$stage/dev-res", [
        'drawable/surface_dev_mark.xml',
        'mipmap-anydpi-v33/surface_dev.xml',
        'values/surface_dev.xml',
    ]);
    $application->setAttributeNS(ANDROID_NS, 'android:icon', '@mipmap/surface_dev');
    $application->setAttributeNS(ANDROID_NS, 'android:roundIcon', '@mipmap/surface_dev');
} elseif (getenv('SURFACE_ANDROID_GO') === '1') {
    stageDevIcons("$project/branding/android", "$stage/dev-res", [
        'drawable/surface_go_mark.xml',
        'mipmap-anydpi-v33/surface_go.xml',
        'values/colors.xml',
    ]);
    $application->setAttributeNS(ANDROID_NS, 'android:icon', '@mipmap/surface_go');
    $application->setAttributeNS(ANDROID_NS, 'android:roundIcon', '@mipmap/surface_go');
}
if (($version = getenv('SURFACE_ANDROID_VERSION_NAME')) !== false) {
    $manifest->setAttributeNS(ANDROID_NS, 'android:versionName', $version);
}
if (($code = getenv('SURFACE_ANDROID_VERSION_CODE')) !== false) {
    ensure(ctype_digit($code) && $code >= 1 && $code <= 2100000000, 'Invalid Android version code');
    $manifest->setAttributeNS(ANDROID_NS, 'android:versionCode', (string) (int) $code);
}
foreach ($application->getElementsByTagName('provider') as $provider) {
    if ($provider->getAttributeNS(ANDROID_NS, 'name') === 'com.longbridge.nsh.FilesProvider') {
        $provider->setAttributeNS(ANDROID_NS, 'android:authorities', "$appId.files");
    }
}

$plugins = array_filter(discover($project));
[$metadata, $maven] = androidSettings($plugins);
$libraries = $buildInputs = [];
$runtime = getenv('SURFACE_FULL_RUNTIME') === '1' ? FEATURES : nativeFeatures($project);
$runtimeFile = "$stage/assets/surface-runtime-features";
if (is_file($runtimeFile)) {
    $compiled = trim(file_get_contents($runtimeFile));
    $missing = array_diff($runtime, explode(',', $compiled));
    ensure(
        $compiled === 'full' || !$missing,
        'Android template lacks native features: '
        . implode(', ', $missing)
        . '. Rebuild with SURFACE_ANDROID_FORCE_SOURCE=1.',
    );
}
$permissions = [];
foreach ([
    'network' => 'ACCESS_NETWORK_STATE',
    'notifications' => 'POST_NOTIFICATIONS',
    'push' => 'POST_NOTIFICATIONS',
    'speech' => 'RECORD_AUDIO',
] as $feature => $permission) {
    if (in_array($feature, $runtime, true)) {
        $permissions[] = "android.permission.$permission";
    }
}
if (isset($plugins['background_tasks'])) {
    element($application, 'service', [
        'name' => 'dev.surfacephp.plugins.background_tasks.DeferredJob',
        'permission' => 'android.permission.BIND_JOB_SERVICE',
        'exported' => 'true',
    ]);
}
foreach ([
    'text_to_speech' => 'android.intent.action.TTS_SERVICE',
    'camera' => 'android.media.action.IMAGE_CAPTURE',
    'speech' => 'android.speech.RecognitionService',
] as $feature => $action) {
    if (isset($plugins[$feature]) || in_array($feature, $runtime, true)) {
        $intent = element($manifest->getElementsByTagName('queries')->item(0), 'intent');
        element($intent, 'action', ['name' => $action]);
    }
}
$registry = [];
$features = [];
foreach ($plugins as $id => $plugin) {
    foreach ($plugin['libraries'] as $file) {
        if ($file !== 'zxing-core') {
            $libraries[hash_file('sha256', $file) . '.' . pathinfo($file, PATHINFO_EXTENSION)] = $file;
            $buildInputs[$file] = true;
        }
    }
    $class = $plugin['class'];
    ensure(!in_array($class, $registry, true), "Duplicate Android plugin class: $class");
    $registry[$id] = $class;
    if ($plugin['appLinkHost'] !== null) {
        // A separate filter keeps custom schemes from inheriting HTTPS rules.
        $entry = element($application, 'activity', ['name' => $class . '$Entry', 'exported' => 'true']);
        element($entry, 'meta-data', ['name' => 'dev.surfacephp.appLinks.host', 'value' => $plugin['appLinkHost']]);
        $filter = element($entry, 'intent-filter', ['autoVerify' => 'true']);
        element($filter, 'action', ['name' => 'android.intent.action.VIEW']);
        foreach (['DEFAULT', 'BROWSABLE'] as $category) {
            element($filter, 'category', ['name' => "android.intent.category.$category"]);
        }
        element($filter, 'data', ['scheme' => 'https', 'host' => $plugin['appLinkHost'], 'pathPrefix' => '/open/']);
    }
    array_push($permissions, ...$plugin['permissions']);
    foreach ($plugin['features'] as $name => $required) {
        $features[$name] = $required || ($features[$name] ?? false);
    }
    foreach ($plugin['files'] as $source) {
        $target = "$stage/plugin-java/$id" . substr($source, strlen($plugin['sources']));
        directory(dirname($target));
        copy($source, $target);
    }
}
foreach ($metadata as $name => $value) {
    element($application, 'meta-data', ['name' => $name, 'value' => is_bool($value) ? json_encode($value) : (string) $value]);
}
if ($maven || $libraries) {
    file_put_contents("$stage/application-id", $appId);
    directory("$stage/libraries");
    foreach ($libraries as $name => $path) {
        ensure(copy($path, "$stage/libraries/$name"), "Cannot stage Android library: $path");
    }
    if ($maven) {
        writeJson("$stage/maven.json", array_values($maven));
        $manifest->removeAttribute('package');
    }
}
if (array_any($plugins, fn($plugin) => in_array('zxing-core', $plugin['libraries'], true))) {
    stageZxing($stage);
}
$existing = [];
foreach ($manifest->getElementsByTagName('uses-permission') as $node) {
    $existing[] = $node->getAttributeNS(ANDROID_NS, 'name');
}
sort($permissions);
foreach (array_diff(array_unique($permissions), $existing) as $permission) {
    $node = element($manifest, 'uses-permission', ['name' => $permission]);
    if ($permission === 'android.permission.BLUETOOTH_SCAN' && isset($plugins['ble'])) {
        $node->setAttributeNS(ANDROID_NS, 'android:usesPermissionFlags', 'neverForLocation');
    }
}
if ($maven) {
    // Some libraries include optional hardware integrations in their default
    // manifests. Enable them only when explicitly declared by an installed plugin.
    $optional = ['android.permission.NFC', 'android.permission.VIBRATE'];
    foreach (array_diff($optional, $existing, $permissions) as $permission) {
        $node = element($manifest, 'uses-permission', ['name' => $permission]);
        $node->setAttributeNS('http://schemas.android.com/tools', 'tools:node', 'remove');
    }
}
ksort($features);
file_put_contents("$stage/permissions.txt", implode("\n", array_merge($existing, $permissions)));
foreach ($features as $name => $required) {
    element($manifest, 'uses-feature', ['name' => $name, 'required' => $required ? 'true' : 'false']);
}
writeJson("$stage/assets/surface-plugins.json", (object) $registry);
$xml->save("$stage/AndroidManifest.xml");

$app = "$stage/assets/surface-app";
$caHash = ANDROID_CA_SHA256;
if (is_file("$app/cacert.crt")) {
    ensure(hash_file('sha256', "$app/cacert.crt") === $caHash, 'Invalid Android TLS CA bundle');
}
stagePhpSdk($root, $app, $prebuilt);
// The same native template can be repackaged with a different manifest.
writeJson("$app/app/app-info.json", [
    // Gradle gets the same ID via application-id, without a manifest package.
    'id' => $appId,
    'name' => $application->getAttributeNS(ANDROID_NS, 'label'),
    'version' => $manifest->getAttributeNS(ANDROID_NS, 'versionName'),
    'build' => (int) $manifest->getAttributeNS(ANDROID_NS, 'versionCode'),
    'development' => getenv('SURFACE_ANDROID_UNSIGNED') !== '1',
]);
if ($devClient) {
    stageDevClient($project, $app, $label);
    $entry = 'dev.php';
} elseif ($project !== '') {
    stageProject($project, "$app/app/project", inputs: $buildInputs);
    $entry = 'project/app.php';
} else {
    copy(getenv('SURFACE_ANDROID_APP') ?: "$root/examples/counter.php", "$app/app/counter.php");
    $entry = 'counter.php';
}
file_put_contents("$app/app/main.php", <<<PHP
    <?php
    declare(strict_types=1);

    if (hash_file('sha256', dirname(__DIR__).'/cacert.crt') !== '$caHash'
        || !putenv('SSL_CERT_FILE='.dirname(__DIR__).'/cacert.crt')) {
        throw new RuntimeException('Cannot initialize the Android TLS CA bundle');
    }
    putenv('SURFACE_AUTOLOAD='.dirname(__DIR__).'/autoload.php');
    \$entry = __DIR__.'/$entry';
    chdir(dirname(\$entry));
    require \$entry;

    PHP);

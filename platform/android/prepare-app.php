<?php

declare(strict_types=1);

[, $root, $stage, $project] = $argv;
$prebuilt = isset($argv[4]);
require ($prebuilt ? dirname(__DIR__) : "$root/scripts") . '/plugins.php';

const ANDROID_NS = 'http://schemas.android.com/apk/res/android';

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
    directory($cache);
    $jar = "$cache/zxing-core-3.5.3.jar";
    $digest = '8d8064c1636fdaef7189dd9055c7d59950a8940a12f2293956446ec3c109fd82';
    if (!is_file($jar)) {
        $temp = temporary($cache, '.zxing-');
        try {
            foreach (['repo.maven.apache.org', 'maven-central.storage-download.googleapis.com'] as $host) {
                $url = "https://$host/maven2/com/google/zxing/core/3.5.3/core-3.5.3.jar";
                $process = proc_open(
                    ['curl', '-fsSL', '--retry', '2', '--max-time', '45', '-o', "$temp/core.jar", $url],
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
    ensure(hash('sha256', $data) === $digest, "Invalid ZXing Core cache; remove $jar and rebuild");
    directory("$stage/plugin-jars");
    file_put_contents("$stage/plugin-jars/" . basename($jar), $data);
}

$appId = getenv('SURFACE_ANDROID_APP_ID') === false ? 'dev.surfacephp.app' : getenv('SURFACE_ANDROID_APP_ID');
$label = getenv('SURFACE_ANDROID_LABEL') === false ? 'SurfacePHP' : getenv('SURFACE_ANDROID_LABEL');
ensure(
    (bool) preg_match('/^[a-zA-Z][a-zA-Z0-9_]*(?:\.[a-zA-Z][a-zA-Z0-9_]*)+$/D', $appId),
    "Invalid Android application ID: $appId",
);
ensure(trim($label) !== '', 'Android application label must not be empty');
$xml = new DOMDocument();
$xml->load($argv[4] ?? "$root/platform/android/AndroidManifest.xml");
$manifest = $xml->documentElement;
$manifest->setAttribute('package', $appId);
$application = $manifest->getElementsByTagName('application')->item(0);
$application->setAttributeNS(ANDROID_NS, 'android:label', $label);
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
if (isset($plugins['admob'])) {
    $adsId = getenv('SURFACE_ADMOB_APP_ID');
    ensure(
        is_string($adsId) && preg_match('/^ca-app-pub-\d{16}~\d{10}$/D', $adsId),
        'Set SURFACE_ADMOB_APP_ID to the Android AdMob app ID (not an ad unit ID)',
    );
    element($application, 'meta-data', ['name' => 'com.google.android.gms.ads.APPLICATION_ID', 'value' => $adsId]);
    element($application, 'meta-data', ['name' => 'com.google.android.gms.ads.DELAY_APP_MEASUREMENT_INIT', 'value' => 'true']);
    file_put_contents("$stage/application-id", $appId);
    $manifest->removeAttribute('package');
}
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
    $class = $plugin['class'];
    ensure(!in_array($class, $registry, true), "Duplicate Android plugin class: $class");
    $registry[$id] = $class;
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
ksort($features);
foreach ($features as $name => $required) {
    element($manifest, 'uses-feature', ['name' => $name, 'required' => $required ? 'true' : 'false']);
}
writeJson("$stage/assets/surface-plugins.json", (object) $registry);
$xml->save("$stage/AndroidManifest.xml");

$app = "$stage/assets/surface-app";
stagePhpSdk($root, $app, $prebuilt);
if ($project !== '') {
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
    copy(getenv('SURFACE_ANDROID_APP') ?: "$root/examples/counter.php", "$app/app/counter.php");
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

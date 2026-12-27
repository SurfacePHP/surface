<?php
declare(strict_types=1);
require __DIR__.'/../support.php';
require __DIR__.'/../simulator.php';
$app = 'dev.surfacephp.webprobe';
if (isset($argv[1])) {
    $device = $argv[1];
    foreach (['SURFACE_TEST_URL', 'SURFACE_TEST_SCRIPT'] as $key) {
        putenv("SIMCTL_CHILD_$key=".getenv($key));
    }
    $path = trim(output(['xcrun', 'simctl', 'get_app_container', $device, $app, 'data'])).'/Documents/result';
    ensure(!file_exists($path), 'Stale WKWebView result');
    launchSimulator($device, $app);
    echo "iOS WKWebView launched; waiting for submissions\n";
    until(fn() => is_file($path), 'No WKWebView result', 60);
    ensure(file_get_contents($path) === 'passed', file_get_contents($path));
    echo "iOS WKWebView: two authenticated submissions passed\n";
    exit;
}
$device = simulator(json_decode(output(['xcrun', 'simctl', 'list', 'devices', 'available', '-j']), flags: JSON_THROW_ON_ERROR)->devices);
$bundle = workspace().'/WebProbe.app';
mkdir($bundle);
writeJson("$bundle/Info.plist", ['CFBundleIdentifier' => $app, 'CFBundleExecutable' => 'WebProbe', 'CFBundleName' => 'WebProbe',
    'CFBundlePackageType' => 'APPL', 'CFBundleVersion' => '1', 'CFBundleShortVersionString' => '1.0', 'MinimumOSVersion' => '17.0',
    'UILaunchScreen' => new stdClass(), 'UIDeviceFamily' => [1, 2], 'NSAppTransportSecurity' => ['NSAllowsLocalNetworking' => true]]);
run(['plutil', '-convert', 'xml1', "$bundle/Info.plist"]);
run(['xcrun', '--sdk', 'iphonesimulator', 'swiftc', '-target', php_uname('m').'-apple-ios17.0-simulator',
    __DIR__.'/WebProbe.swift', '-o', "$bundle/WebProbe"]);
run(['codesign', '--force', '--sign', '-', $bundle]);
try {
    run(['xcrun', 'simctl', 'bootstatus', $device, '-b']);
    run(['xcrun', 'simctl', 'install', $device, $bundle]);
    run([PHP_BINARY, __DIR__.'/desktop.php', PHP_BINARY, __FILE__, $device]);
} finally {
    run(['xcrun', 'simctl', 'shutdown', $device]);
}

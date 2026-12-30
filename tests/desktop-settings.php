<?php

declare(strict_types=1);

require __DIR__ . '/support.php';
require ROOT . '/scripts/plugins.php';

$root = workspace('desktop-settings');
putenv('SURFACE_APP_BUILD=42');
stageDesktopInfo($root, 'dev.surfacephp.test', 'Example Ω', '1.2.3', true);
$metadata = "$root/app-info.json";
ensure(
    (array) readJson($metadata) === [
        'id' => 'dev.surfacephp.test',
        'name' => 'Example Ω',
        'version' => '1.2.3',
        'build' => 42,
        'development' => false,
    ],
    'Incorrect release metadata',
);
unlink($metadata);
putenv('SURFACE_APP_BUILD');
foreach (['', '  ', "Test\n", "Test\0Name", str_repeat('x', 16384)] as $invalid) {
    try {
        stageDesktopInfo($root, 'dev.surfacephp.test', $invalid, '1.2.3', false);
        throw new LogicException('Accepted malformed app metadata');
    } catch (RuntimeException $error) {
        ensure(str_contains($error->getMessage(), 'metadata') && !file_exists($metadata), 'Incomplete app metadata');
    }
}
$project = "$root/project";
directory("$project/vendor/composer");
directory("$root/cache/linux");
file_put_contents("$root/cache/linux/libsurface_plugin_sample_service.so", 'fixture');
putenv("SURFACE_PLUGIN_CACHE=$root/cache");
$prefix = 'SURFACE_SAMPLE_SERVICE_';
$settings = ['origin', 'rpId', 'ca'];
$prepare = static function (mixed $selection) use ($project): void {
    writeJson("$project/vendor/composer/installed.json", [
        'packages' => [[
            'name' => 'test/sample-service',
            'extra' => ['surfacephp' => ['plugin' => 'sample_service', 'desktopSettings' => $selection]],
        ]],
    ]);
};
$build = static function (array $env, string $failure = '') use ($root, $project, $prefix): ?array {
    $dest = temporary($root, 'stage-');
    foreach (['ORIGIN', 'RP_ID', 'CA_FILE'] as $name) {
        putenv($prefix . $name . (isset($env[$name]) ? '=' . $env[$name] : ''));
    }
    $path = "$dest/sample_service.settings.json";
    try {
        stagePlugins($project, 'linux', $dest, "$root/empty");
    } catch (RuntimeException $error) {
        ensure($failure !== '' && str_contains($error->getMessage(), $failure), $error->getMessage());
        ensure(!file_exists($path), 'Partial settings on failure');
        return null;
    }
    ensure($failure === '', "Accepted invalid $failure");
    return is_file($path) ? (array) readJson($path) : null;
};
$prepare($settings);
ensure($build([]) === null, 'Unconfigured plugin should keep its native defaults');
$expected = ['origin' => 'https://127.0.0.1:8443', 'rpId' => 'login.example.org'];
$valid = ['ORIGIN' => 'https://127.0.0.1:8443/', 'RP_ID' => 'login.example.org'];
ensure($build($valid) === $expected, 'Build settings missing or changed');
foreach ([
    '',
    'http://example.com',
    'https://a/b',
    'https://name:password@host',
    'https://host?x=1',
    'https://host/#',
    'https://host\\test',
    'https://host:0',
    'https://host:65536',
    "https://hi\n",
    'https://host//',
    'https://host:01',
    'https://host..name',
    'https://-host',
    'https://127.1',
] as $origin) {
    $build(['ORIGIN' => $origin], $prefix . 'ORIGIN');
}
foreach ([
    '',
    'localhost',
    'login.',
    '.example.org',
    '127.0.0.1',
    '127.1',
    'Login.example.com',
    'login.example.com:123',
    '-host.invalid',
    "host.invalid\n",
] as $rp) {
    $build(['RP_ID' => $rp], $prefix . 'RP_ID');
}
foreach (['SURFACE_OTHER_KEY', 'token', ['origin', 'origin'], ['path'], ['origin' => true]] as $selection) {
    $prepare($selection);
    $build([], 'desktop settings');
}
$prepare($settings);
$build(['CA_FILE' => 'relative'], $prefix . 'CA_FILE');
$build(['CA_FILE' => "$root/no-such-file"], $prefix . 'CA_FILE');
$file = "$root/authority.pem";
file_put_contents($file, str_repeat('!', 65537));
$build(['CA_FILE' => $file], $prefix . 'CA_FILE');
file_put_contents($file, "-----BEGIN CERTIFICATE-----\ninvalid\n-----END CERTIFICATE-----\n");
$build(['CA_FILE' => $file], $prefix . 'CA_FILE');
run([
    'openssl',
    'req',
    '-x509',
    '-newkey',
    'ec',
    '-pkeyopt',
    'ec_paramgen_curve:prime256v1',
    '-noenc',
    '-days',
    '1',
    '-subj',
    '/CN=Example CA',
    '-addext',
    'basicConstraints=critical,CA:TRUE',
    '-keyout',
    "$root/key",
    '-out',
    $file,
]);
$cert = file_get_contents($file);
ensure($build($valid + ['CA_FILE' => $file]) === ($expected + ['ca' => $cert]), 'Wrong CA certificate');
$library = 'libsurface_plugin_sample_service.dylib';
directory("$root/cache/macos/arm64");
file_put_contents("$root/cache/macos/arm64/$library", 'fixture');
$code = "$root/Contents/Frameworks/plugins";
$resources = "$root/Contents/Resources/plugins";
stagePlugins($project, 'macos/arm64', $code, "$root/empty", $resources);
ensure(
    scandir($code) === ['.', '..', $library]
    && scandir($resources) === ['.', '..', 'sample_service.settings.json']
    && (array) readJson("$resources/sample_service.settings.json") === ($expected + ['ca' => $cert]),
    'macOS code and settings must be separate',
);
foreach ([$cert, file_get_contents("$root/key"), "unexpected\n"] as $extra) {
    file_put_contents($file, $cert . $extra);
    $build(['CA_FILE' => $file], $prefix . 'CA_FILE');
}
$prepare(['origin']);
ensure($build($valid + ['CA_FILE' => $file]) === ['origin' => $expected['origin']], 'Staged undeclared settings');
writeJson("$project/vendor/composer/installed.json", ['packages' => []]);
ensure($build($valid) === null, 'Unexpected configuration with no plugin');
echo "Desktop settings passed: scoped variables, validation, public CA only, no settings without a plugin\n";

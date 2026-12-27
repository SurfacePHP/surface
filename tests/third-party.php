<?php

declare(strict_types=1);

require_once __DIR__ . '/process.php';
require_once __DIR__ . '/android-libraries.php';

function generatedFiles(string $folder): array
{
    $files = [];
    foreach (filesIn($folder) as $name => $path) {
        $files[$name] = hash_file('sha256', $path);
    }
    ksort($files);
    return $files;
}

function thirdPartyApk(string $path, array $runtime, bool $preview, string $demo): array
{
    $apk = apkFile($path);
    try {
        $registry = json_decode($apk->getFromName('assets/surface-plugins.json'), true, flags: JSON_THROW_ON_ERROR);
        ensure($registry === ['demo_echo' => 'dev.acme.plugins.demo_echo.DemoEcho'], 'Unexpected plugin registry');
        $base = 'assets/surface-app/app/';
        foreach (apkEntries($apk) as $name => $index) {
            ensure(!str_contains($name, 'libsurface_plugin_'), 'Unexpected native assets');
            ensure(!$preview || !str_starts_with($name, $base . 'project/'), 'Embedded project in Dev Client');
        }
        if ($preview) {
            $entry = $apk->getFromName($base . 'dev.php');
            ensure(str_contains($entry, 'demo_echo') && str_contains($entry, "'ping'"), 'Missing Dev Client route');
        } else {
            ensure($apk->getFromName($base . 'project/app.php') === file_get_contents($demo), 'Missing PHP entry');
        }
        return [
            'compressedRuntimeSha256' => verifyRuntime($apk, $runtime),
            'dexCount' => verifyDex($apk, array_values($registry), false),
            'apkSha256' => hash_file('sha256', $path),
        ];
    } finally {
        $apk->close();
    }
}

umask(0077);
[$launcher, $output] = array_splice($argv, 1, 2);
$args = options(['source']);
$cli = realpath($launcher);
ensure(
    $cli && is_executable($cli) && !isset($args[0]) && getenv('ANDROID_HOME'),
    'Expected installed SDK, output and ANDROID_HOME',
);
ensure(!is_link($output) && !file_exists($output) && mkdir($output, 0700, true), 'Choose a new output directory');
$work = realpath($output);
$sdk = dirname($cli);
$version = trim(file_get_contents("$sdk/sdk-version"));
$home = "$work/home";
mkdir($home, 0700);
$env =
    [
        'HOME' => $home,
        'PATH' => getenv('PATH'),
        'LANG' => 'C.UTF-8',
        'TMPDIR' => $work,
        'LD_LIBRARY_PATH' => "$sdk/lib",
        'COMPOSER_HOME' => "$home/composer",
        'COMPOSER_ROOT_VERSION' => 'dev-main',
        'COMPOSER_DISABLE_NETWORK' => '1',
        'ANDROID_HOME' => getenv('ANDROID_HOME'),
        'SURFACE_ANDROID_APP_ID' => 'dev.surfacephp.external',
        'SURFACE_ANDROID_LABEL' => 'External plugin',
    ] + androidSettings($version);
$commands = [];
$run = static function (array $command, ?string $cwd = null, ?string $expectedError = null) use (
    $work,
    $env,
    &$commands,
): string {
    $cwd ??= $work;
    [$exit, $out, $err] = testProcess($command, 240, $cwd, $env, false);
    $outputSha256 = hash('sha256', $out . $err);
    $commands[] = compact('command', 'cwd', 'exit', 'expectedError', 'outputSha256');
    echo "$command[0] $command[1] $exit\n";
    ensure(
        $expectedError === null ? $exit === 0 : $exit > 0 && str_contains($out . $err, $expectedError),
        'Unexpected result (expected ' . ($expectedError ?? 'success') . '): ' . substr($out . $err, -1100),
    );
    return $out;
};
$new = ['new', 'demo-echo', '--android', '--vendor', 'acme'];
$run([$cli, 'plugin', ...$new]);
$plugin = "$work/plugins/demo-echo";
$original = generatedFiles($plugin);
$run([$cli, 'plugin', ...$new], expectedError: 'File exists');
ensure(generatedFiles($plugin) === $original, 'Regeneration overwrote a package');
$run([$cli, 'plugin', 'new', 'escape', '--vendor', '../outside', '--android'], expectedError: 'Invalid package');
$run([$cli, 'plugin', 'check', $plugin], expectedError: 'Invalid library');
$run([$cli, 'plugin', 'check', $plugin, '--vendor', 'acme']);
$run([$cli, 'plugin', 'new', 'code-view', '--vendor', 'acme', '--feature', 'editor']);
$run([$cli, 'plugin', 'check', 'plugins/code-view', '--vendor', 'acme']);
ensure(
    str_contains(file_get_contents("$plugin/README.md"), 'acme/demo-echo')
    && str_contains(file_get_contents("$plugin/src/DemoEcho.php"), 'namespace Acme\\DemoEcho;'),
    'Missing vendor',
);
if (isset($args['source'])) {
    $tool = realpath($args['source'] . '/scripts/plugin.php');
    ensure($tool !== false, 'Missing source generator');
    $run([PHP_BINARY, $tool, ...$new, '--directory', "$work/generated"]);
    $run([PHP_BINARY, $tool, 'check', $plugin, '--vendor', 'acme']);
    ensure(generatedFiles("$work/generated/demo-echo") === $original, 'Source and installed generators disagree');
}
$project = "$work/Проект third party";
$run([$cli, 'new', $project]);
$run([$cli, 'plugin', 'add', 'acme/demo-echo'], $project, 'Unknown local package');
$manifest = "$project/composer.json";
$data = readJson($manifest);
$data->repositories = [
    [
        'type' => 'path',
        'url' => '../plugins/demo-echo',
        'options' => ['symlink' => false, 'reference' => 'config', 'versions' => ['acme/demo-echo' => '1.2.3']],
    ],
    ['packagist.org' => false],
];
$data->require->{'acme/demo-echo'} = '1.2.3';
$data->extra = ['surfacephp' => ['devClient' => ['demo_echo' => ['ping']]]];
writeJson($manifest, $data);
$run([
    "$sdk/php.bin",
    "$sdk/composer.phar",
    'update',
    '--no-plugins',
    '--no-scripts',
    '--no-audit',
    '--no-cache',
], $project);
foreach (['android/DemoEcho.java', 'src/DemoEcho.php'] as $name) {
    $copy = realpath("$project/vendor/acme/demo-echo/$name");
    ensure(
        $copy && str_starts_with($copy, "$project/") && hash_file('sha256', $copy) === $original[$name],
        'Wrong mirror',
    );
}
$installed = "$project/vendor/composer/installed.json";
$packages = readJson($installed)->packages;
ensure(
    count($packages) === 1 && $packages[0]->name === 'acme/demo-echo' && $packages[0]->version === '1.2.3',
    'Wrong package',
);
$saved = file_get_contents($installed);
$run([$cli, 'plugin', 'add', 'device'], $project, 'Existing Composer project');
ensure(file_get_contents($installed) === $saved, 'Modified existing Composer project');
$verify = [$cli, 'check', $project, '--platform', 'android'];
foreach ([
    'abi' => 'Unsupported native plugin ABI',
    'duplicate' => 'Duplicate SurfacePHP plugin id',
    'sources' => 'Invalid Android sources path',
] as $change => $reason) {
    $edited = readJson($installed);
    $meta = $edited->packages[0]->extra->surfacephp;
    match ($change) {
        'abi' => $meta->abi = 99,
        'duplicate' => $edited->packages[] = $edited->packages[0],
        'sources' => $meta->android->sources = '../unsafe',
    };
    try {
        writeJson($installed, $edited);
        $run($verify, expectedError: $reason);
    } finally {
        file_put_contents($installed, $saved);
    }
}
$run($verify);
$demo = __DIR__ . '/runtime/third-party/app.php';
copy($demo, "$project/app.php");
$runtime = templateRuntime("$sdk/android");
$artifacts = [];
foreach (['third' => [], 'third-dev' => ['--dev']] as $name => $flags) {
    $apk = "$work/$name.apk";
    $run([$cli, 'build', $project, $apk, '--platform', 'android', ...$flags]);
    $badge = $run([$env['ANDROID_HOME'] . '/build-tools/36.0.0/aapt', 'dump', 'badging', $apk]);
    $artifacts[$name] =
        ['id' => $env['SURFACE_ANDROID_APP_ID'], 'status' => 'PASS']
        + verifyBadging($badge, $env)
        + thirdPartyApk($apk, $runtime, (bool) $flags, $demo);
}
testReport("$work/results.json", $artifacts);
testReport(
    "$work/build.json",
    compact('commands', 'artifacts')
    + [
        'host' => php_uname(),
        'sdk' => $version,
        'apiSha256' => $original['src/DemoEcho.php'],
        'androidSha256' => $original['android/DemoEcho.java'],
        'fixtureSha256' => hash_file('sha256', $demo),
    ],
);
echo "PASS skeleton, Composer mirror, rejection checks, standalone and Dev Client builds\n";

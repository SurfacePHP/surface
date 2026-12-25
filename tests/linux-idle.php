<?php

declare(strict_types=1);

// Observe the actual NSH interval in a disposable copy of an exported app.
// The installed SDK and its binaries must stay byte-for-byte unchanged.
require __DIR__ . '/display.php';

ensure(isset($argv[1]) && !file_exists($argv[1]), 'Choose a new evidence folder');
$ui = new TestDisplay($argv[1]);
$ui->env['HOME'] = $ui->dir;
$ui->env['COMPOSER_DISABLE_NETWORK'] = '1';
unset($ui->env['SURFACE_SOURCE_ROOT'], $ui->env['SURFACE_PLUGIN_CACHE']);
$project = "$ui->dir/idle app";
$bundle = "$ui->dir/standalone";
$ticks = $ui->env['TICK_TRACE'] = "$ui->artifacts/ticks.txt";
$settings = $ui->env['RENDERER_TRACE'] = "$ui->artifacts/renderer.json";
touch($ticks);
echo output([SDK, 'new', $project], env: $ui->env);
file_put_contents("$project/app.php", <<<'PHP'
    <?php
    declare(strict_types=1);

    require getenv('SURFACE_AUTOLOAD');

    use Surface\{App, Button, Column, NativeRequest, Nsh, Signal, Text};

    file_put_contents(getenv('RENDERER_TRACE'), json_encode([
        'renderer' => getenv('GSK_RENDERER'), 'disabled' => getenv('GDK_DISABLE'),
        'software' => getenv('SURFACE_DISABLE_GPU'), 'sapi' => PHP_SAPI,
    ], JSON_THROW_ON_ERROR));
    $state = new Signal('Sleeping', key: false);
    $listen = function () use ($state, &$handle) {
        $handle ??= Nsh::callback(fn() => null);
        $state->value = 'Listening';
    };
    $release = function () use ($state, &$handle) {
        Nsh::releaseCallback($handle);
        $handle = null;
        $state->value = 'Sleeping';
    };
    $request = function () use ($state) {
        $state->value = 'Running';
        NativeRequest::completed('fixture', 'first', 2)->then(
            fn(int $i) => NativeRequest::completed('fixture', 'second', 3)->then(
                fn(int $j) => $state->value = 'Completed ' . ($i + $j),
            ),
        );
    };
    App::run(fn() => new Column('main', [
        new Text('output', $state->value, fontSize: 24),
        new Button('listen', 'Listen', $listen),
        new Button('release', 'Release', $release),
        new Button('request', 'Request', $request),
    ], spacing: 12, padding: 24), title: 'Idle probe', width: 460, height: 360);
    PHP);
echo output([SDK, 'build', $project, $bundle], env: $ui->env);
removeTree($project);
$path = "$bundle/sdk/src/App.php";
$installed = dirname(SDK) . '/sdk/src/App.php';
$before = hash_file('sha256', $installed);
ensure(
    $before === hash_file('sha256', $path) && !is_link($path) && fileinode($path) !== fileinode($installed),
    'Expected a private app copy of App.php',
);
$instrumented = preg_replace(
    '/public static function tick\(\): \?string\s*\{/',
    '$0' . "\n        file_put_contents(getenv('TICK_TRACE'), hrtime(true) . PHP_EOL, FILE_APPEND);",
    file_get_contents($path),
    -1,
    $replacements,
);
ensure($replacements === 1 && file_put_contents($path, $instrumented), 'Missing App::tick entry');
$ui->start(["$bundle/surface"], 'Idle probe');
$ui->visible('initial', 'Sleeping');
$renderer = readJson($settings);
ensure($renderer->sapi === 'embed', 'Expected the embedded PHP runtime');
if (getenv('SURFACE_TEST_XVFB') && !getenv('GSK_RENDERER') && !getenv('GDK_DISABLE')) {
    ensure(
        $renderer->renderer === 'cairo' && $renderer->disabled === 'gl,vulkan' && $renderer->software !== '1',
        'Unexpected renderer on Xvfb: ' . json_encode($renderer),
    );
}
$count = static fn() => count(file($ticks, FILE_IGNORE_NEW_LINES));
$quiet = static function (string $phase) use ($ui, $count): void {
    $before = $count();
    usleep(750_000);
    $ui->pid();
    ensure($count() === $before, "$phase: unexpected PHP polling");
    echo "$phase: zero ticks in 750 ms\n";
};
ensure($count() === 0, 'Initial snapshot started an unnecessary timer');
$quiet('initial');
for ($i = 1; $i <= 2; ++$i) {
    $baseline = $count();
    $ui->press('Listen');
    $ui->visible("listen-$i", 'Listening');
    until(static fn() => $count() >= ($baseline + 4), 'Callback did not wake polling', 5, 50_000);
    $ui->press('Release');
    $ui->visible("release-$i", 'Sleeping');
    $quiet("released $i");
    $beforeRequest = $count();
    $ui->press('Request');
    $ui->visible("result-$i", 'Completed 5');
    ensure(($count() - $beforeRequest) === 2, 'Expected one tick for each of two chained native requests');
    $quiet("completed $i");
}
$ui->close();
ensure(hash_file('sha256', $installed) === $before, 'Installed SDK changed');
writeJson("$ui->artifacts/observations.json", [
    'appClass' => $before,
    'instrumented' => hash_file('sha256', $path),
    'runtime' => hash_file('sha256', "$bundle/surface.bin"),
    'ticks' => $count(),
    'idleWindows' => 5,
    'chains' => 2,
    'renderer' => $renderer,
]);

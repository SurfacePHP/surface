<?php

declare(strict_types=1);

// Use the normal HTTP client and a real PHP worker. Only the screen and the
// Platform.info reply are simulated. Keep this separate from fast unit tests.
require __DIR__ . '/support.php';
require ROOT . '/autoload.php';

use Surface\PreviewConnection;

$dir = workspace('preview-timeout');
$sdk = "$dir/sdk";
$project = "$dir/project";
directory($sdk);
directory($project);
symlink(realpath(ROOT), "$sdk/sdk");
symlink(PHP_BINARY, "$sdk/php.bin");
foreach (['cli.php', 'preview-server.php', 'preview-worker.php', 'watch-project.php'] as $script) {
    copy(ROOT . "/scripts/$script", "$sdk/$script");
}
copy(ROOT . '/scripts/surface-cli.sh', "$sdk/surface");
chmod("$sdk/surface", 0755);
$source = <<<'APP'
    <?php
    use Surface\{App, Nsh, Signal, Text};
    $generation = new Signal(0, key: 'generation');
    ++$generation->value;
    if ($generation->value === 2) {
        usleep(7_250_000);
    }
    $os = new Signal('waiting', key: false);
    Nsh::call('Platform.info', [], static fn($info) => $os->set($info['os']));
    App::run(static function () use ($os, $generation) {
        $size = App::screen()?->breakpoint() ?? 'unknown';
        return new Text('status', "Connected {$generation->value} $size {$os->value}");
    });
    APP;
file_put_contents("$project/app.php", $source);
putenv('SURFACE_PREVIEW_TRACE=1');
[$server, $url, $token, $pipes] = startPreview("$sdk/surface", $project);
try {
    $client = new PreviewConnection($url, $token);
    $initial = json_decode($client->snapshot(), flags: JSON_THROW_ON_ERROR);
    $client->dispatch('', '__screen', [
        'width' => 820,
        'height' => 1180,
        'scale' => 2,
        'fontScale' => 1,
        'safeArea' => ['top' => 24, 'right' => 0, 'bottom' => 20, 'left' => 0],
        'reservedRegions' => [],
        'horizontalSizeClass' => 'regular',
        'verticalSizeClass' => 'regular',
        'keyboardHeight' => 0,
        'keyboardDuration' => 0,
        'lifecycle' => 'active',
        'dark' => false,
        'rtl' => false,
        'screenReader' => false,
        'reduceMotion' => false,
    ]);
    $respond = static function (object $frame) use ($client): string {
        ensure(
            count($frame->calls ?? []) === 1 && $frame->calls[0]->method === 'Platform.info',
            'Lost Platform.info after poll timeout',
        );
        $reply = $client->dispatch('', '__service_result', [
            'id' => $frame->calls[0]->id,
            'ok' => true,
            'value' => ['os' => 'ios'],
        ]);
        $result = json_decode($reply, flags: JSON_THROW_ON_ERROR);
        ensure(($result->calls ?? []) === [], 'Repeated startup call');
        return $result->root->props->text;
    };
    ensure($respond($initial) === 'Connected 1 medium ios', 'Missing initial screen state');
    file_put_contents("$project/update.tmp", str_replace('Connected', 'Reloaded', $source));
    rename("$project/update.tmp", "$project/app.php");
    $timeouts = 0;
    $next = until(
        static function () use ($client, &$timeouts) {
            $start = hrtime(true);
            $raw = $client->tick();
            $elapsed = (hrtime(true) - $start) / 1e9;
            if ($raw === null && $elapsed >= 5.5) {
                ++$timeouts;
                echo 'Interrupted poll after ', round($elapsed, 3), " seconds\n";
            }
            return $raw === null ? false : json_decode($raw, flags: JSON_THROW_ON_ERROR);
        },
        'slow worker reload',
        25,
    );
    ensure($timeouts === 1, 'Expected a real HTTP timeout');
    ensure($next->root->props->text === 'Reloaded 2 medium waiting', 'Lost screen or reload state');
    ensure($respond($next) === 'Reloaded 2 medium ios', 'Missing resumed response');
    ensure($initial->calls[0]->id !== $next->calls[0]->id, 'Reused earlier worker callback');
    $again = json_decode($client->snapshot(), flags: JSON_THROW_ON_ERROR);
    ensure(($again->calls ?? []) === [] && $again->root->props->text === 'Reloaded 2 medium ios', 'Duplicate recovery');
    echo "PASS: Reloaded 2 medium ios, one HTTP timeout and one fresh platform callback\n";
} finally {
    stopTest($server);
}

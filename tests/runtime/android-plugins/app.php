<?php

declare(strict_types=1);

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';

use Surface\App;
use Surface\BackgroundTasks\BackgroundTasks;
use Surface\Ble\Ble;
use Surface\Column;
use Surface\Device\Device;
use Surface\ForceUpdate\ForceUpdate;
use Surface\Nfc\Nfc;
use Surface\Screenshots\Screenshots;
use Surface\Shortcuts\Shortcuts;
use Surface\Signal;
use Surface\Text;
use Surface\TextToSpeech\TextToSpeech;

function checks(): Generator
{
    $fixture = __DIR__ . '/vendor/surface-test-build.txt';
    $current = yield ForceUpdate::check(1);
    $build = is_file($fixture) ? (int) file_get_contents($fixture) : $current['installed'];
    if ($current['required'] !== false || $build < 1 || $current['installed'] !== $build) {
        throw new RuntimeException('Unexpected installed version');
    }
    $same = yield ForceUpdate::check($build);
    $next = yield ForceUpdate::check($build + 1);
    if (
        $same['installed'] !== $build
        || $same['minimum'] !== $build
        || $same['required'] !== false
        || $next['installed'] !== $build
        || $next['minimum'] !== ($build + 1)
        || $next['required'] !== true
    ) {
        throw new RuntimeException('Version comparison failed');
    }
    if (!is_bool(yield Nfc::available()) || !is_bool(yield Ble::available())) {
        throw new RuntimeException('Hardware availability failed');
    }
    if ((yield Ble::state()) !== 'disconnected' || yield TextToSpeech::isSpeaking()) {
        throw new RuntimeException('Unexpected initial state');
    }
    if (!(yield Shortcuts::set('probe', 'Probe')) || !in_array('probe', yield Shortcuts::ids(), strict: true)) {
        throw new RuntimeException('Shortcut not installed');
    }
    yield Shortcuts::remove('probe');
    if (in_array('probe', yield Shortcuts::ids(), strict: true)) {
        throw new RuntimeException('Shortcut not removed');
    }
    if (!yield BackgroundTasks::schedule(71, 600)) {
        throw new RuntimeException('Job scheduling failed');
    }
    yield BackgroundTasks::cancel(71);
    $file = yield Screenshots::capture();
    if (file_get_contents($file, length: 8) !== "\x89PNG\r\n\x1a\n") {
        throw new RuntimeException('Capture failed');
    }
    unlink($file);
    yield Screenshots::protect(true);
    $protected = yield Screenshots::isProtected();
    yield Screenshots::protect(false);
    if (!$protected || yield Screenshots::isProtected()) {
        throw new RuntimeException('Window protection failed');
    }
}

$status = new Signal('Testing', key: false);
$steps = checks();
$fail = static function (Throwable $error) use ($status): void {
    $status->value = $error->getMessage();
};
$advance = static function ($value) use ($steps, $status, &$advance, $fail): void {
    try {
        $next = $steps->send($value);
        if ($next === null) {
            $info = Device::info();
            $status->value = "Platform: {$info['platform']}\nArchitecture: {$info['architecture']}";
            return;
        }
        $next->then($advance, $fail);
    } catch (Throwable $error) {
        $fail($error);
    }
};
$steps->current()->then($advance, $fail);
App::run(
    fn() => new Column(
        'checks',
        [
            new Text('title', 'Plugin checks', fontSize: 24),
            new Text('status', $status->value),
        ],
        spacing: 12,
        padding: 24,
    ),
);

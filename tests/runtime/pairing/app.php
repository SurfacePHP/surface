<?php

declare(strict_types=1);

use Surface\App;
use Surface\Button;
use Surface\Column;
use Surface\Native;
use Surface\NativePluginException;
use Surface\Signal;
use Surface\Text;

require getenv('SURFACE_AUTOLOAD');
file_put_contents(__DIR__ . '/worker.tmp', (string) getmypid());
$restarted = is_file(__DIR__ . '/restart.tmp');
$count = new Signal(0, key: 'pairing-count');
$device = new Signal('Checking platform', key: false);
$missing = new Signal('Checking plugin', key: false);
Native::request('device', 'info')->then(static function ($value) use ($device): void {
    if (($value['platform'] ?? '') === 'android' && ($value['architecture'] ?? '') === 'x86_64') {
        $device->value = 'Android verified';
    }
});
Native::request('fixture', 'read')->then(
    static fn() => $missing->set('Unexpected result'),
    static function (NativePluginException $e) use ($missing): void {
        if (str_contains($e->reason, 'does not support fixture.read') && str_contains($e->reason, 'rebuild')) {
            $missing->set('Missing plugin: rebuild');
        }
    },
);
App::run(
    static fn() => new Column(
        'test',
        [
            new Text('title', 'Paired counter'),
            new Text('count', 'Count: ' . $count->get()),
            new Button('add', 'Increment', static fn() => $count->value++),
            new Text('platform', $device->get()),
            new Text('missing', $missing->get()),
            new Text('worker', $restarted ? 'Worker restarted' : 'Worker ready'),
        ],
        padding: 24,
        spacing: 12,
    ),
);

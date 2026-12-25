<?php

declare(strict_types=1);

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';

use Acme\DemoEcho\DemoEcho;
use Surface\App;
use Surface\Button;
use Surface\Column;
use Surface\Native;
use Surface\NativePluginException;
use Surface\Signal;
use Surface\Text;

$status = new Signal('Ready', key: false);
$count = new Signal(0);
$ping = static function () use ($count, $status): void {
    $status->value = 'Waiting';
    DemoEcho::ping()->then(static function ($value) use ($count, $status): void {
        if ($value !== 'pong') {
            throw new RuntimeException('Wrong ping result');
        }
        $status->value = 'Pong ' . ++$count->value;
    });
};
$invalid = static function () use ($status): void {
    Native::request('demo_echo', 'invalid')->then(
        static fn() => $status->set('Unexpected success'),
        static function (NativePluginException $error) use ($status): void {
            if ($error->reason === 'Unknown demo_echo operation') {
                $status->value = 'Unknown operation rejected';
            } elseif (str_contains($error->reason, 'does not support demo_echo.invalid')) {
                $status->value = 'Preview operation denied';
            } else {
                throw $error;
            }
        },
    );
};
App::run(
    static fn() => new Column(
        'demo',
        [
            new Text('title', 'External plugin'),
            new Text('status', $status->get()),
            new Button('ping', 'Send ping', $ping),
            new Button('invalid', 'Unknown method', $invalid),
        ],
        spacing: 12,
        padding: 24,
    ),
);

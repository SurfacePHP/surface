<?php

declare(strict_types=1);

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';

use Surface\AdMob\AdMob;
use Surface\{App, Column, Signal, Text};

$status = new Signal('Initializing AdMob');
$save = static function (bool $loaded, ?string $error = null) use ($status): void {
    $status->set($error ?? 'Test banner loaded');
    file_put_contents(
        getenv('SURFACE_DATA_DIR') . '/admob.json',
        json_encode(compact('loaded', 'error'), JSON_THROW_ON_ERROR),
    );
};
$fail = static fn(Throwable $error) => $save(false, $error->getMessage());
App::run(fn() => new Column('demo', [new Text('status', $status->get())], padding: 24));
AdMob::initialize()->then(static function () use ($status, $save, $fail): void {
    $status->set('Loading test banner');
    AdMob::banner()->then(static fn(bool $loaded) => $save($loaded), $fail);
}, $fail);

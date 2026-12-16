<?php

declare(strict_types=1);

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';

use Surface\AdMob\AdMob;
use Surface\{App, Column, Signal, Text};

$status = new Signal('Initializing AdMob');
$format = getenv('AD_TEST_FORMAT') ?: 'banner';
$save = static function (bool|array $result, ?string $error = null) use ($status, $format): void {
    $status->set($error ?? "$format: " . json_encode($result));
    file_put_contents(
        getenv('SURFACE_DATA_DIR') . "/$format.json",
        json_encode(compact('format', 'result', 'error'), JSON_THROW_ON_ERROR),
    );
};
$fail = static fn(Throwable $error) => $save(false, $error->getMessage());
App::run(fn() => new Column('demo', [new Text('status', $status->get())], padding: 24));
AdMob::initialize()->then(static function () use ($status, $save, $fail, $format): void {
    $status->set("Loading test $format");
    $request = match ($format) {
        'banner' => AdMob::banner(),
        'interstitial' => AdMob::interstitial(),
        'rewarded' => AdMob::rewarded(),
    };
    $request->then($save, $fail);
}, $fail);

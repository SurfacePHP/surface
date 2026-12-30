<?php

declare(strict_types=1);

use Surface\App;
use Surface\AppInfo\AppInfo;
use Surface\Nsh;
use Surface\Text;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';

$out = getenv('SURFACE_TEST_OUTPUT');
if (!$out || !is_dir($out) || file_exists("$out/info.json") || getenv('RUNNER_ENVIRONMENT') !== 'github-hosted') {
    throw new RuntimeException('Use a fresh test profile');
}
App::run(new Text('title', 'Reading app information'), 'App information');
$events = $ids = [];
$observe = static function (string $key) use (&$events, &$ids, $out): Closure {
    return static function (mixed $value, ?string $error) use ($key, &$events, &$ids, $out): void {
        if (isset($events[$key]) || $error !== null) {
            throw new RuntimeException("Failed or duplicate callback: $key");
        }
        $events[$key] = $value instanceof AppInfo
            ? ['info' => $value, 'display' => $value->displayName(), 'label' => $value->versionLabel()]
            : $value;
        if (count($events) === 2) {
            file_put_contents("$out/info.json", json_encode(compact('events', 'ids'), JSON_THROW_ON_ERROR));
            Nsh::call('Application.quit');
        }
    };
};
$ids[] = AppInfo::current($observe('current'));
$ids[] = AppInfo::dataDirectory($observe('directory'));

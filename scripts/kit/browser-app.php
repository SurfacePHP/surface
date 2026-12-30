<?php

declare(strict_types=1);

use Surface\App;
use Surface\AppInfo\AppInfo;
use Surface\Nsh;
use Surface\Text;
use Surface\UrlLauncher\UrlLauncher;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';

$out = getenv('SURFACE_TEST_OUTPUT');
$url = getenv('SURFACE_TEST_URL');
if (!$out || !is_dir($out) || !preg_match('~^http://127\.0\.0\.1:[1-9][0-9]{3,4}/[a-f0-9]{32}$~D', (string) $url)) {
    throw new RuntimeException('Expected temporary loopback listener');
}
App::run(new Text('message', 'Testing desktop integration'), 'SurfacePHP Desktop');
$callbacks = $ids = [];
$observe = static function (string $name) use (&$callbacks, &$ids, $out): Closure {
    return static function (mixed $value, ?string $error) use (&$callbacks, &$ids, $name, $out): void {
        if (isset($callbacks[$name])) {
            throw new RuntimeException('Duplicate callback');
        }
        $callbacks[$name] = compact('value', 'error');
        file_put_contents("$out/events", "$name\n", FILE_APPEND);
        if (count($callbacks) === 3) {
            file_put_contents("$out/result.tmp", json_encode(compact('callbacks', 'ids'), JSON_THROW_ON_ERROR));
            rename("$out/result.tmp", "$out/result.json");
            Nsh::call('Application.quit');
        }
    };
};
try {
    UrlLauncher::web('invalid:scheme');
    throw new RuntimeException('Invalid scheme accepted');
} catch (InvalidArgumentException) {
    // A rejected request must not prevent a subsequent valid dispatch.
}
$ids[] = AppInfo::current($observe('info'));
$ids[] = AppInfo::dataDirectory($observe('directory'));
$ids[] = UrlLauncher::web($url, $observe('web'));

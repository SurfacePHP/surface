<?php

declare(strict_types=1);

use Surface\App;
use Surface\AppInfo\AppInfo;
use Surface\Text;
use Surface\UrlLauncher\UrlLauncher;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';

App::run(new Text('host', 'Checking native callbacks'), 'Surface Host');
$out = getenv('SURFACE_TEST_CALLBACKS');
if (!$out || !is_dir($out) || getenv('SURFACE_TEST_HANDLER') !== 'isolated-xdg') {
    throw new RuntimeException('Requires a disposable XDG handler');
}
$values = [];
$ids = [];
$complete = static function (string $name) use (&$values, &$ids, $out): Closure {
    return static function (mixed $value, ?string $error) use ($name, &$values, &$ids, $out): void {
        if (isset($values[$name])) {
            throw new RuntimeException("Repeated callback: $name");
        }
        $values[$name] = compact('value', 'error');
        if ($value instanceof AppInfo) {
            $values[$name] += ['name' => $value->displayName(), 'label' => $value->versionLabel()];
        }
        if (count($values) === 6) {
            file_put_contents("$out/result.tmp", json_encode(compact('values', 'ids'), JSON_THROW_ON_ERROR));
            rename("$out/result.tmp", "$out/result.json");
        }
    };
};
try {
    UrlLauncher::web('file:///rejected');
    throw new RuntimeException('Unexpected non-web link');
} catch (InvalidArgumentException) {
    // Check a valid retry through the same installed package.
}
$ids[] = AppInfo::current($complete('current'));
$ids[] = AppInfo::dataDirectory($complete('directory'));
$ids[] = UrlLauncher::web('http://127.0.0.1:18765/check?source=kit', $complete('web'));
$ids[] = UrlLauncher::email('demo@example.invalid', 'Demo', "A & B", $complete('email'));
$ids[] = UrlLauncher::phone('+12025550123', $complete('phone'));
$ids[] = UrlLauncher::sms('+12025550123', $complete('sms'));

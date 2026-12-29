<?php

declare(strict_types=1);

use Surface\App;
use Surface\Button;
use Surface\Column;
use Surface\Signal;
use Surface\Text;

require getenv('SURFACE_AUTOLOAD');

$packages = [];
if (is_file(__DIR__ . '/vendor/autoload.php')) {
    require __DIR__ . '/vendor/autoload.php';
    $installed = json_decode(
        file_get_contents(__DIR__ . '/vendor/composer/installed.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );
    foreach ($installed['packages'] as $package) {
        $prefix = array_key_first($package['autoload']['psr-4']);
        $class = $package['name'] === 'surfacephp/path-provider'
            ? Surface\PathProvider\Paths::class
            : $prefix . basename(str_replace('\\', '/', $prefix));
        if (!class_exists($class) || !new ReflectionClass($class)->getMethods(ReflectionMethod::IS_PUBLIC)) {
            throw new RuntimeException('Missing plugin API: ' . $class);
        }
        $packages[$package['name']] = $package['version'];
    }
}
$status = new Signal('Ready', key: false);
$verify = static function () use ($packages, $status): void {
    $name = array_key_first($packages);
    $status->value = $name ? $name . ' ' . $packages[$name] : 'Core only';
};
App::run(
    static fn() => new Column(
        'root',
        [
            new Text('title', 'Loaded packages: ' . count($packages)),
            new Text('status', $status->get()),
            new Button('details', 'Show version', $verify),
        ],
        spacing: 12,
        padding: 24,
    ),
);

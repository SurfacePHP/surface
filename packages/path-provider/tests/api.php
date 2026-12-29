<?php

declare(strict_types=1);

use Surface\NativePluginException;
use Surface\PathProvider\Paths;

require dirname(__DIR__, 3) . '/autoload.php';
require dirname(__DIR__, 3) . '/tests/support.php';
require dirname(__DIR__) . '/src/Paths.php';

function surface_native_call(string $plugin, string $op, string $payload): string
{
    static $first = true;
    ensure([$plugin, $op, $payload] === ['path_provider', 'directories', '[]'], 'Wrong paths request');
    if ($first) {
        $first = false;
        return '{"ok":false,"error":"unavailable"}';
    }
    return '{"ok":true,"value":{"data":"/data","cache":"/cache","temporary":"/tmp"}}';
}

$base = workspace('paths') . '/App Ω';
putenv('SURFACE_DATA_DIR');
foreach (['HOME', 'APPDATA', 'LOCALAPPDATA', 'XDG_DATA_HOME', 'XDG_CACHE_HOME'] as $name) {
    putenv("$name=$base/$name");
}
$paths = Paths::desktop('demo.app');
ensure(count(array_unique($paths)) === 3 && Paths::desktop('demo.app') === $paths, 'Unstable paths');
foreach ($paths as $dir) {
    ensure(is_dir($dir) && str_starts_with($dir, realpath($base)), 'Wrong root');
    ensure(file_put_contents("$dir/test", 'ok') === 2 && unlink("$dir/test"), 'Not writable');
}
ensure(Paths::desktop('other.app')['cache'] !== $paths['cache'], 'Apps share cache');
$a = Paths::scratch($paths['temporary']);
$b = Paths::scratch($paths['temporary']);
ensure($a !== $b && rmdir($a) && rmdir($b), 'Scratch isolation');
try {
    Paths::desktop('../bad');
    throw new RuntimeException('Traversal accepted');
} catch (InvalidArgumentException) {
}
if (PHP_OS_FAMILY !== 'Windows') {
    $root = dirname($paths['cache']);
    ensure(symlink($paths['data'], "$root/redirect"), 'Symlink fixture');
    try {
        Paths::desktop('redirect');
        throw new LogicException('Followed cache symlink');
    } catch (RuntimeException) {
    }
    unlink("$root/redirect");
}
try {
    Paths::mobile()->result();
    throw new RuntimeException('Missing device error');
} catch (NativePluginException $error) {
    ensure($error->reason === 'unavailable', 'Wrong error');
}
ensure(Paths::mobile()->result()['cache'] === '/cache', 'Retry failed');
echo "Paths: writable roots, isolation, traversal rejection, simulated mobile error and retry passed\n";

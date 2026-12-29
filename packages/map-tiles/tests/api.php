<?php

declare(strict_types=1);

use Surface\MapTiles\MapTiles;

if (!class_exists(MapTiles::class)) {
    require dirname(__DIR__) . '/src/MapTiles.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected map-tiles result');
    }
};
$reject = static function (callable $call, string $expected = InvalidArgumentException::class): void {
    try {
        $call();
    } catch (Throwable $error) {
        if ($error instanceof $expected) {
            return;
        }
        throw $error;
    }
    throw new RuntimeException("Expected $expected");
};

$result = MapTiles::tile(0, 0, 3);
$check($result === [4, 4] && MapTiles::tile(90, 180, 2) === [3, 0]);
[$west, $south, $east, $north] = MapTiles::bounds(0, 0, 0);
$check($west == -180 && $east == 180 && abs($north - 85.05113) < 0.00001 && $south === -$north);
$reject(fn() => MapTiles::tile(NAN, 0, 0));
$reject(fn() => MapTiles::bounds(2, 0, 1));
return true;

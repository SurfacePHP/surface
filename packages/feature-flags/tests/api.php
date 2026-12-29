<?php

declare(strict_types=1);

use Surface\FeatureFlags\FeatureFlags;

if (!class_exists(FeatureFlags::class)) {
    require dirname(__DIR__) . '/src/FeatureFlags.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected feature-flags result');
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

$flags = new FeatureFlags(['newMenu' => 0], ['tester' => ['newMenu' => true]]);
$result = $flags->snapshot('tester');
$check($result === ['newMenu' => true] && !$flags->enabled('newMenu', 'visitor'));
$check(!$flags->enabled('missing', 'tester') && (new FeatureFlags(['x' => 100]))->enabled('x', 'any'));
$reject(fn() => new FeatureFlags(['x' => -1]));
$reject(fn() => new FeatureFlags([], ['a' => ['x' => true]]));
$reject(fn() => new FeatureFlags(['x' => 0], ['a' => ['x' => 1]]));
return true;

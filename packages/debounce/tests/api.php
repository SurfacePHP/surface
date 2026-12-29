<?php

declare(strict_types=1);

use Surface\Debounce\Debounce;

if (!class_exists(Debounce::class)) {
    require dirname(__DIR__) . '/src/Debounce.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected debounce result');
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

$changes = new Debounce(100, 150);
$changes->push('search', 'a', 0);
$changes->push('search', 'ab', 80);
$result = $changes->drain(150);
$check($result === ['search' => 'ab'] && !$changes->drain(151));
$changes->push('draft', 1, 151);
$changes->cancel('draft');
$changes->push('other', 2, 152);
$check($changes->drain(152, true) === ['other' => 2]);
$reject(fn() => $changes->drain(0));
$reject(fn() => new Debounce(5, 4));
return true;

<?php

declare(strict_types=1);

use Surface\RateLimiter\RateLimiter;

if (!class_exists(RateLimiter::class)) {
    require dirname(__DIR__) . '/src/RateLimiter.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected rate-limiter result');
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

$window = new RateLimiter(2, 1000);
$window->acquire(0);
$window->acquire(100);
$result = $window->acquire(250);
$check($result === 750 && $window->remaining(999) === 0);
$check($window->acquire(1000) === 0 && $window->acquire(1000) === 100);
$reject(fn() => $window->remaining(999));
$reject(fn() => new RateLimiter(0, 1));
return true;

<?php

declare(strict_types=1);

use Surface\RetryPolicy\RetryPolicy;

if (!class_exists(RetryPolicy::class)) {
    require dirname(__DIR__) . '/src/RetryPolicy.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected retry-policy result');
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

$policy = new RetryPolicy(retries: 3, baseMs: 100, capMs: 350);
$result = $policy->http(503, 2);
$check($result === 200 && $policy->http(404, 1) === null && $policy->http(429, 2, 300) === 300);
$check($policy->delay(3) === 350 && $policy->delay(2, 0.25) === 50);
$check($policy->delay(4) === null && $policy->delay(1, 1, 351) === null);
$reject(fn() => $policy->delay(0));
$reject(fn() => $policy->http(999, 1));
return true;

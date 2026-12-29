<?php

declare(strict_types=1);

use Surface\Money\Money;

if (!class_exists(Money::class)) {
    require dirname(__DIR__) . '/src/Money.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected money result');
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

$minor = Money::parse('10.01');
$result = array_map(fn($part) => Money::format($part), Money::split($minor, 3));
$check($result === ['3.34', '3.34', '3.33']);
$check(Money::split(-5, 2) === [-3, -2] && Money::parse(Money::format(PHP_INT_MIN)) === PHP_INT_MIN);
$check(Money::format(2, 0) === '2' && Money::parse('-0.00') === 0);
$reject(fn() => Money::parse('1.001'));
$reject(fn() => Money::parse((string) PHP_INT_MAX));
$reject(fn() => Money::split(5, 0));
return true;

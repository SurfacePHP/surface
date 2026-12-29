<?php

declare(strict_types=1);

use Surface\UnitConverter\UnitConverter;

if (!class_exists(UnitConverter::class)) {
    require dirname(__DIR__) . '/src/UnitConverter.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected unit-converter result');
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

$result = UnitConverter::convert(32, 'F', 'C');
$check($result === 0.0 && abs(UnitConverter::convert(0, 'C', 'K') - 273.15) < 1e-8);
$check(in_array('mi', UnitConverter::compatible('m'), true) && UnitConverter::convert(1, 'km', 'm') === 1000.0);
$reject(fn() => UnitConverter::convert(1, 'kg', 'm'));
$reject(fn() => UnitConverter::convert(INF, 'g', 'kg'));
return true;

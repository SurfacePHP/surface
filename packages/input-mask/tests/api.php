<?php

declare(strict_types=1);

use Surface\InputMask\InputMask;

if (!class_exists(InputMask::class)) {
    require dirname(__DIR__) . '/src/InputMask.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected input-mask result');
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

$mask = new InputMask('AA-##');
$result = $mask->format('ЯБ42');
$check($result === 'ЯБ-42' && $mask->parse($result) === 'ЯБ42');
$check($mask->format('A') === 'A' && (new InputMask('(*)'))->format('1') === '(1)');
$reject(fn() => $mask->parse('ЯБ/42'));
$reject(fn() => $mask->format('ЯБ411'));
$reject(fn() => new InputMask('---'));
return true;

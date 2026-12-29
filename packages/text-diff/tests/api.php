<?php

declare(strict_types=1);

use Surface\TextDiff\TextDiff;

if (!class_exists(TextDiff::class)) {
    require dirname(__DIR__) . '/src/TextDiff.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected text-diff result');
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

$result = TextDiff::lines("one\ntwo", "one\nthree");
$check($result === [['=', "one\n"], ['-', 'two'], ['+', 'three']]);
$check(TextDiff::lines('', 'a') === [['+', 'a']] && TextDiff::lines('x', '') === [['-', 'x']]);
$check(TextDiff::lines("a\nb\n", "b\n") === [['-', "a\n"], ['=', "b\n"]]);
$reject(fn() => TextDiff::lines(str_repeat("x\n", 1000), str_repeat("y\n", 501)), LengthException::class);
return true;

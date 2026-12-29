<?php

declare(strict_types=1);

use Surface\SignaturePad\SignaturePad;

if (!class_exists(SignaturePad::class)) {
    require dirname(__DIR__) . '/src/SignaturePad.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected signature-pad result');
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

$pad = new SignaturePad(200, 80);
$pad->stroke([[5, 35], [23, 9], [30, 45]]);
$result = $pad->svg();
$check(str_contains($result, 'M5,35 L23,9 L30,45') && $pad->undo() && !$pad->undo());
$pad->stroke([[1, 1]]);
$check(str_contains($pad->svg(), 'M1,1 L1,1'));
$reject(fn() => $pad->stroke([[0, INF]]));
$reject(fn() => $pad->stroke([[201, 0]]));
return true;

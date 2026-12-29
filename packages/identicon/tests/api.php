<?php

declare(strict_types=1);

use Surface\Identicon\Identicon;

if (!class_exists(Identicon::class)) {
    require dirname(__DIR__) . '/src/Identicon.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected identicon result');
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

$result = Identicon::svg('local-user-42', 64);
$check(str_contains($result, 'width="64"') && !str_contains($result, 'local-user-42'));
$pixels = Identicon::pixels('local-user-42');
$check(count($pixels) === 5 && $pixels[2][2] === 1 && array_all($pixels, fn($row) => $row === array_reverse($row)));
$reject(fn() => Identicon::pixels(''));
$reject(fn() => Identicon::svg('a', 0));
return true;

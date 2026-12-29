<?php

declare(strict_types=1);

use Surface\Color\Color;

if (!class_exists(Color::class)) {
    require dirname(__DIR__) . '/src/Color.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected color result');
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

$result = Color::foreground('#121212');
$check($result === '#ffffff' && Color::foreground('#fff') === '#000000');
$check(Color::contrast('#fff', '#000') === 21.0 && Color::mix('#000', '#fff') === '#808080');
$reject(fn() => Color::mix('#123', '#abc', NAN));
$reject(fn() => Color::foreground('#abcd'));
return true;

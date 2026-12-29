<?php

declare(strict_types=1);

use Surface\Wav\Wav;

if (!class_exists(Wav::class)) {
    require dirname(__DIR__) . '/src/Wav.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected wav result');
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

$bytes = Wav::encode(pack('v*', 0, 100, 0, 0), 44100, 2);
$result = Wav::decode($bytes);
$check($result['frames'] === 2 && $result['rate'] === 44100 && $result['channels'] === 2);
$check($result['pcm'] === "\0\0d\0\0\0\0\0" && strlen($bytes) === 52);
$reject(fn() => Wav::decode(substr($bytes, 0, -1)));
$reject(fn() => Wav::encode('x', 8000));
return true;

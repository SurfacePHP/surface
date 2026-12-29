<?php

declare(strict_types=1);

use Surface\Localization\Localization;

if (!class_exists(Localization::class)) {
    require dirname(__DIR__) . '/src/Localization.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected localization result');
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

$messages = ['ru' => ['files' => ['one' => 'файл', 'few' => '{count} файла', 'many' => '{count} файлов']]];
$result = (new Localization($messages))->text('ru-RU', 'files', ['count' => 22]);
$check($result === '22 файла' && Localization::plural('ru', 112) === 'many');
$check(Localization::plural('ru', -21) === 'one' && Localization::plural('en', 0) === 'other');
$check((new Localization(['en' => ['ok' => 'OK']]))->text('de', 'ok') === 'OK');
$reject(fn() => (new Localization($messages))->text('ru', 'files'));
$reject(fn() => Localization::plural('fr', 3));
return true;

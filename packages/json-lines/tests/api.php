<?php

declare(strict_types=1);

use Surface\JsonLines\JsonLines;

if (!class_exists(JsonLines::class)) {
    require dirname(__DIR__) . '/src/JsonLines.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected json-lines result');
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

$chunks = ["{\"id\":1}\ntr", "ue\n"];
$result = iterator_to_array(JsonLines::decode($chunks));
$check($result[0]->id === 1 && $result[1] === true);
$rows = ['Ω', [1], true, null];
$bytes = implode('', iterator_to_array(JsonLines::encode($rows)));
$check(iterator_to_array(JsonLines::decode(str_split($bytes))) === $rows);
$reject(fn() => iterator_to_array(JsonLines::decode(["1\n\n"])));
$reject(fn() => iterator_to_array(JsonLines::decode(['12', '3'], 2)), LengthException::class);
return true;

<?php

declare(strict_types=1);

use Surface\JsonMergePatch\JsonMergePatch;

if (!class_exists(JsonMergePatch::class)) {
    require dirname(__DIR__) . '/src/JsonMergePatch.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected json-merge-patch result');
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

$original = '{"title":"Draft","old":true}';
$updated = '{"title":"Saved","tags":["a"]}';
$patch = JsonMergePatch::diff($original, $updated);
$result = JsonMergePatch::apply($original, $patch);
$check($result === $updated && str_contains($patch, '"old":null'));
$check(JsonMergePatch::apply('[]', '{"a":{"b":null}}') === '{"a":{}}');
$check(JsonMergePatch::apply('{"0":1}', JsonMergePatch::diff('{"0":1}', '{}')) === '{}');
$reject(fn() => JsonMergePatch::diff('{}', '{"x":null}'));
$reject(fn() => JsonMergePatch::apply('{', '{}'), JsonException::class);
return true;

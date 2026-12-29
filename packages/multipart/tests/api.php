<?php

declare(strict_types=1);

use Surface\Multipart\Multipart;

if (!class_exists(Multipart::class)) {
    require dirname(__DIR__) . '/src/Multipart.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected multipart result');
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

$form = new Multipart('example-boundary');
$form->add('title', 'Notes');
$form->add('attachment', "A\0B", 'notes.bin');
$result = $form->body();
$check(str_ends_with($result, "A\0B\r\n--example-boundary--\r\n"));
$check($form->contentType() === 'multipart/form-data; boundary=example-boundary');
$reject(fn() => $form->add('x', '', "a\r\nb"));
$reject(fn() => $form->add('x', '--example-boundary'));
$reject(fn() => (new Multipart())->body());
return true;

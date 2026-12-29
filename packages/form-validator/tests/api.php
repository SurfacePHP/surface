<?php

declare(strict_types=1);

use Surface\FormValidator\FormValidator;

if (!class_exists(FormValidator::class)) {
    require dirname(__DIR__) . '/src/FormValidator.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected form-validator result');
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

$rules = ['name' => ['required', 'min:2'], 'email' => ['email']];
$result = FormValidator::errors(['name' => '李', 'email' => 'a@b.co'], $rules);
$check($result === ['name' => ['min']]);
$check(FormValidator::errors([], ['tos' => ['accepted']]) === ['tos' => ['accepted']]);
$check(!FormValidator::errors(['a' => '0', 'b' => '0'], ['a' => ['integer', 'same:b', 'max:1', 'required']]));
$reject(fn() => FormValidator::errors([], ['a' => ['max:-1']]));
$reject(fn() => FormValidator::errors([], ['a' => ['unknown']]));
$reject(fn() => FormValidator::errors([], ['a' => [false]]));
return true;

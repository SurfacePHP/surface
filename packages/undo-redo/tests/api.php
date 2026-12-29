<?php

declare(strict_types=1);

use Surface\UndoRedo\UndoRedo;

if (!class_exists(UndoRedo::class)) {
    require dirname(__DIR__) . '/src/UndoRedo.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected undo-redo result');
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

$history = new UndoRedo('draft', 2);
$history->commit('edited');
$history->undo();
$result = $history->value();
$check($result === 'draft' && $history->redo() && $history->value() === 'edited');
$history->undo();
$history->commit('other');
$check(!$history->redo());
$history->commit('third');
$history->commit('fourth');
$check($history->undo() && $history->undo() && !$history->undo() && $history->value() === 'other');
$reject(fn() => new UndoRedo('', 0));
return true;

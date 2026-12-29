<?php

declare(strict_types=1);

use Surface\StateMachine\StateMachine;

if (!class_exists(StateMachine::class)) {
    require dirname(__DIR__) . '/src/StateMachine.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected state-machine result');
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

$flow = new StateMachine('draft', ['draft' => ['save' => 'done'], 'done' => []]);
$result = $flow->send('save');
$check($result === 'done' && $flow->events() === []);
$reject(fn() => $flow->send('save'), LogicException::class);
$check($flow->state() === 'done');
$reject(fn() => new StateMachine('a', ['a' => ['go' => 'b']]));
return true;

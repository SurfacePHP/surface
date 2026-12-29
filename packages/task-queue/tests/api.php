<?php

declare(strict_types=1);

use Surface\TaskQueue\TaskQueue;

if (!class_exists(TaskQueue::class)) {
    require dirname(__DIR__) . '/src/TaskQueue.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected task-queue result');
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

$queue = new TaskQueue();
$queue->enqueue('thumb', ['image' => 42]);
$job = $queue->claim(0, 100);
$result = $queue->finish('thumb', $job['token'], 10, retryAt: 50);
$check($result && $queue->claim(49, 1) === null);
$retry = $queue->claim(50, 5);
$again = $queue->claim(55, 10);
$check($retry['attempt'] === 2 && !$queue->finish('thumb', $retry['token'], 56));
$check($queue->finish('thumb', $again['token'], 57) && !$queue->cancel('thumb'));
$queue->enqueue('x', null);
$reject(fn() => $queue->enqueue('x', 2));
$check($queue->cancel('x') && $queue->claim(58, 1) === null);
$reject(fn() => $queue->claim(1, 10));
return true;

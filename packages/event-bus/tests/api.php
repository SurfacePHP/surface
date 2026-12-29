<?php

declare(strict_types=1);

use Surface\EventBus\EventBus;

if (!class_exists(EventBus::class)) {
    require dirname(__DIR__) . '/src/EventBus.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected event-bus result');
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

$bus = new EventBus();
$token = $bus->on('save', fn($name) => "Saved $name");
$bus->on('save', fn() => 'prepare', priority: 1, once: true);
$result = $bus->emit('save', 'Notes');
$check($result === ['prepare', 'Saved Notes'] && $bus->emit('save', 'X') === ['Saved X']);
$bus->on('save', fn() => $bus->off($token), 2, true);
$check($bus->emit('save') === [true] && !$bus->off($token));
$bus->on('once', fn() => $bus->emit('once'), once: true);
$check($bus->emit('once') === [[]]);
$reject(fn() => $bus->on('', fn() => null));
return true;

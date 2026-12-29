<?php

declare(strict_types=1);

use Surface\Cron\Cron;

if (!class_exists(Cron::class)) {
    require dirname(__DIR__) . '/src/Cron.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected cron result');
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

$schedule = new Cron('*/15 9-17 * * 1-5');
$now = new DateTimeImmutable('2026-01-02 09:05 UTC');
$result = $schedule->next($now)?->format('H:i');
$check($result === '09:15' && $schedule->next($now, 9) === null);
$check((new Cron('5 9 1 * 3,5'))->matches($now));
$check(!(new Cron('5 9 * * 7'))->matches($now));
$reject(fn() => new Cron('60 * * * *'));
$reject(fn() => new Cron('*/0 * * * *'));
return true;

<?php

declare(strict_types=1);

use Surface\BusinessCalendar\BusinessCalendar;

if (!class_exists(BusinessCalendar::class)) {
    require dirname(__DIR__) . '/src/BusinessCalendar.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected business-calendar result');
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

$calendar = new BusinessCalendar(['2026-01-05']);
$friday = new DateTimeImmutable('2026-01-02 09:00 UTC');
$result = $calendar->shift($friday, 1)->format('Y-m-d');
$check($result === '2026-01-06' && $calendar->isOpen($friday));
$check($calendar->shift($friday, -1)->format('Y-m-d') === '2026-01-01');
$reject(fn() => new BusinessCalendar(['2026-02-29']));
$reject(fn() => new BusinessCalendar(['bad']));
$reject(fn() => new BusinessCalendar([], range(1, 7)));
return true;

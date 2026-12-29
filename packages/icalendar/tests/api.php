<?php

declare(strict_types=1);

use Surface\ICalendar\ICalendar;

if (!class_exists(ICalendar::class)) {
    require dirname(__DIR__) . '/src/ICalendar.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected icalendar result');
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

$calendar = new ICalendar();
$start = new DateTimeImmutable('2026-03-10 15:00 +03:00');
$calendar->add('demo@example.org', 'Team, meeting', $start, $start->modify('+1 hour'));
$result = $calendar->export($start);
$check(str_contains($result, "DTSTART:20260310T120000Z\r\n") && str_contains($result, 'SUMMARY:Team\, meeting'));
$calendar->add('two', str_repeat('東', 50) . "\nEND:VEVENT", $start, $start->modify('+1 day'));
$folded = $calendar->export($start);
$check(str_contains($folded, '\nEND:VEVENT') && str_contains($folded, "\r\n "));
foreach (explode("\r\n", $folded) as $line) {
    $check(strlen($line) <= 75 && preg_match('//u', $line) === 1);
}
$reject(fn() => $calendar->add('two', '', $start, $start->modify('+1 day')));
$reject(fn() => $calendar->add('three', '', $start, $start));
return true;

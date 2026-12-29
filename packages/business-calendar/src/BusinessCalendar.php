<?php

declare(strict_types=1);

namespace Surface\BusinessCalendar;

use DateTimeImmutable;
use InvalidArgumentException;

final class BusinessCalendar
{
    private array $closed = [];

    public function __construct(array $holidays = [], private readonly array $weekend = [6, 7])
    {
        if (!array_all($weekend, static fn($d) => is_int($d) && $d >= 1 && $d <= 7)
            || count(array_unique($weekend)) === 7) {
            throw new InvalidArgumentException('Use ISO weekdays and leave one working day');
        }
        foreach ($holidays as $day) {
            if (!is_string($day) || !preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $day, $m)
                || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                throw new InvalidArgumentException('Expected YYYY-MM-DD');
            }
            $this->closed[$day] = true;
        }
    }

    public function isOpen(DateTimeImmutable $date): bool
    {
        return !in_array((int) $date->format('N'), $this->weekend, true) && !isset($this->closed[$date->format('Y-m-d')]);
    }

    public function shift(DateTimeImmutable $date, int $days): DateTimeImmutable
    {
        if (abs($days) > 100000) {
            throw new InvalidArgumentException('Shift exceeds 100000 working days');
        }
        $step = $days < 0 ? '-1 day' : '+1 day';
        while ($days !== 0) {
            $next = $date->modify($step);
            if ($next->format('Y-m-d') === $date->format('Y-m-d')) {
                // A skipped local date (e.g. Pacific/Apia in 2011) can normalize backwards to today.
                $next = $date->modify($step === '-1 day' ? '-2 days' : '+2 days');
            }
            $date = $next;
            if ($this->isOpen($date)) {
                $days += $days > 0 ? -1 : 1;
            }
        }
        return $date;
    }
}

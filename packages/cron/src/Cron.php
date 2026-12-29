<?php

declare(strict_types=1);

namespace Surface\Cron;

use DateTimeImmutable;
use InvalidArgumentException;

final class Cron
{
    private array $allowed = [];
    private bool $eitherDay;

    public function __construct(string $expression)
    {
        $parts = preg_split('/\s+/', trim($expression));
        if (count($parts) !== 5) {
            throw new InvalidArgumentException('Expected five cron fields');
        }
        $this->eitherDay = !str_starts_with($parts[2], '*') && !str_starts_with($parts[4], '*');
        foreach ([[0, 59], [0, 23], [1, 31], [1, 12], [0, 7]] as $i => [$min, $max]) {
            foreach (explode(',', $parts[$i]) as $part) {
                if (!preg_match('~^(\*|\d{1,2}(?:-\d{1,2})?)(?:/([1-9]\d?))?$~D', $part, $m)) {
                    throw new InvalidArgumentException("Invalid field: $part");
                }
                $range = explode('-', $m[1]);
                $start = $m[1] === '*' ? $min : (int) $range[0];
                $end = $m[1] === '*' ? $max : (int) ($range[1] ?? $start);
                if ($start < $min || $end > $max || $end < $start || (isset($m[2]) && $start === $end)) {
                    throw new InvalidArgumentException("Invalid range: $part");
                }
                for ($v = $start; $v <= $end; $v += (int) ($m[2] ?? 1)) {
                    $this->allowed[$i][$i === 4 && $v === 7 ? 0 : $v] = true;
                }
            }
        }
    }

    public function matches(DateTimeImmutable $time): bool
    {
        [$minute, $hour, $day, $month, $weekday] = array_map('intval', explode(' ', $time->format('i G j n w')));
        $a = $this->allowed;
        $dom = isset($a[2][$day]);
        $dow = isset($a[4][$weekday]);
        return isset($a[0][$minute], $a[1][$hour], $a[3][$month]) && ($this->eitherDay ? $dom || $dow : $dom && $dow);
    }

    public function next(DateTimeImmutable $after, int $minutes = 1440): ?DateTimeImmutable
    {
        if ($minutes < 1 || $minutes > 527040) {
            throw new InvalidArgumentException('Search from 1 to 527040 minutes');
        }
        $start = (int) floor($after->getTimestamp() / 60) * 60;
        for ($i = 1; $i <= $minutes; ++$i) {
            $time = $after->setTimestamp($start + $i * 60);
            if ($this->matches($time)) {
                return $time;
            }
        }
        return null;
    }
}

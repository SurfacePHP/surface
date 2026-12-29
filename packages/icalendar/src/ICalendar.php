<?php

declare(strict_types=1);

namespace Surface\ICalendar;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

final class ICalendar
{
    private array $events = [];

    private static function text(string $value): string
    {
        if (!preg_match('//u', $value) || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)) {
            throw new InvalidArgumentException('Invalid calendar text');
        }
        return strtr($value, ["\\" => "\\\\", "\r\n" => '\n', "\n" => '\n', "\r" => '\n', ';' => '\;', ',' => '\,']);
    }

    private static function utc(DateTimeInterface $time): string
    {
        return DateTimeImmutable::createFromInterface($time)->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
    }

    public function add(string $uid, string $title, DateTimeInterface $start, DateTimeInterface $end, string $location = ''): void
    {
        if (trim($uid) === '' || isset($this->events[$uid]) || $start->getTimestamp() >= $end->getTimestamp()) {
            throw new InvalidArgumentException('Invalid UID or event interval');
        }
        $this->events[$uid] = ['UID:' . self::text($uid), 'SUMMARY:' . self::text($title),
            'DTSTART:' . self::utc($start), 'DTEND:' . self::utc($end), 'LOCATION:' . self::text($location)];
    }

    public function export(DateTimeInterface $stamp): string
    {
        if (!$this->events) {
            throw new InvalidArgumentException('Empty calendar');
        }
        $out = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//SurfacePHP//Calendar//EN\r\n";
        foreach ($this->events as $lines) {
            $out .= "BEGIN:VEVENT\r\nDTSTAMP:" . self::utc($stamp) . "\r\n";
            foreach ($lines as $line) {
                $size = 0;
                foreach (preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) as $char) {
                    if ($size + strlen($char) > 75) {
                        $out .= "\r\n ";
                        $size = 1;
                    }
                    $out .= $char;
                    $size += strlen($char);
                }
                $out .= "\r\n";
            }
            $out .= "END:VEVENT\r\n";
        }
        return $out . "END:VCALENDAR\r\n";
    }
}

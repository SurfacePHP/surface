<?php

declare(strict_types=1);

namespace Surface\Timezone;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Surface\Native;
use Surface\NativeRequest;

final class Timezone
{
    /** Android and iOS: resolves to ['id' => string, 'offsetSeconds' => int] at the specified instant. */
    public static function device(?int $timestamp = null): NativeRequest
    {
        $timestamp ??= time();
        if ($timestamp < -62135596800 || $timestamp > 253402300799) {
            throw new InvalidArgumentException('Expected Unix seconds in years 1–9999.');
        }
        return Native::request('timezone', 'current', ['timestamp' => $timestamp]);
    }

    private static function zone(string $id): DateTimeZone
    {
        if (!in_array($id, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new InvalidArgumentException("Unknown IANA time zone: $id");
        }
        return new DateTimeZone($id);
    }

    public static function at(string $id, int $timestamp): DateTimeImmutable
    {
        return (new DateTimeImmutable("@$timestamp"))->setTimezone(self::zone($id));
    }

    /** @return list<int> Unix seconds in chronological order. A skipped local time has no matching instant. */
    public static function instants(string $id, string $local): array
    {
        $zone = self::zone($id);
        $format = 'Y-m-d H:i:s';
        $date = DateTimeImmutable::createFromFormat("!$format", $local, new DateTimeZone('UTC'));
        if (!$date || $date->format($format) !== $local) {
            throw new InvalidArgumentException("Expected a valid local time in $format");
        }
        // Interpret wall time as UTC first, then round-trip each nearby offset.
        $wall = $date->getTimestamp();
        $matches = [];
        foreach ($zone->getTransitions($wall - 172800, $wall + 172800) ?: [['offset' => $zone->getOffset($date)]] as $change) {
            $instant = $wall - $change['offset'];
            if ($date->setTimestamp($instant)->setTimezone($zone)->format($format) === $local) {
                $matches[$instant] = true;
            }
        }
        ksort($matches, SORT_NUMERIC);
        return array_keys($matches);
    }
}

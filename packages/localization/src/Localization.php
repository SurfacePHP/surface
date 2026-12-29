<?php

declare(strict_types=1);

namespace Surface\Localization;

use InvalidArgumentException;

final class Localization
{
    public function __construct(private readonly array $catalogs, private readonly string $fallback = 'en') {}

    /** Integer cardinal forms for English and Russian. */
    public static function plural(string $locale, int $count): string
    {
        $lang = strtolower(explode('-', str_replace('_', '-', $locale))[0]);
        $n = abs($count);
        if ($lang === 'en') {
            return $n === 1 ? 'one' : 'other';
        }
        if ($lang !== 'ru') {
            throw new InvalidArgumentException('Unsupported plural language');
        }
        $last = abs($count % 10);
        $pair = abs($count % 100);
        return match (true) {
            $last === 1 && $pair !== 11 => 'one',
            $last >= 2 && $last <= 4 && ($pair < 12 || $pair > 14) => 'few',
            default => 'many',
        };
    }

    public function text(string $locale, string $key, array $values = []): string
    {
        foreach ([$locale, strtolower(explode('-', str_replace('_', '-', $locale))[0]), $this->fallback] as $language) {
            $message = $this->catalogs[$language][$key] ?? null;
            if ($message === null) {
                continue;
            }
            if (is_array($message)) {
                if (!is_int($values['count'] ?? null)) {
                    throw new InvalidArgumentException('Missing integer count');
                }
                $message = $message[self::plural($language, $values['count'])] ?? $message['other'] ?? null;
            }
            if (!is_string($message)) {
                throw new InvalidArgumentException('Missing translation form');
            }
            return preg_replace_callback('/\{([A-Za-z_]\w*)\}/', static function ($m) use ($values) {
                $value = $values[$m[1]] ?? null;
                return is_scalar($value) ? (string) $value : throw new InvalidArgumentException("Missing $m[1]");
            }, $message);
        }
        throw new InvalidArgumentException("Unknown message: $key");
    }
}

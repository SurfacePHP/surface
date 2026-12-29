<?php

declare(strict_types=1);

namespace Surface\JsonMergePatch;

use InvalidArgumentException;
use stdClass;

final class JsonMergePatch
{
    /** RFC 7396. Decode objects separately from arrays, including {}. */
    public static function apply(string $document, string $patch): string
    {
        $result = self::merge(self::decode($document), self::decode($patch));
        return json_encode($result, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    public static function diff(string $before, string $after): string
    {
        $patch = self::changes(self::decode($before), self::decode($after));
        return json_encode($patch, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function decode(string $text): mixed
    {
        return json_decode($text, false, 128, JSON_THROW_ON_ERROR);
    }

    private static function merge(mixed $old, mixed $patch): mixed
    {
        if (!$patch instanceof stdClass) {
            return $patch;
        }
        $target = $old instanceof stdClass ? $old : new stdClass();
        foreach ($patch as $key => $value) {
            if ($value === null) {
                unset($target->$key);
            } else {
                $target->$key = self::merge($target->$key ?? null, $value);
            }
        }
        return $target;
    }

    private static function changes(mixed $old, mixed $new): mixed
    {
        if (!$new instanceof stdClass) {
            return $new;
        }
        $source = $old instanceof stdClass ? $old : new stdClass();
        $patch = new stdClass();
        foreach ($source as $key => $_) {
            if (!property_exists($new, (string) $key)) {
                $patch->$key = null;
            }
        }
        foreach ($new as $key => $value) {
            if (property_exists($source, (string) $key) && $source->$key === $value) {
                continue;
            }
            if ($value === null) {
                throw new InvalidArgumentException('Merge Patch cannot assign a new null member');
            }
            $patch->$key = self::changes($source->$key ?? null, $value);
        }
        return $patch;
    }
}

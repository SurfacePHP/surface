<?php

declare(strict_types=1);

namespace Surface\JsonLines;

use Generator;
use InvalidArgumentException;
use JsonException;
use LengthException;

final class JsonLines
{
    public static function encode(iterable $records): Generator
    {
        foreach ($records as $record) {
            yield json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
        }
    }

    /** Incremental input, including splits inside UTF-8 characters. */
    public static function decode(iterable $chunks, int $maxLineBytes = 1048576): Generator
    {
        if ($maxLineBytes < 1) {
            throw new InvalidArgumentException('Invalid line limit');
        }
        $buffer = '';
        $line = 0;
        foreach ($chunks as $chunk) {
            for ($pos = 0; $pos < strlen($chunk); $pos = $end + 1) {
                $end = strpos($chunk, "\n", $pos);
                $length = ($end === false ? strlen($chunk) : $end) - $pos;
                if (strlen($buffer) + $length > $maxLineBytes) {
                    throw new LengthException('JSON line exceeds byte limit');
                }
                $buffer .= substr($chunk, $pos, $length);
                if ($end === false) {
                    break;
                }
                yield self::record($buffer, ++$line);
                $buffer = '';
            }
        }
        if ($buffer !== '') {
            yield self::record($buffer, ++$line);
        }
    }

    private static function record(string $text, int $line): mixed
    {
        try {
            return json_decode($text, false, 128, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException $error) {
            throw new InvalidArgumentException("Invalid record at line $line", previous: $error);
        }
    }
}

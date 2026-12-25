<?php

declare(strict_types=1);

namespace Surface\Charts;

use InvalidArgumentException;
use Surface\Nsh;

final class Charts
{
    public static function bar(string $id, array $rows, string $x, string $y, string $class = 'h-64 fill-blue-500'): Nsh
    {
        return self::plot($id, $rows, [new Nsh($id . '-bar', 'Bar', [
            'value' => $y,
        ])], ['x' => $x, 'y' => $y, 'xScale' => ['type' => 'band']], $class);
    }

    public static function line(string $id, array $rows, string $x, string $y, string $class = 'h-64 stroke-blue-500'): Nsh
    {
        return self::plot($id, $rows, [new Nsh($id . '-line', 'Line')], compact('x', 'y'), $class);
    }

    /** @param list<array<string, mixed>> $rows @param list<Nsh> $marks */
    public static function plot(string $id, array $rows, array $marks, array $options = [], string $class = 'h-64'): Nsh
    {
        if (!array_is_list($rows)) {
            throw new InvalidArgumentException('Chart data must be a list.');
        }
        foreach ($rows as $row) {
            if (!is_array($row) || array_is_list($row)) {
                throw new InvalidArgumentException('Each chart row must be an object.');
            }
        }
        return new Nsh($id, 'Plot', ['data' => $rows] + $options, $marks, $class);
    }
}

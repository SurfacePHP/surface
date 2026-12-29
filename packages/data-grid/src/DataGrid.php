<?php

declare(strict_types=1);

namespace Surface\DataGrid;

use InvalidArgumentException;

final class DataGrid
{
    /** Stable multi-column sorting. Missing and null values always sort last. */
    public static function page(iterable $rows, array $sort = [], int $page = 1, int $size = 25, ?callable $filter = null): array
    {
        if ($page < 1 || $size < 1 || $page - 1 > intdiv(PHP_INT_MAX, $size) || array_diff($sort, ['asc', 'desc'])) {
            throw new InvalidArgumentException('Invalid page, size or sort order');
        }
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new InvalidArgumentException('Expected rows of fields');
            }
            if ($filter === null || $filter($row)) {
                $items[] = $row;
            }
        }
        if ($sort) {
            usort($items, static function ($a, $b) use ($sort) {
                foreach ($sort as $column => $direction) {
                    $x = $a[$column] ?? null;
                    $y = $b[$column] ?? null;
                    if (($x === null) !== ($y === null)) {
                        return $x === null ? 1 : -1;
                    }
                    $order = is_string($x) && is_string($y) ? strcmp($x, $y) : ($x <=> $y);
                    if ($order) {
                        return $direction === 'asc' ? $order : -$order;
                    }
                }
                return 0;
            });
        }
        return ['total' => count($items), 'rows' => array_slice($items, ($page - 1) * $size, $size)];
    }
}

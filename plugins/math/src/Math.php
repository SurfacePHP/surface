<?php

declare(strict_types=1);

namespace Surface\Math;

use InvalidArgumentException;
use Surface\Nsh;

final class Math
{
    public static function formula(string $id, string $tex, string $class = ''): Nsh
    {
        if (trim($tex) === '' || str_contains($tex, '$$')) {
            throw new InvalidArgumentException('Expected a TeX formula without display delimiters.');
        }
        return self::markdown($id, '$$' . "\n" . $tex . "\n" . '$$', $class);
    }

    public static function markdown(string $id, string $markdown, string $class = ''): Nsh
    {
        return new Nsh($id, 'TextView', compact('markdown'), class: $class);
    }
}

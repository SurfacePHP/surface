<?php

declare(strict_types=1);

namespace @NAMESPACE@\@CLASS@;

use Surface\Nsh;

final class @CLASS@
{
    public static function view(string $id, array $attributes = [], string $class = ''): Nsh
    {
        return new Nsh($id, '@CLASS@', $attributes, class: $class);
    }
}

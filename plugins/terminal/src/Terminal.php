<?php

declare(strict_types=1);

namespace Surface\Terminal;

use Closure;
use Surface\Nsh;

final class Terminal
{
    public static function view(string $id, ?Closure $onData = null, ?Closure $onResize = null, string $class = ''): Nsh
    {
        return new Nsh(
            $id,
            'Terminal',
            class: $class,
            handlers: array_filter(['data' => $onData, 'resize' => $onResize]),
            componentRef: true,
        );
    }

    public static function write(string $id, string $text, ?Closure $then = null): string
    {
        return Nsh::componentRef($id)->call('write', [$text], $then);
    }

    public static function reset(string $id, ?Closure $then = null): string
    {
        return Nsh::componentRef($id)->call('reset', then: $then);
    }

    public static function text(string $id, Closure $then): string
    {
        return Nsh::componentRef($id)->call('text', then: $then);
    }
}

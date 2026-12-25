<?php

declare(strict_types=1);

namespace Surface\Editor;

use Closure;
use Surface\Nsh;

final class Editor
{
    public static function view(
        string $id,
        string $text = '',
        ?string $language = null,
        ?Closure $onChange = null,
        bool $readOnly = false,
        string $class = '',
    ): Nsh {
        $props = ['defaultValue' => $text, 'readOnly' => $readOnly];
        if ($language !== null) {
            $props['language'] = $language;
        }
        return new Nsh(
            $id,
            'Editor',
            $props,
            class: $class,
            handlers: $onChange === null ? [] : ['change' => $onChange],
            componentRef: true,
        );
    }

    public static function diff(string $id, string $oldValue, string $newValue, string $class = ''): Nsh
    {
        return new Nsh($id, 'DiffView', compact('oldValue', 'newValue'), class: $class, componentRef: true);
    }

    public static function value(string $id, Closure $then): string
    {
        return Nsh::componentRef($id)->call('value', then: $then);
    }

    public static function setValue(string $id, string $text, ?Closure $then = null): string
    {
        return Nsh::componentRef($id)->call('setValue', [$text], $then);
    }
}

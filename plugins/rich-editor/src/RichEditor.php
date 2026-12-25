<?php

declare(strict_types=1);

namespace Surface\RichEditor;

use Closure;
use Surface\Nsh;

final class RichEditor
{
    public static function view(
        string $id,
        ?array $content = null,
        ?Closure $onChange = null,
        bool $editable = true,
        string $class = '',
    ): Nsh {
        $props = ['editable' => $editable];
        if ($content !== null) {
            $props['content'] = $content;
        }
        return new Nsh(
            $id,
            'RichEditor',
            $props,
            class: $class,
            handlers: $onChange === null ? [] : ['change' => $onChange],
            componentRef: true,
        );
    }

    public static function document(string $id, Closure $then): string
    {
        return Nsh::componentRef($id)->call('docJson', then: $then);
    }

    public static function insertText(string $id, string $text, ?Closure $then = null): string
    {
        return Nsh::componentRef($id)->call('insertText', [$text], $then);
    }
}

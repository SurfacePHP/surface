<?php

declare(strict_types=1);

namespace Surface\EmojiPicker;

use Closure;
use Surface\Nsh;

final class EmojiPicker
{
    public static function view(
        string $id,
        Closure $onSelect,
        ?Closure $onCancel = null,
        bool $searchable = true,
        string $class = '',
    ): Nsh {
        return new Nsh(
            $id,
            'EmojiPicker',
            compact('searchable'),
            class: $class,
            handlers: array_filter(['select' => $onSelect, 'cancel' => $onCancel]),
            componentRef: true,
        );
    }
}

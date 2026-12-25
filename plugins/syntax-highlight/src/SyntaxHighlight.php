<?php

declare(strict_types=1);

namespace Surface\SyntaxHighlight;

use InvalidArgumentException;
use Surface\Nsh;

final class SyntaxHighlight
{
    public static function code(string $id, string $source, string $language, string $class = ''): Nsh
    {
        if (!preg_match('/\A[a-zA-Z0-9_+#.-]+\z/', $language)) {
            throw new InvalidArgumentException('Invalid code language.');
        }
        preg_match_all('/`+/', $source, $runs);
        $fence = str_repeat('`', 1 + max([2, ...array_map('strlen', $runs[0])]));
        $markdown = $fence . $language . "\n" . $source . "\n" . $fence;
        return new Nsh($id, 'TextView', compact('markdown'), class: $class);
    }
}

<?php

declare(strict_types=1);

namespace Surface\Share;

use Surface\Native;
use Surface\NativeRequest;

final class Share
{
    /** @param non-empty-list<string> $paths App-private files on Android. */
    public static function files(array $paths): NativeRequest
    {
        self::validateFiles($paths);
        return Native::request('share', 'files', compact('paths'));
    }

    private static function validateFiles(array $paths): void
    {
        if (!array_is_list($paths) || $paths === [] || count($paths) > 32) {
            throw new \InvalidArgumentException('Expected 1 to 32 file paths.');
        }
        foreach ($paths as $path) {
            if (!is_string($path) || str_contains($path, "\0") ||
                !(PHP_OS_FAMILY === 'Windows' ? preg_match('~^[A-Za-z]:[\\\\/]~', $path) : str_starts_with($path, '/'))) {
                throw new \InvalidArgumentException('Expected an absolute file path.');
            }
        }
    }

    public static function text(string $text): NativeRequest
    {
        return Native::request('share', 'text', ['text' => $text]);
    }

    /** Resolve to the selected sharing target identifier, or null when dismissed. */
    public static function chooseText(string $text): NativeRequest
    {
        if (trim($text) === '' || str_contains($text, "\0") || strlen($text) > 16384) {
            throw new \InvalidArgumentException('Expected a nonempty message of at most 16 KiB.');
        }
        return Native::request('share', 'chooseText', compact('text'));
    }

    /** @param non-empty-list<string> $paths As in files(), with chooser completion. */
    public static function chooseFiles(array $paths): NativeRequest
    {
        self::validateFiles($paths);
        return Native::request('share', 'chooseFiles', compact('paths'));
    }
}

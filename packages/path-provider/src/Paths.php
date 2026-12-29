<?php

declare(strict_types=1);

namespace Surface\PathProvider;

use RuntimeException;
use Surface\Native;
use Surface\NativeRequest;
use Surface\Storage;

final class Paths
{
    /** Resolves to application-private data, cache and temporary roots on Android/iOS. */
    public static function mobile(): NativeRequest
    {
        return Native::request('path_provider', 'directories');
    }

    /** @return array{data:string,cache:string,temporary:string} */
    public static function desktop(string $appId): array
    {
        $data = (new Storage($appId))->directory();
        $home = getenv('HOME');
        $base = match (PHP_OS_FAMILY) {
            'Windows' => getenv('LOCALAPPDATA'),
            'Darwin' => $home ? "$home/Library/Caches" : false,
            default => getenv('XDG_CACHE_HOME') ?: ($home ? "$home/.cache" : false),
        };
        if (!$base || !(PHP_OS_FAMILY === 'Windows'
            ? preg_match('~^(?:[a-z]:[/\\\\]|[/\\\\]{2})~i', $base) : str_starts_with($base, '/'))) {
            throw new RuntimeException('Expected an absolute user cache directory.');
        }
        if (!is_dir($base) && !@mkdir($base, 0700, true) && !is_dir($base)) {
            throw new RuntimeException('Cannot create the user cache directory.');
        }
        $cache = self::child($base, $appId);
        if (PHP_OS_FAMILY === 'Windows') {
            $cache = self::child($cache, 'Cache');
        }
        return ['data' => $data, 'cache' => $cache, 'temporary' => self::child($cache, 'tmp')];
    }

    private static function child(string $base, string $name): string
    {
        $path = $base . DIRECTORY_SEPARATOR . $name;
        clearstatcache(true, $path);
        if (is_link($path) || (!is_dir($path) && !@mkdir($path, 0700) && !is_dir($path))
            || !is_writable($path) || !($resolved = realpath($path)) || dirname($resolved) !== realpath($base)) {
            throw new RuntimeException('Cannot use the application cache directory.');
        }
        return $resolved;
    }

    /** Claim a fresh scratch directory. The caller owns cleanup. */
    public static function scratch(string $temporary): string
    {
        if ($temporary === '' || is_link($temporary) || !is_dir($temporary) || !($base = realpath($temporary))) {
            throw new RuntimeException('Invalid temporary directory.');
        }
        $path = $base . DIRECTORY_SEPARATOR . 'surface-' . bin2hex(random_bytes(16));
        if (!@mkdir($path, 0700)) {
            throw new RuntimeException('Cannot create scratch directory.');
        }
        return $path;
    }
}

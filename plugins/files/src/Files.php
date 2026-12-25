<?php

declare(strict_types=1);

namespace Surface\Files;

use InvalidArgumentException;
use Surface\Native;
use Surface\NativeRequest;

final class Files
{
    public static function pick(string $mimeType = '*/*'): NativeRequest
    {
        return Native::request('files', 'pick', compact('mimeType'));
    }

    /** Resolve to a list of at most 16 documents (1 MiB total), or null on cancellation. */
    public static function pickMany(string $mimeType = '*/*', int $limit = 8): NativeRequest
    {
        if ($limit < 1 || $limit > 16) {
            throw new InvalidArgumentException('Expected a document limit from 1 to 16.');
        }
        if (!preg_match('~\A(?:\*/\*|[a-zA-Z0-9.+_-]+/(?:\*|[a-zA-Z0-9.+_-]+))\z~', $mimeType)) {
            throw new InvalidArgumentException('Invalid document MIME type.');
        }
        return Native::request('files', 'pickMany', compact('mimeType', 'limit'));
    }

    /** Open one user-selected document for bounded, sequential reads. */
    public static function open(string $mimeType = '*/*'): NativeRequest
    {
        return Native::request('files', 'open', compact('mimeType'));
    }

    public static function read(string $id): NativeRequest
    {
        return Native::request('files', 'read', compact('id'));
    }

    public static function close(string $id): NativeRequest
    {
        return Native::request('files', 'close', compact('id'));
    }
}

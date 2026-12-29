<?php

declare(strict_types=1);

namespace Surface\Printing;

use InvalidArgumentException;
use Surface\Native;
use Surface\NativeRequest;

final class Printing
{
    public static function available(): NativeRequest
    {
        return Native::request('printing', 'available');
    }

    public static function pdf(string $bytes, string $title = 'Document'): NativeRequest
    {
        if (strlen($bytes) > 8388608 || !str_starts_with($bytes, '%PDF-') || !str_contains(substr($bytes, -1024), '%%EOF')) {
            throw new InvalidArgumentException('Expected PDF data up to 8 MiB.');
        }
        if (strlen($title) > 128 || !preg_match('/\S/u', $title) || preg_match('/[\x00-\x1f\x7f]/', $title)) {
            throw new InvalidArgumentException('Expected a nonblank UTF-8 title of up to 128 bytes.');
        }
        return Native::request('printing', 'pdf', ['pdf' => base64_encode($bytes), 'title' => $title]);
    }
}

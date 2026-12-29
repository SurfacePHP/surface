<?php

declare(strict_types=1);

namespace Surface\Multipart;

use InvalidArgumentException;

final class Multipart
{
    private array $parts = [];
    private readonly string $boundary;

    public function __construct(?string $boundary = null)
    {
        $this->boundary = $boundary ?? bin2hex(random_bytes(18));
        if (!preg_match('/^[a-z0-9_-]{1,70}$/iD', $this->boundary)) {
            throw new InvalidArgumentException('Invalid multipart boundary');
        }
    }

    public function add(string $field, string $bytes, ?string $filename = null, string $type = 'application/octet-stream'): void
    {
        if (!preg_match('/^[a-z0-9_.\[\]-]+$/iD', $field) || str_contains($bytes, "--$this->boundary")
            || !preg_match('~^[a-z0-9.+_-]+/[a-z0-9.+_-]+$~iD', $type)) {
            throw new InvalidArgumentException('Invalid part header or colliding boundary');
        }
        $header = "Content-Disposition: form-data; name=\"$field\"";
        if ($filename !== null) {
            if ($filename === '' || strpbrk($filename, "\"\\/") !== false || preg_match('/[\x00-\x1f\x7f]/', $filename)) {
                throw new InvalidArgumentException('Expected a plain filename');
            }
            $header .= "; filename=\"$filename\"\r\nContent-Type: $type";
        }
        $this->parts[] = "--$this->boundary\r\n$header\r\n\r\n$bytes\r\n";
    }

    public function contentType(): string
    {
        return "multipart/form-data; boundary=$this->boundary";
    }

    public function body(): string
    {
        if (!$this->parts) {
            throw new InvalidArgumentException('Empty form');
        }
        return implode('', $this->parts) . "--$this->boundary--\r\n";
    }
}

<?php

declare(strict_types=1);

// This file also ships on its own alongside sources.json. Never execute a restored file.
function requireSource(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function sourcePath(string $name): string
{
    requireSource(!strpbrk($name, "\\:\0") && !array_intersect(explode('/', $name), ['', '.', '..', '.git']),
        "Invalid source path: $name");
    return $name;
}

function readTar($stream, int $size): string
{
    $bytes = '';
    while (strlen($bytes) < $size) {
        $chunk = gzread($stream, min(65536, $size - strlen($bytes)));
        requireSource($chunk !== false && $chunk !== '', 'Truncated source archive');
        $bytes .= $chunk;
    }
    return $bytes;
}

function tarOctal(string $value): int
{
    $value = trim($value, " \0");
    requireSource((bool) preg_match('/^[0-7]+$/D', $value), 'Invalid tar metadata');
    return octdec($value);
}

function restorePart(string $archive, string $target, object $part): int
{
    requireSource(is_file($archive) && !is_link($archive) && hash_equals($part->sha256, hash_file('sha256', $archive)),
        "Archive checksum mismatch: $archive");
    $stream = gzopen($archive, 'rb');
    $remaining = (array) $part->files;
    $total = count($remaining);
    try {
        $zero = str_repeat("\0", 512);
        while (($header = readTar($stream, 512)) !== $zero) {
            $sum = array_sum(unpack('C*', substr_replace($header, '        ', 148, 8)));
            requireSource($sum === tarOctal(substr($header, 148, 8)), 'Invalid tar header checksum');
            $mode = tarOctal(substr($header, 100, 8));
            requireSource(in_array($header[156], ["\0", '0'], true) && in_array($mode, [0644, 0755], true),
                'Expected regular source files');
            $prefix = rtrim(substr($header, 345, 155), "\0");
            $name = sourcePath(($prefix === '' ? '' : "$prefix/") . rtrim(substr($header, 0, 100), "\0"));
            requireSource(isset($remaining[$name]), "Unlisted or duplicate file: $name");
            $size = tarOctal(substr($header, 124, 12));
            $file = "$target/$name";
            if (!is_dir(dirname($file))) {
                requireSource(mkdir(dirname($file), 0700, true), "Cannot create parent: $name");
            }
            $out = fopen($file, 'xb');
            requireSource(is_resource($out), "Occupied path: $name");
            try {
                for ($left = $size; $left > 0; $left -= $length) {
                    $length = min(65536, $left);
                    requireSource(fwrite($out, readTar($stream, $length)) === $length, "Short write: $name");
                }
            } finally {
                fclose($out);
            }
            readTar($stream, (512 - $size % 512) % 512);
            requireSource(hash_equals($remaining[$name], hash_file('sha256', $file)), "File checksum mismatch: $name");
            unset($remaining[$name]);
            requireSource(chmod($file, $mode), "Cannot set mode: $name");
        }
        requireSource(!$remaining && readTar($stream, 512) === $zero, "Incomplete archive: $archive");
        while (!gzeof($stream)) {
            $padding = gzread($stream, 8192);
            requireSource($padding !== false && trim($padding, "\0") === '', 'Trailing tar content');
        }
    } finally {
        gzclose($stream);
    }
    return $total;
}

function restoreSources(string $dir, string $output, ?string $sdk): string
{
    $index = json_decode(file_get_contents("$dir/sources.json"), flags: JSON_THROW_ON_ERROR);
    requireSource($index->schema === 1 && ($sdk === null || $sdk === $index->sdk) && is_array($index->components)
        && $index->components !== [], 'Incompatible source manifests');
    $count = 0;
    foreach ($index->components as $part) {
        $target = $part->directory === '.' ? $output : "$output/" . sourcePath($part->directory);
        $count += restorePart("$dir/" . sourcePath($part->archive), $target, $part);
    }
    echo basename($dir), ': ', count($index->components), " components, $count files, SDK $index->sdk\n";
    return $index->sdk;
}

if (realpath($argv[0]) === __FILE__) {
    umask(0077);
    $from = __DIR__;
    $additional = [];
    $dest = null;
    for ($i = 1; $i < $argc; ++$i) {
        $arg = $argv[$i];
        if ($arg === '--from' || $arg === '--additional') {
            requireSource(isset($argv[$i + 1]) && is_dir($argv[$i + 1]), "Invalid directory: $arg");
            $path = realpath($argv[++$i]);
            if ($arg === '--from') {
                $from = $path;
            } else {
                $additional[] = $path;
            }
        } else {
            requireSource($dest === null && !str_starts_with($arg, '-'), "Invalid argument: $arg");
            $dest = $arg;
        }
    }
    requireSource($dest && !file_exists($dest) && !is_link($dest) && is_dir(dirname($dest)), 'Choose a new source directory');
    $work = dirname($dest) . '/.restore-' . bin2hex(random_bytes(12));
    requireSource(mkdir($work, 0700), 'Cannot reserve staging directory');
    try {
        $sdk = restoreSources($from, $work, null);
        foreach ($additional as $dir) {
            restoreSources($dir, $work, $sdk);
        }
        requireSource(!file_exists($dest) && !is_link($dest) && rename($work, $dest), 'Cannot publish sources');
        echo "Restored $dest\n";
    } finally {
        if (is_dir($work)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST) as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($work);
        }
    }
}

<?php

declare(strict_types=1);

require_once __DIR__ . '/build.php';
require_once __DIR__ . '/restore-source.php';
require_once __DIR__ . '/source-policy.php';

const RC_LIMIT = 2 << 30;

// Files relative to Android assets/ or the iOS app bundle. The same PHP
// release, static dependencies and CA snapshot ship on both platforms.
const RC_MOBILE_RESOURCES = [
    'PHP-LICENSE' => 'b42e4df5e50e6ecda1047d503d6d91d71032d09ed1027ba1ef29eed26f890c5a',
    'OPENSSL-LICENSE' => '7d5450cb2d142651b8afa315b5f238efc805dad827d91ba367d8516bc9d49e7a',
    'LIBZIP-LICENSE' => '84a3444c82344fe8e6e13e5745a3e74dc13abd714d307aa0eb41ae26e51f9ae7',
    'MOZILLA-CA-LICENSE' => 'fab3dd6bdab226f1c08630b1dd917e11fcb4ec5e1e020e2c16f83a0a13863e85',
    'surface-app/cacert.crt' => 'e356a5219f234da64b8589947e3a6f1ed9fc0906358c8d354d804bf3c0ff2f12',
];

function rcMobileResources(array $hashes, string $prefix, array $pins = RC_MOBILE_RESOURCES): void
{
    ensure(array_keys($pins) === array_keys(RC_MOBILE_RESOURCES), 'Incomplete mobile resource list');
    foreach ($pins as $name => $hash) {
        ensure(($hashes[$prefix . $name] ?? '') === $hash, "Missing or changed mobile resource: $prefix$name");
    }
    foreach ($hashes as $name => $_) {
        ensure(basename($name) !== 'probe-ca.txt', 'Unexpected mobile test CA');
    }
}

// Share the same byte budget across members, even for many small files.
final class RcStream
{
    private int $next = 0;
    public readonly int $mib;

    public function __construct(int $mib = 3)
    {
        ensure($mib >= 1 && $mib <= 3, 'Expected 1 to 3 MiB/s');
        $this->mib = $mib * self::multiplier([
            'SURFACE_CI_ARCHIVES' => getenv('SURFACE_CI_ARCHIVES'),
            'GITHUB_ACTIONS' => getenv('GITHUB_ACTIONS'),
            'GITHUB_REPOSITORY' => getenv('GITHUB_REPOSITORY'),
            'GITHUB_REPOSITORY_ID' => getenv('GITHUB_REPOSITORY_ID'),
            'RUNNER_ENVIRONMENT' => getenv('RUNNER_ENVIRONMENT'),
        ]);
    }

    // Only the public observer and installation jobs opt in. The requested
    // rate, archive sizes, member validation and digest checks stay unchanged.
    public static function multiplier(array $environment): int
    {
        return ($environment['SURFACE_CI_ARCHIVES'] ?? null) === '1'
            && ($environment['GITHUB_ACTIONS'] ?? null) === 'true'
            && ($environment['GITHUB_REPOSITORY'] ?? null) === 'SurfacePHP/surface'
            && ($environment['GITHUB_REPOSITORY_ID'] ?? null) === '1486497706'
            && ($environment['RUNNER_ENVIRONMENT'] ?? null) === 'github-hosted' ? 32 : 1;
    }

    public function read($stream, int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $part = fread($stream, min(65536, $length - strlen($data)));
            ensure($part !== false && $part !== '', 'Truncated artifact');
            $this->pace(strlen($part));
            $data .= $part;
        }
        return $data;
    }

    public function pace(int $bytes): void
    {
        $this->next = max($this->next, hrtime(true)) + (int) ceil($bytes * 1e9 / ($this->mib << 20));
        $delay = $this->next - hrtime(true);
        if ($delay > 2_000_000) {
            usleep((int) ceil($delay / 1000));
        }
    }

    public function digest(string $file): string
    {
        $input = fopen($file, 'rb');
        $hash = hash_init('sha256');
        try {
            while (!feof($input)) {
                $chunk = fread($input, 65536);
                ensure($chunk !== false && ($chunk !== '' || feof($input)), "Unreadable file: $file");
                $this->pace(strlen($chunk));
                hash_update($hash, $chunk);
            }
        } finally {
            fclose($input);
        }
        return hash_final($hash);
    }
}

function rcPath(string $path): string
{
    $name = str_ends_with($path, '/') ? substr($path, 0, -1) : $path;
    ensure(preg_match('~[\\\\:\x00-\x1f]~', $name) === 0, 'Invalid artifact path');
    foreach (explode('/', $name) as $part) {
        ensure($part !== '' && strtolower($part) !== '.git' && $part === rtrim($part, '. '), 'Invalid artifact path');
    }
    return $name;
}

function rcInventory(string $root, RcStream $budget): array
{
    ensure(is_dir($root) && !is_link($root), 'Missing artifact directory');
    $files = [];
    $entries = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::SELF_FIRST) as $entry) {
        ensure(!$entry->isLink() && ($entry->isDir() || $entry->isFile()), 'Unexpected artifact entry');
        if ($entry->isFile()) {
            $path = substr($entry->getPathname(), strlen($root) + 1);
            $name = rcPath(str_replace(DIRECTORY_SEPARATOR, '/', $path));
            $files[$name] = $budget->digest($entry->getPathname());
        }
    }
    ensure($files !== [], 'Empty artifact');
    ksort($files);
    return $files;
}

function rcZipMembers(ZipArchive $zip, bool $regularOnly = false): Generator
{
    $left = RC_LIMIT;
    $seen = [];
    ensure($zip->numFiles > 0 && $zip->numFiles <= 30000, 'Invalid archive size');
    for ($i = 0; $i < $zip->numFiles; ++$i) {
        $item = $zip->statIndex($i);
        $name = rcPath($item['name']);
        $dir = str_ends_with($item['name'], '/');
        ensure($zip->getExternalAttributesIndex($i, $os, $attrs), 'Missing ZIP attributes');
        $mode = $attrs >> 16;
        $type = $mode & 0170000;
        ensure($regularOnly ? (!$dir && $type === 0100000) : ($type === 0 || $type === ($dir ? 0040000 : 0100000)),
            'Non-regular ZIP member');
        ensure(!isset($seen[$name]) && $item['size'] >= 0 && $item['size'] <= $left && (!$dir || $item['size'] === 0),
            'Invalid artifact inventory');
        $seen[$name] = true;
        $left -= $item['size'];
        yield $name => [$i, $mode, $item['size'], $dir];
    }
}

function rcZipDigest(ZipArchive $zip, int $index, RcStream $budget): string
{
    $item = $zip->statIndex($index);
    $stream = $zip->getStreamIndex($index);
    $hash = hash_init('sha256');
    $crc = hash_init('crc32b');
    try {
        for ($left = $item['size']; $left > 0; $left -= strlen($bytes)) {
            $bytes = $budget->read($stream, min($left, 65536));
            hash_update($hash, $bytes);
            hash_update($crc, $bytes);
        }
        ensure(fread($stream, 1) === '' && feof($stream) && hexdec(hash_final($crc)) === $item['crc'], 'Wrong ZIP size or CRC');
        return hash_final($hash);
    } finally {
        fclose($stream);
    }
}

function rcWriteMember($stream, string $target, int $size, int $mode, RcStream $budget): void
{
    directory(dirname($target));
    $out = fopen($target, 'xb');
    try {
        while ($size > 0) {
            $length = min($size, 65536);
            ensure(fwrite($out, $budget->read($stream, $length)) === $length, 'Short artifact write');
            $size -= $length;
        }
    } finally {
        fclose($out);
    }
    chmod($target, ($mode & 0111) ? 0755 : 0644);
}

function rcUnpackTar($stream, int $bytes, string $dest, RcStream $budget): void
{
    $seen = [];
    $zero = str_repeat("\0", 512);
    $long = null;
    ensure($bytes > 0 && $bytes <= RC_LIMIT && $bytes % 512 === 0, 'Invalid tar size');
    while ($bytes >= 1024) {
        $header = $budget->read($stream, 512);
        $bytes -= 512;
        if ($header === $zero) {
            ensure($seen !== [] && $long === null, 'Incomplete tar');
            while ($bytes) {
                $length = min($bytes, 65536);
                ensure(trim($budget->read($stream, $length), "\0") === '', 'Trailing tar content');
                $bytes -= $length;
            }
            return;
        }
        $sum = array_sum(unpack('C*', substr_replace($header, '        ', 148, 8)));
        ensure($sum === tarOctal(substr($header, 148, 8)), 'Invalid tar header checksum');
        $size = tarOctal(substr($header, 124, 12));
        $padding = (512 - $size % 512) % 512;
        ensure($size + $padding <= $bytes, 'Invalid tar member length');
        $bytes -= $size + $padding;
        $type = $header[156];
        if ($type === 'L') {
            ensure($long === null && $size > 1 && $size <= 4096, 'Invalid GNU tar name');
            $long = rtrim($budget->read($stream, $size), "\0");
        } else {
            ensure(in_array($type, ["\0", '0', '5'], true), 'Non-regular tar entry');
            $prefix = substr($header, 257, 6) === "ustar\0" ? rtrim(substr($header, 345, 155), "\0") : '';
            $name = rcPath($long ?? (($prefix === '' ? '' : "$prefix/") . rtrim(substr($header, 0, 100), "\0")));
            $long = null;
            ensure(!isset($seen[$name]) && count($seen) < 30000, 'Invalid tar inventory');
            $seen[$name] = true;
            if ($type === '5') {
                ensure($size === 0, 'Unexpected directory data');
                directory("$dest/$name");
            } else {
                rcWriteMember($stream, "$dest/$name", $size, tarOctal(substr($header, 100, 8)), $budget);
            }
        }
        $budget->read($stream, $padding);
    }
    throw new RuntimeException('Missing tar terminator');
}

function rcUnpack(string $path, string $dest, ?string $tar, RcStream $budget): void
{
    mkdir($dest, 0700);
    $zip = new ZipArchive();
    ensure($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'Cannot open artifact ZIP');
    try {
        foreach (rcZipMembers($zip) as $name => [$i, $mode, $size, $dir]) {
            if ($tar !== null) {
                ensure($zip->numFiles === 1 && !$dir && $name === $tar, 'Expected one tar archive');
            }
            if ($dir) {
                directory("$dest/$name");
                continue;
            }
            $stream = $zip->getStreamIndex($i);
            try {
                if ($tar === null) {
                    rcWriteMember($stream, "$dest/$name", $size, $mode, $budget);
                } else {
                    rcUnpackTar($stream, $size, $dest, $budget);
                }
                ensure(fread($stream, 1) === '' && feof($stream), 'Unexpected ZIP content');
            } finally {
                fclose($stream);
            }
        }
    } finally {
        $zip->close();
    }
}

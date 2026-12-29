<?php

declare(strict_types=1);

namespace Surface\Archive;

use Closure;
use FilesystemIterator;
use InvalidArgumentException;
use RuntimeException;
use UnexpectedValueException;
use ZipArchive;

final readonly class Archive
{
    public function __construct(
        private int $maxEntries = 1024,
        private int $maxFileBytes = 16_777_216,
        private int $maxTotalBytes = 67_108_864,
        private int $maxArchiveBytes = 67_108_864,
    ) {
        if (min($maxEntries, $maxFileBytes, $maxTotalBytes, $maxArchiveBytes) < 1) {
            throw new InvalidArgumentException('ZIP limits must be positive.');
        }
    }

    /** @param array<string|int, string> $files ZIP entry name => local file path */
    public function create(string $archive, array $files): void
    {
        if (!$files || count($files) > $this->maxEntries) {
            throw new InvalidArgumentException('Expected a nonempty file map within the entry limit.');
        }
        $nodes = $sources = [];
        $total = 0;
        foreach ($files as $name => $file) {
            if (!is_string($file)) {
                throw new InvalidArgumentException('Expected a local file path.');
            }
            $file = self::localPath($file);
            $size = self::fileSize($file);
            $this->register($nodes, $total, (string) $name, false, $size);
            $sources[] = [(string) $name, $file, $size];
        }

        self::publish($archive, function (string $stage) use ($sources): string {
            $path = "$stage/archive.zip";
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new RuntimeException('Cannot create ZIP.');
            }
            try {
                foreach ($sources as [$name, $file, $size]) {
                    // A length of zero in addFile() means read to EOF.
                    $added = $size === 0
                        ? $zip->addFromString($name, '', ZipArchive::FL_ENC_UTF_8)
                        : $zip->addFile($file, $name, 0, $size, ZipArchive::FL_ENC_UTF_8);
                    if (!$added) {
                        throw new RuntimeException('Cannot add ZIP entry.');
                    }
                }
            } finally {
                if (!@$zip->close()) {
                    throw new RuntimeException('Cannot finish ZIP.');
                }
            }
            $this->checkArchiveSize($path);
            return $path;
        });
    }

    /** @return list<array{name: string, size: int, directory: bool, crc: int}> */
    public function entries(string $archive): array
    {
        return $this->read($archive, null);
    }

    public function extract(string $archive, string $destination): void
    {
        $this->read($archive, $destination);
    }

    private function read(string $archive, ?string $destination): array
    {
        $archive = self::localPath($archive);
        $this->checkArchiveSize($archive);
        $zip = new ZipArchive();
        if ($zip->open($archive, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new UnexpectedValueException('Cannot open ZIP.');
        }
        try {
            if ($zip->numFiles > $this->maxEntries) {
                throw new UnexpectedValueException('Too many ZIP entries.');
            }
            $entries = $nodes = [];
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $stat = $zip->statIndex($i);
                if (!$stat || !$zip->getExternalAttributesIndex($i, $os, $attributes)
                    || ($stat['encryption_method'] ?? null) !== ZipArchive::EM_NONE
                    || !in_array($stat['comp_method'], [ZipArchive::CM_STORE, ZipArchive::CM_DEFLATE], true)) {
                    throw new UnexpectedValueException('Unsupported ZIP entry.');
                }
                $name = $stat['name'];
                $directory = str_ends_with($name, '/');
                $type = ($attributes >> 16) & 0170000;
                // Reject links, special Unix files and Windows reparse points.
                if (($type !== 0 && $type !== ($directory ? 0040000 : 0100000))
                    || ($attributes & 0x400) || (!$directory && ($attributes & 0x10))
                    || ($directory && $stat['size'] !== 0)) {
                    throw new UnexpectedValueException('Invalid ZIP entry type.');
                }
                $this->register($nodes, $total, $name, $directory, $stat['size']);
                $entries[] = ['name' => $name, 'size' => $stat['size'], 'directory' => $directory, 'crc' => $stat['crc']];
            }

            if ($destination !== null) {
                self::publish($destination, static function (string $stage) use ($nodes, $entries, $zip): string {
                    // Parents precede children. Never reuse a directory alias on the host filesystem.
                    foreach ($nodes as [$path, $directory]) {
                        if ($directory && !@mkdir("$stage/$path", 0700)) {
                            throw new RuntimeException('Cannot create ZIP directory.');
                        }
                    }
                    foreach ($entries as $index => $entry) {
                        if (!$entry['directory']) {
                            self::copyEntry($zip, $index, $entry, "$stage/{$entry['name']}");
                        }
                    }
                    return $stage;
                });
            }
            return $entries;
        } finally {
            $zip->close();
        }
    }

    /** Track implicit parents as well as explicit entries, in either ZIP order. */
    private function register(array &$nodes, int &$total, string $name, bool $directory, int $size): void
    {
        if ($size < 0 || $size > $this->maxFileBytes || $size > $this->maxTotalBytes - $total) {
            throw new UnexpectedValueException('ZIP data exceeds the byte limits.');
        }
        $total += $size;
        if (strlen($name) > 512) {
            throw new UnexpectedValueException('Invalid ZIP name.');
        }
        $parts = explode('/', $directory ? substr($name, 0, -1) : $name);
        if (count($parts) > 16) {
            throw new UnexpectedValueException('ZIP path is too deep.');
        }
        $path = '';
        foreach ($parts as $index => $part) {
            self::checkComponent($part);
            $path = $path === '' ? $part : "$path/$part";
            $key = strtolower($path);
            $explicit = $index === array_key_last($parts);
            $isDir = !$explicit || $directory;
            if (isset($nodes[$key])) {
                [$previous, $wasDir, $listed] = $nodes[$key];
                if ($previous !== $path || !$wasDir || !$isDir || ($explicit && $listed)) {
                    throw new UnexpectedValueException('Conflicting ZIP paths.');
                }
                $explicit = $explicit || $listed;
            }
            $nodes[$key] = [$path, $isDir, $explicit];
        }
    }

    private static function checkComponent(string $part): void
    {
        if ($part === '' || strlen($part) > 255 || !preg_match('//u', $part) || strpbrk($part, "\\:<>\"|?*") !== false
            || preg_match('/[\x00-\x1f\x7f]|[. ]$/D', $part)
            || preg_match('/^(?:con|prn|aux|nul|conin\$|conout\$|(?:com|lpt)[0-9¹²³]) *(?:\.|$)/iuD', $part)) {
            throw new UnexpectedValueException('Unsafe path component.');
        }
    }

    private static function localPath(string $path): string
    {
        clearstatcache(true);
        $prefix = '';
        if (PHP_OS_FAMILY === 'Windows') {
            $path = str_replace('\\', '/', $path);
            if (preg_match('~^[a-z]:/~i', $path)) {
                $prefix = substr($path, 0, 3);
                $path = substr($path, 3);
            }
        } elseif (str_starts_with($path, '/')) {
            $prefix = '/';
            $path = substr($path, 1);
        }
        foreach (explode('/', $path) as $part) {
            self::checkComponent($part);
            $prefix .= $part;
            if (is_link($prefix)) {
                throw new InvalidArgumentException('Symbolic links are not allowed.');
            }
            $prefix .= '/';
        }
        return substr($prefix, 0, -1);
    }

    private static function fileSize(string $path): int
    {
        if (!is_file($path) || !is_readable($path) || ($size = filesize($path)) === false || $size < 0) {
            throw new RuntimeException('Expected a readable regular file.');
        }
        return $size;
    }

    private function checkArchiveSize(string $path): void
    {
        if (self::fileSize($path) > $this->maxArchiveBytes) {
            throw new UnexpectedValueException('ZIP exceeds the archive byte limit.');
        }
    }

    private static function copyEntry(ZipArchive $zip, int $index, array $entry, string $path): void
    {
        $input = @$zip->getStreamIndex($index);
        if (!$input) {
            throw new UnexpectedValueException('Unreadable ZIP entry.');
        }
        try {
            $output = @fopen($path, 'xb');
            if (!$output) {
                throw new RuntimeException('Cannot create extracted file.');
            }
            try {
                $crc = hash_init('crc32b');
                $left = $entry['size'];
                while (!feof($input)) {
                    $data = @fread($input, 65536);
                    if ($data === false || ($data === '' && !feof($input)) || strlen($data) > $left) {
                        throw new UnexpectedValueException('Invalid ZIP data stream.');
                    }
                    $left -= strlen($data);
                    hash_update($crc, $data);
                    if (fwrite($output, $data) !== strlen($data)) {
                        throw new RuntimeException('Cannot write extracted file.');
                    }
                }
                if ($left !== 0 || hash_final($crc, true) !== pack('N', $entry['crc'])) {
                    throw new UnexpectedValueException('ZIP size or checksum mismatch.');
                }
                if (!fflush($output)) {
                    throw new RuntimeException('Cannot flush extracted file.');
                }
            } finally {
                if (!fclose($output)) {
                    throw new RuntimeException('Cannot close extracted file.');
                }
            }
        } finally {
            fclose($input);
        }
    }

    private static function publish(string $destination, Closure $write): void
    {
        $destination = self::localPath($destination);
        $parent = dirname($destination);
        if (!is_dir($parent) || file_exists($destination)) {
            throw new RuntimeException('Expected an unused path under an existing directory.');
        }
        $stage = $parent . '/.surface-archive-' . bin2hex(random_bytes(16));
        if (!mkdir($stage, 0700)) {
            throw new RuntimeException('Cannot create ZIP staging directory.');
        }
        try {
            $result = $write($stage);
            clearstatcache(true);
            if (is_link($destination) || file_exists($destination) || !rename($result, $destination)) {
                throw new RuntimeException('Cannot publish ZIP result.');
            }
        } finally {
            if (is_dir($stage)) {
                self::removeTree($stage);
            }
        }
    }

    private static function removeTree(string $path): void
    {
        foreach (new FilesystemIterator($path) as $item) {
            if (!$item->isLink() && $item->isDir()) {
                self::removeTree($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($path);
    }
}

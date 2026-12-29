<?php

declare(strict_types=1);

use Surface\Archive\Archive;

require dirname(__DIR__, 3) . '/autoload.php';
require dirname(__DIR__, 3) . '/tests/support.php';
require dirname(__DIR__) . '/src/Archive.php';

function archiveRejects(Closure $operation, string $description): void
{
    try {
        $operation();
    } catch (InvalidArgumentException | RuntimeException) {
        return;
    }
    throw new RuntimeException("Accepted $description");
}

function zipFixture(string $path, array $files, ?int $mode = null): void
{
    $zip = new ZipArchive();
    ensure($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) === true, 'Cannot create fixture');
    foreach ($files as $name => $contents) {
        if ($contents === null) {
            ensure($zip->addEmptyDir($name), 'Cannot add fixture directory');
        } else {
            ensure($zip->addFromString($name, $contents), 'Cannot add fixture file');
            ensure($zip->setCompressionName($name, ZipArchive::CM_STORE), 'Cannot store fixture file');
            if ($mode !== null) {
                ensure($zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, $mode << 16), 'Cannot set mode');
            }
        }
    }
    ensure($zip->close(), 'Cannot finish fixture');
}

$root = realpath(workspace('archive'));
ensure($root !== false, 'Missing workspace');
$archive = new Archive();
$path = "$root/data.zip";
$bytes = str_repeat("A\0B\xff", 20_000);
file_put_contents("$root/input", $bytes);
file_put_contents("$root/empty", '');
$files = ['docs/ноты.bin' => "$root/input", 'empty' => "$root/empty", 'docs/copy' => "$root/input"];
$archive->create($path, $files);
$entries = $archive->entries($path);
ensure(array_column($entries, 'name') === array_keys($files), 'Unexpected ZIP entry names or order');
ensure(array_column($entries, 'size') === [80_000, 0, 80_000], 'Incorrect ZIP sizes');
ensure(!$entries[0]['directory'] && $entries[0]['crc'] === crc32($bytes), 'Incorrect file metadata');
$archive->extract($path, "$root/result");
foreach ($files as $name => $source) {
    ensure(file_get_contents("$root/result/$name") === file_get_contents($source), "Bad round trip: $name");
}

zipFixture("$root/dirs.zip", ['late/readme' => 'text', 'late' => null, 'empty' => null]);
ensure($archive->entries("$root/dirs.zip")[1]['directory'], 'Directory omitted');
$archive->extract("$root/dirs.zip", "$root/dirs");
ensure(is_dir("$root/dirs/empty") && file_get_contents("$root/dirs/late/readme") === 'text', 'Bad directory handling');

$before = hash_file('sha256', $path);
archiveRejects(fn() => $archive->create($path, ['new' => "$root/empty"]), 'existing ZIP');
archiveRejects(fn() => $archive->extract($path, "$root/result"), 'existing extraction directory');
archiveRejects(fn() => $archive->extract($path, "$root/input"), 'existing extraction file');
ensure(hash_file('sha256', $path) === $before && file_get_contents("$root/input") === $bytes, 'Overwrote a file');
ensure(file_get_contents("$root/result/docs/copy") === $bytes, 'Overwrote an extracted file');

$new = "$root/new.zip";
$out = "$root/rejected";
archiveRejects(fn() => new Archive(maxTotalBytes: 0), 'zero limit');
archiveRejects(fn() => $archive->create($new, []), 'empty map');
foreach (["$root/missing", "$root/result", "$root/../input", 'php://memory', "bad\0file"] as $source) {
    archiveRejects(fn() => $archive->create($new, ['x' => $source]), 'invalid local source');
}
foreach (['', '../escape', '/absolute', 'C:/file', 'a\\b', './x', 'a//b', 'a/', 'nul.txt', 'COM1', 'x.',
    'name ', 'a:b', "bad\0name", "bad\nname", "\xff", str_repeat('a/', 16) . 'x', str_repeat('a', 256)] as $name) {
    archiveRejects(fn() => $archive->create($new, [$name => "$root/input"]), 'unsafe ZIP name');
}
archiveRejects(fn() => $archive->create($new, ['a' => "$root/input", 'A/b' => "$root/input"]), 'file as parent');

foreach ([
    new Archive(maxEntries: 2),
    new Archive(maxFileBytes: 79_999),
    new Archive(maxTotalBytes: 159_999),
    new Archive(maxArchiveBytes: 10),
] as $limited) {
    archiveRejects(fn() => $limited->create($new, $files), 'oversized create');
    archiveRejects(fn() => $limited->entries($path), 'oversized listing');
    archiveRejects(fn() => $limited->extract($path, $out), 'oversized extraction');
    ensure(!file_exists($new) && !file_exists($out), 'Published an oversized result');
}

foreach ([
    [['safe' => 'first', '../escape' => 'outside'], null],
    [['dir/../../escape' => 'outside'], null],
    [['a' => 'one', 'A' => 'two'], null],
    [['a/b' => 'one', 'a' => 'two'], null],
    [['root' => 'one', 'root/b' => 'two'], null],
    [['link' => '../input'], 0120777],
    [['pipe' => ''], 0010644],
] as $i => [$contents, $mode]) {
    $bad = "$root/invalid-$i.zip";
    zipFixture($bad, $contents, $mode);
    archiveRejects(fn() => $archive->entries($bad), "unsafe listing $i");
    archiveRejects(fn() => $archive->extract($bad, $out), "unsafe extraction $i");
    ensure(!file_exists("$root/escape") && !file_exists($out), 'Unsafe ZIP wrote files');
}

file_put_contents("$root/not.zip", 'invalid');
archiveRejects(fn() => $archive->entries("$root/not.zip"), 'invalid ZIP');
$damaged = "$root/damaged.zip";
zipFixture($damaged, ['nested/ok' => 'first', 'nested/broken' => 'original-data']);
$data = str_replace('original-data', 'modified-data', file_get_contents($damaged), $count);
ensure($count === 1, 'Cannot corrupt stored payload');
file_put_contents($damaged, $data);
archiveRejects(fn() => $archive->extract($damaged, $out), 'incorrect checksum');
ensure(!file_exists($out), 'Published a partial extraction');

if (PHP_OS_FAMILY !== 'Windows') {
    ensure(symlink("$root/input", "$root/link"), 'Cannot link input');
    ensure(symlink($path, "$root/link.zip"), 'Cannot link ZIP');
    ensure(symlink("$root/result", "$root/parent"), 'Cannot link directory');
    ensure(symlink("$root/absent", "$root/dangling"), 'Cannot create dangling link');
    archiveRejects(fn() => $archive->create($new, ['f' => "$root/link"]), 'linked source');
    archiveRejects(fn() => $archive->entries("$root/link.zip"), 'linked ZIP');
    archiveRejects(fn() => $archive->create("$root/parent/out.zip", $files), 'linked destination parent');
    archiveRejects(fn() => $archive->extract($path, "$root/parent/out"), 'linked extraction parent');
    archiveRejects(fn() => $archive->extract($path, "$root/dangling"), 'dangling destination');
    ensure(is_link("$root/dangling") && !file_exists("$root/absent"), 'Followed or replaced a dangling link');
}
ensure(!file_exists($new) && !glob("$root/.surface-archive-*"), 'Leaked ZIP staging data');
echo "Archive: ZIP round trip, metadata, limits, paths, links, corruption and cleanup passed\n";

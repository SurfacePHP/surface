<?php

declare(strict_types=1);

require is_file(__DIR__ . '/../cli.php') ? __DIR__ . '/../cli.php' : __DIR__ . '/../../scripts/cli.php';

[, $action, $stage, $template] = $argv;
$files = [];
$includeAssets = $action !== 'append' || is_dir("$stage/plugin-java/admob");
foreach ($includeAssets ? ['lib', 'assets'] : ['lib'] as $directory) {
    $tree = new RecursiveDirectoryIterator("$stage/$directory", FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($tree) as $path => $item) {
        if ($item->isFile()) {
            $files[substr($path, strlen($stage) + 1)] = $path;
        }
    }
}
$base = glob("$template/classes*.dex");
foreach ($base as $path) {
    $files[basename($path)] = $path;
}
$index = count($base) + 1;
foreach ($template === "$stage/dex" ? [] : glob("$stage/dex/classes*.dex") as $path) {
    $files["classes$index.dex"] = $path;
    ++$index;
}
$apk = new ZipArchive();
if ($action === 'append') {
    ensure($apk->open("$stage/unaligned.apk") === true, 'Cannot open APK');
    foreach ($files as $name => $path) {
        ensure($apk->addFile($path, $name), "Cannot add $name");
    }
    ensure($apk->close(), 'Cannot write APK');
    exit();
}
[, , , , $output, $aapt] = $argv;
ensure($apk->open($output, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'Corrupt APK');
$dex = [];
for ($i = 0; $i < $apk->numFiles; ++$i) {
    $entry = $apk->statIndex($i);
    $name = $entry['name'];
    $data = $apk->getFromIndex($i);
    ensure($data !== false && crc32($data) === $entry['crc'], "Corrupt APK entry: $name");
    if (str_starts_with($name, 'lib/') && str_ends_with($name, '.so')) {
        ensure(isset($files[$name]), "Unexpected library: $name");
    }
    if (isset($files[$name])) {
        ensure($data === file_get_contents($files[$name]), "Changed: $name");
        unset($files[$name]);
    }
    if (preg_match('/^classes\d*\.dex$/D', $name)) {
        $dex[] = $data;
    }
}
ensure(!$files, 'Missing APK entries: ' . implode(', ', array_keys($files)));
foreach (readJson("$stage/assets/surface-plugins.json") as $class) {
    $descriptor = 'L' . str_replace('.', '/', $class) . ';';
    ensure(array_any($dex, fn($contents) => str_contains($contents, $descriptor)), "Missing Java plugin class: $class");
}
$process = proc_open([$aapt, 'dump', 'permissions', $output], [STDIN, ['pipe', 'w'], STDERR], $pipes);
$dump = stream_get_contents($pipes[1]);
fclose($pipes[1]);
ensure(proc_close($process) === 0, 'Cannot inspect APK permissions');
preg_match_all("/uses-permission: name='([^']+)'/", $dump, $matches);
$manifest = new DOMDocument();
$manifest->load("$stage/AndroidManifest.xml");
$expected = [];
foreach ($manifest->getElementsByTagName('uses-permission') as $node) {
    $expected[] = $node->getAttributeNS('http://schemas.android.com/apk/res/android', 'name');
}
ensure(!array_diff($expected, $matches[1]) && !array_diff($matches[1], $expected), 'Unexpected APK permissions');
echo "APK payload verified: $apk->numFiles entries\n";

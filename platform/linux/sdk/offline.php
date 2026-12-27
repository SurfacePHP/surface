<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../scripts/cli.php';

ensure($argc === 3 && is_dir($argv[1]), 'Expected release directory and destination archive');
$root = realpath($argv[1]);
$output = $argv[2];
ensure(!file_exists($output) && !is_link($output), 'Choose a new output file');
$sdk = new ZipArchive();
ensure($sdk->open("$root/surface-sdk-linux-x64.zip", ZipArchive::RDONLY) === true, 'Cannot read SDK ZIP');
$bundle = new ZipArchive();
$work = temporary(dirname($output), '.offline-');
try {
    ensure($bundle->open("$work/offline.zip", ZipArchive::CREATE | ZipArchive::EXCL) === true, 'Cannot create offline ZIP');
    $add = static function (string $name, string $hash) use ($root, $bundle): string {
        $path = "$root/$name";
        ensure(is_file($path) && realpath($path) === $path, "Invalid companion: $name");
        $data = file_get_contents($path);
        ensure(hash_equals($hash, hash('sha256', $data)), "SHA-256 mismatch: $name");
        ensure($bundle->addFromString($name, $data)
            && $bundle->setCompressionName($name, ZipArchive::CM_DEFLATE)
            && $bundle->setMtimeName($name, mktime(0, 0, 0, 1, 1, 2000))
            && $bundle->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100644 << 16), "Cannot add $name");
        return $data;
    };
    $index = $add('catalog/catalog.json', trim($sdk->getFromName('catalog.sha256')));
    $catalog = json_decode($index, false, flags: JSON_THROW_ON_ERROR);
    ensure($catalog->schema === 1 && $catalog->sdk === trim($sdk->getFromName('sdk-version')), 'Unexpected SDK version');
    foreach ($catalog->packages as $name => $item) {
        ensure(preg_match('~^surfacephp/([a-z][a-z0-9-]+)$~D', $name, $match)
            && preg_match('/^\d+\.\d+\.\d+(-(beta|rc)\.[1-9]\d*)?$/D', $item->version)
            && !(array) $item->native, 'Expected a public Composer artifact');
        $add("catalog/packages/$match[1]-$item->version.zip", $item->sha256);
    }
    $assets = json_decode($sdk->getFromName('plugin-assets.json'), true, flags: JSON_THROW_ON_ERROR);
    ksort($assets);
    foreach ($assets as $key => $digest) {
        ensure((bool) preg_match('~^(linux|android/(arm64-v8a|x86_64))/libsurface_plugin_[a-z0-9_]+\.so$~D', $key), 'Unexpected native library');
        $add(str_replace('/', '-', $key), $digest);
    }
    $count = $bundle->numFiles;
    ensure($bundle->close() && link("$work/offline.zip", $output), 'Cannot publish offline ZIP');
    echo "$count verified offline files\n";
} finally {
    unset($bundle);
    $sdk->close();
    removeTree($work);
}

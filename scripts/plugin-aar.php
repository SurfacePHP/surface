<?php

declare(strict_types=1);

require __DIR__ . '/build.php';

function resourceAar(string $folder, bool $write): void
{
    $root = realpath($folder);
    ensure($root !== false && !is_link("$root/res"), "Invalid resource folder: $folder");
    $android = readJson("$root/composer.json")->extra->surfacephp->android;
    $files = ['AndroidManifest.xml' => "$root/AndroidManifest.xml"];
    if (is_dir("$root/res")) {
        foreach (filesIn("$root/res") as $name => $path) {
            $files["res/$name"] = $path;
        }
    }
    ksort($files, SORT_STRING);
    $inputs = [];
    foreach ($files as $name => $path) {
        ensure(is_file($path) && realpath($path) === $path && str_ends_with($name, '.xml'), "Unexpected resource: $name");
        $inputs[$name] = file_get_contents($path);
        $xml = new DOMDocument();
        ensure($xml->loadXML($inputs[$name], LIBXML_NONET) && !$xml->doctype, "Invalid XML: $name");
        if ($name === 'AndroidManifest.xml') {
            $sdk = (new DOMXPath($xml))->query('/manifest/uses-sdk');
            foreach (['minSdkVersion', 'targetSdkVersion'] as $key) {
                ensure($sdk->length === 1 && $sdk->item(0)->getAttributeNS('http://schemas.android.com/apk/res/android', $key) === '33',
                    'Declare API 33 to avoid implicit legacy permissions');
            }
        }
    }
    foreach ($android->libraries as $name) {
        ensure((bool) preg_match('/^[\w.-]+\.aar$/D', $name), 'Expected a resource AAR');
        if (in_array($name, $android->generatedLibraries ?? [], true)) {
            echo "$name app-specific manifest checked\n";
            continue;
        }
        $target = "$root/$name";
        ensure(!is_link($target), "Refusing symlink: $name");
        $zip = new ZipArchive();
        if ($write) {
            if (is_file($target)) {
                ensure($zip->open($target, ZipArchive::RDONLY) === true, "Unreadable: $name");
                for ($i = 0; $i < $zip->numFiles; ++$i) {
                    ensure(isset($inputs[$zip->getNameIndex($i)]), "Additional files in $name; use original build system");
                }
                $zip->close();
            }
            $work = temporary($root, '.aar-');
            try {
                ensure($zip->open("$work/$name", ZipArchive::CREATE | ZipArchive::EXCL) === true, "Cannot create $name");
                foreach ($inputs as $entry => $bytes) {
                    ensure($zip->addFromString($entry, $bytes) && $zip->setCompressionName($entry, ZipArchive::CM_DEFLATE, 9)
                        && $zip->setMtimeName($entry, mktime(0, 0, 0, 1, 1, 2000))
                        && $zip->setExternalAttributesName($entry, ZipArchive::OPSYS_UNIX, 0100644 << 16), "Cannot add $entry");
                }
                ensure($zip->close(), "Cannot finish $name");
                rename("$work/$name", $target);
            } finally {
                removeTree($work);
            }
        }
        ensure($zip->open($target, ZipArchive::RDONLY) === true && $zip->numFiles === count($inputs), "Stale archive: $name");
        foreach ($inputs as $entry => $bytes) {
            ensure($zip->getFromName($entry) === $bytes, "Stale resource $entry in $name");
        }
        $zip->close();
        echo "$name verified ", count($inputs), " files\n";
    }
}

$folders = array_diff(array_slice($argv, 1), ['--write']);
ensure($folders !== [], 'Provide one or more resource packages');
foreach ($folders as $folder) {
    resourceAar($folder, in_array('--write', $argv, true));
}

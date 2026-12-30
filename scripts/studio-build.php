<?php

declare(strict_types=1);

// Apply the SDK overlay only to the pinned Studio sources or their prepared copy.
function studioBuildSource(string $entry, string $source): string
{
    $source = str_replace("\r\n", "\n", $source);
    if ($entry === 'src/Workspace.php') {
        $line = '        return is_file("$this->sdk/preview-server.php");';
        $source = preg_replace_callback('~^        return is_file\("\$this->sdk/preview-server\.php"\)[^\n]*;$~m',
            static fn() => $line, $source, count: $count);
        ensure($count === 1, 'Check Studio preview detection');
        return $source;
    }
    $replacement = <<<'YAML'
          php -r '
            $src = new ZipArchive();
            $dst = new ZipArchive();
            if ($src->open("proto.apk", ZipArchive::RDONLY) !== true ||
                $dst->open("module.zip", ZipArchive::CREATE | ZipArchive::EXCL) !== true) exit(1);
            for ($i = 0; $i < $src->numFiles; ++$i) {
              $name = $src->getNameIndex($i);
              if (str_ends_with($name, "/") || str_starts_with($name, "META-INF/")) continue;
              $prefix = match (true) {
                $name === "AndroidManifest.xml" => "manifest/",
                (bool) preg_match("/^classes[0-9]*\\.dex$/D", $name) => "dex/",
                $name === "resources.pb", (bool) preg_match("~^(lib|res|assets)/~", $name) => "",
                default => "root/",
              };
              $data = $src->getFromIndex($i);
              if ($data === false || !$dst->addFromString($prefix . $name, $data, 0)) exit(1);
            }
            if (!$dst->close()) exit(1);
          '
YAML;
    if (str_contains($source, $replacement) || !str_contains($source, 'convert --output-format proto')) {
        return $source;
    }
    ensure(hash('sha256', $source) === 'd49f19b89ac027e76d1448e1cca3cb8c86cda05f4a26c275ded85bdd61650da8',
        'Check pinned Studio workflow before adapting the Android module');
    $first = strpos($source, "\n", strpos($source, 'convert --output-format proto'));
    $end = strpos($source, "\n          java -jar bundletool.jar build-bundle", $first);
    ensure($first && $end > $first, 'Unexpected Studio Android workflow');
    return str_replace('extensions: sodium', 'extensions: sodium, zip',
        substr($source, 0, $first + 1) . $replacement . substr($source, $end));
}

// The source observer imports this file inside a function, where the CLI's
// $argv is not in scope. Only a direct invocation should edit the export.
if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require __DIR__ . '/cli.php';
    ensure($argc === 2 && !file_exists("$argv[1]/.git") && !is_link($argv[1]), 'Use an exported Studio tree');
    foreach (['src/Workspace.php', 'templates/surface-build.yml'] as $name) {
        $file = "$argv[1]/$name";
        ensure(is_file($file) && !is_link($file), "Missing Studio input: $name");
        file_put_contents($file, studioBuildSource($name, file_get_contents($file)));
    }
}

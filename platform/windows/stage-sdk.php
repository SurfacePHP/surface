<?php

declare(strict_types=1);

// The MSVC and LLVM cross-builds share the same staging rules. Only copy
// runtime DLLs present in the authenticated upstream distribution.
require __DIR__ . '/../../scripts/build.php';

[, $php, $bin, $out] = $argv;
ensure(!file_exists($out) && !is_link($out), "Choose a new Windows SDK directory: $out");
$config = file_get_contents(__DIR__ . '/build-runtime.ps1');
ensure(preg_match('/\$version = \'([0-9.]+)\'/', $config, $version) === 1, 'Missing Windows PHP version');
ensure(preg_match('/\'([a-f0-9]{64})\' "\$work\/runtime"/', $config, $sha) === 1, 'Missing PHP archive hash');
$archive = dirname($php) . "/php-{$version[1]}-nts-Win32-vs17-x64.zip";
ensure(is_file($archive) && hash_file('sha256', $archive) === $sha[1], 'Missing or invalid Windows PHP ZIP; run build-runtime.ps1');
$runtime = new ZipArchive();
ensure($runtime->open($archive, ZipArchive::RDONLY) === true, 'Cannot read Windows PHP ZIP');
$files = ['php.exe' => 'php.exe', 'license.txt' => 'PHP-LICENSE'];
for ($i = 0; $i < $runtime->numFiles; ++$i) {
    $entry = $runtime->getNameIndex($i);
    if (preg_match('/^[\w.-]+\.dll$/iD', $entry)) {
        $files[$entry] = $entry;
    }
}
preg_match_all('/^extension=(\w+)\s*$/m', file_get_contents(__DIR__ . '/php.ini'), $extensions);
ensure(isset($files['php8.dll']) && in_array('pdo_sqlite', $extensions[1], true), 'Missing PHP dependencies');
foreach ($extensions[1] as $extension) {
    $name = "ext/php_$extension.dll";
    $files[$name] = $name;
}
directory(dirname($out));
$stage = temporary(dirname($out), '.windows-sdk-');
try {
    directory("$stage/ext");
    foreach ($files as $entry => $name) {
        $bytes = $runtime->getFromName($entry);
        ensure(is_string($bytes) && $bytes !== '' && $bytes === file_get_contents("$php/$entry"), "Invalid file $entry");
        ensure(file_put_contents("$stage/$name", $bytes) === strlen($bytes), "Cannot stage $name");
    }
    $runtime->close();
    $tools = ['surface' => 'surface-native', 'surface-full' => 'surface-app', 'surface-core' => 'surface-core',
        'surface-pack' => 'surface-pack', 'surface-setup' => 'surface-setup'];
    foreach ($tools as $from => $to) {
        $exe = "$bin/$from.exe";
        ensure(file_get_contents($exe, length: 2) === 'MZ' && copy($exe, "$stage/$to.exe"), "Invalid $exe");
    }
    foreach (['cli', 'plugins', 'watch-project', 'update-sdk', 'mobile', 'studio', 'local-plugins', 'preview-server', 'preview-worker'] as $file) {
        copy(ROOT . "/scripts/$file.php", "$stage/$file.php");
    }
    foreach (['php.ini', 'surface.ps1', 'surface.cmd', 'windows-php.ps1', 'windows-build.php', 'sign.ps1', 'package.ps1'] as $file) {
        copy(__DIR__ . "/$file", "$stage/$file");
    }
    if ($composer = getenv('SURFACE_COMPOSER_PHAR')) {
        ensure(hash_file('sha256', $composer) === '04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec',
            'Expected Composer 2.11.3');
        copy($composer, "$stage/composer.phar");
    }
    copy(ROOT . '/LICENSE', "$stage/LICENSE");
    copy(ROOT . '/NSH-LICENSE', "$stage/NSH-LICENSE");
    copyTree(ROOT . '/templates', "$stage/templates");
    stagePhpSdk(ROOT, "$stage/sdk", false);
    run([PHP_BINARY, ROOT . '/scripts/stage-plugin-tool.php', $stage]);
    file_put_contents("$stage/sdk-version", sdkVersion() . "\n");
    rename($stage, $out);
} finally {
    if (is_dir($stage)) {
        removeTree($stage);
    }
}

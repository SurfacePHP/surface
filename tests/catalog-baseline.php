<?php

declare(strict_types=1);

require __DIR__ . '/support.php';

// Exercise the installed CLI with both catalogs. This tests managed project
// migration; SDK binary upgrade and rollback have their own tests.
umask(0077);
ensure($argc === 3, 'Pass the installed CLI and the matching release directory');
$cli = realpath($argv[1]);
$kit = realpath($argv[2]);
$sdk = dirname($cli);
$work = workspace('catalog-baseline');
$index = readJson("$kit/catalog/catalog.json");
ensure($index->sdk === '1.0.0-rc.4' && count((array) $index->packages) === 54, 'Wrong RC.4 input');
foreach (inTreePlugins() as $slug => $pin) {
    $name = "surfacephp/$slug";
    ensure($index->packages->$name->version === $pin, "Wrong addition: $slug");
    unset($index->packages->$name);
}
$index->sdk = '1.0.0-rc.3';
directory("$work/catalog/packages");
writeJson("$work/catalog/catalog.json", $index);
$digest = hash_file('sha256', "$work/catalog/catalog.json");
ensure($digest === 'eff5ec1cc1456f1380712f25a5fd6768b60a541380d1b35ce5cabe68e7d84113', 'Changed RC.3 catalog');
foreach ($index->packages as $name => $entry) {
    $file = 'catalog/packages/' . basename($name) . "-$entry->version.zip";
    ensure(copy("$kit/$file", "$work/$file") && hash_file('sha256', "$work/$file") === $entry->sha256, $file);
}
$fixture = "$work/cli";
directory("$fixture/templates");
$files = ['surface', 'php.bin', 'composer.phar', 'cli.php', 'local-plugins.php', 'plugins.php', 'templates/app.php'];
foreach ($files as $file) {
    ensure(copy("$sdk/$file", "$fixture/$file"), "Missing CLI file: $file");
}
chmod("$fixture/surface", 0700);
chmod("$fixture/php.bin", 0700);
// The bundled PHP may depend on libraries unavailable on the test host.
ensure(is_dir("$sdk/lib") && symlink("$sdk/lib", "$fixture/lib"), 'Cannot share the SDK runtime libraries');
file_put_contents("$fixture/catalog.sha256", $digest);
file_put_contents("$fixture/sdk-version", $index->sdk);
$template = readJson("$sdk/templates/composer.json");
ensure($template->provide->{'surfacephp/surface'} === '1.0.0-rc.4', 'Unexpected SDK template');
$template->provide->{'surfacephp/surface'} = $index->sdk;
writeJson("$fixture/templates/composer.json", $template);
echo output([PHP_BINARY, __DIR__ . '/catalog-upgrade.php', "$fixture/surface", $work, $cli, $kit]);

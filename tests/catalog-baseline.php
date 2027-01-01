<?php

declare(strict_types=1);

require __DIR__ . '/support.php';

// Exercise the installed CLI with historical catalogs. This tests managed project
// migration; SDK binary upgrade and rollback have their own tests.
umask(0077);
ensure($argc === 3, 'Pass the installed CLI and the matching release directory');
$cli = realpath($argv[1]);
$kit = realpath($argv[2]);
$sdk = dirname($cli);
$root = workspace('catalog-baseline');
$index = readJson("$kit/catalog/catalog.json");
ensure($index->sdk === '1.0.0' && count((array) $index->packages) === 85, 'Wrong release input');
foreach ($index->packages as $package) {
    ensure($package->version === '1.0.0', 'Expected a stable package');
}
$portable = require __DIR__ . '/../packages/portable.php';
foreach (inTreePlugins() as $slug => $pin) {
    $name = "surfacephp/$slug";
    ensure($index->packages->$name->version === $pin, "Wrong addition: $slug");
}
$fixture = "$root/cli";
directory("$fixture/templates");
$files = ['surface', 'php.bin', 'composer.phar', 'cli.php', 'local-plugins.php', 'plugins.php', 'templates/app.php'];
foreach ($files as $file) {
    ensure(copy("$sdk/$file", "$fixture/$file"), "Missing CLI file: $file");
}
chmod("$fixture/surface", 0700);
chmod("$fixture/php.bin", 0700);
// The bundled PHP may depend on libraries unavailable on the test host.
ensure(is_dir("$sdk/lib") && symlink("$sdk/lib", "$fixture/lib"), 'Cannot share the SDK runtime libraries');
$template = readJson("$sdk/templates/composer.json");
ensure($template->provide->{'surfacephp/surface'} === '1.0.0', 'Unexpected SDK template');
$history = getenv('RUNNER_TEMP') . '/baseline';
$index = readJson("$history/catalog/catalog.json");
$baselines = [
    '1.0.0-rc.7' => '62f81f1c37ce347ebc5d8cf93dbe6062ce469048be50e2fe31b7492e2ddbc2e6',
    '1.0.0-rc.6' => 'e356f6522c1ac3e4d6cb8d5d2e85a5ef7145b5da1af886cd0dc1ab4e807251fa',
    '1.0.0-rc.5' => 'f61cac1ba27bd2d162ff7f7d28ab3a0ffba0878e9a335fc1e7cc4659c78c3aaf',
    '1.0.0-rc.4' => 'fb664be1bad25b9b2e061c74e079974075e50e70b8522bf8a81fb067d593143d',
    '1.0.0-rc.3' => 'eff5ec1cc1456f1380712f25a5fd6768b60a541380d1b35ce5cabe68e7d84113',
];
foreach ($baselines as $version => $digest) {
    $work = "$root/$version";
    if ($version === '1.0.0-rc.4') {
        foreach ($portable as $slug => $_) {
            unset($index->packages->{"surfacephp/$slug"});
        }
    } elseif ($version === '1.0.0-rc.3') {
        foreach (inTreePlugins() as $slug => $_) {
            unset($index->packages->{"surfacephp/$slug"});
        }
    }
    $index->sdk = $version;
    directory("$work/catalog/packages");
    writeJson("$work/catalog/catalog.json", $index);
    ensure(hash_file('sha256', "$work/catalog/catalog.json") === $digest, "Changed $version catalog");
    foreach ($index->packages as $name => $entry) {
        $file = 'catalog/packages/' . basename($name) . "-$entry->version.zip";
        ensure(copy("$history/$file", "$work/$file") && hash_file('sha256', "$work/$file") === $entry->sha256, $file);
    }
    file_put_contents("$fixture/catalog.sha256", $digest);
    file_put_contents("$fixture/sdk-version", $version);
    $template->provide->{'surfacephp/surface'} = $version;
    writeJson("$fixture/templates/composer.json", $template);
    echo output([PHP_BINARY, __DIR__ . '/catalog-upgrade.php', "$fixture/surface", $work, $cli, $kit]);
}

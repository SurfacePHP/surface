<?php

declare(strict_types=1);

$root = realpath(getenv('SURFACE_SOURCE_ROOT') ?: dirname(__DIR__, 2));
require "$root/scripts/package-catalog.php";

function verifyGoPackages(string $file, array $pins, string $root): void
{
    $data = readJson($file);
    ensure(empty($data->{'packages-dev'}) && count($data->packages) === count($pins), "Unexpected package count in $file");
    foreach ($data->packages as $package) {
        $name = $package->name;
        ensure(isset($pins[$name]) && $package->version === $pins[$name], "Unexpected package in $file: $name");
        unset($pins[$name]);
        $slug = explode('/', $name)[1];
        $folder = "$root/plugins/$slug";
        ensure($package->dist->type === 'path' && $package->dist->url === "../../plugins/$slug"
            && empty($package->source) && $package->{'transport-options'}->symlink === false
            && !is_link($folder) && !is_link("$folder/composer.json"), "Expected local mirror: $name");
        $source = readJson("$folder/composer.json");
        foreach (['name', 'type', 'autoload', 'require', 'extra', 'conflict', 'replace', 'provide'] as $key) {
            ensure(($package->$key ?? null) == ($source->$key ?? null), "Stale Go metadata: $name $key");
        }
    }
}

$args = options(['composer-phar']);
$output = $args[0] ?? '';
ensure($output !== '' && !is_link($output) && !file_exists($output), 'Choose a new build directory');
$versions = readJson("$root/scripts/component-versions.json");
$manifest = readJson(__DIR__ . '/composer.json');
$pins = [];
foreach ($versions->plugins as $slug => $pin) {
    if ($slug !== 'admob') {
        $pins["surfacephp/$slug"] = $pin;
    }
}
$repository = (object) [
    'type' => 'path', 'url' => '../../plugins/*',
    'options' => (object) ['symlink' => false, 'reference' => 'config', 'versions' => (object) $pins],
];
ensure(count($pins) === 33 && $manifest->provide->{'surfacephp/surface'} === $versions->sdk
    && (array) $manifest->require == ['php' => '^8.4.1'] + $pins
    && $manifest->repositories == [$repository, (object) ['packagist.org' => false]]
    && $manifest->repositories[0]->options->symlink === false && $manifest->repositories[1]->{'packagist.org'} === false,
    'Check SDK version, path repository and stock Go packages');
verifyGoPackages(__DIR__ . '/composer.lock', $pins, $root);
directory(dirname($output));
$work = temporary(realpath(dirname($output)), '.go-');
$project = "$work/apps/surface-go";
try {
    directory($project);
    foreach (['app.php', 'Servers.php', 'composer.json', 'composer.lock'] as $name) {
        ensure(!is_link(__DIR__ . "/$name"), "Invalid Go source: $name");
        copy(__DIR__ . "/$name", "$project/$name");
    }
    foreach (['android', 'ios'] as $platform) {
        $icons = __DIR__ . "/branding/$platform";
        ensure(realpath($icons) === $icons, "Invalid branding: $platform");
        foreach (filesIn($icons) as $name => $file) {
            ensure((bool) preg_match('/\.(png|xml)$/D', $name), "Unexpected icon resource: $name");
            $dest = "$project/branding/$platform/$name";
            directory(dirname($dest));
            copy($file, $dest);
        }
    }
    foreach ($pins as $name => $pin) {
        $slug = explode('/', $name)[1];
        $source = "$root/plugins/$slug";
        $package = readJson("$source/composer.json");
        ensure($package->name === $name && !property_exists($package, 'version'), "Invalid plugin: $name");
        foreach (packageSources($source, $package) as $relative => $path) {
            $dest = "$work/plugins/$slug/$relative";
            directory(dirname($dest));
            copy($path, $dest);
            chmod($dest, fileperms($path) & 0777);
        }
    }
    $env = getenv();
    unset($env['COMPOSER'], $env['COMPOSER_VENDOR_DIR'], $env['COMPOSER_BIN_DIR']);
    $env['COMPOSER_DISABLE_NETWORK'] = '1';
    $env['COMPOSER_HOME'] = "$work/composer";
    $env['COMPOSER_ROOT_VERSION'] = $versions->go;
    $composer = isset($args['composer-phar']) ? [PHP_BINARY, realpath($args['composer-phar'])] : composerCommand();
    output([...$composer, 'install', '--no-scripts', '--no-plugins', '--no-interaction', '--no-progress', '--no-cache', '--no-dev'], $project, $env);
    verifyGoPackages("$project/vendor/composer/installed.json", $pins, $work);
    foreach ($pins as $name => $pin) {
        ensure(!is_link("$project/vendor/$name") && is_file("$project/vendor/$name/composer.json"), "Missing package mirror: $name");
    }
    ensure(!is_link($output) && !file_exists($output), 'Build directory already exists');
    rename($project, $output);
    echo "Prepared 33 local packages for Surface Go $versions->go\n";
} finally {
    removeTree($work);
}

<?php

declare(strict_types=1);

require __DIR__ . '/build.php';

define('SKELETON', is_file(__DIR__ . '/sdk-version') ? __DIR__ . '/plugin-skeleton' : ROOT . '/tools/plugin-skeleton');

const DEFAULTS = ['php' => '^8.4', 'surfacephp/surface' => '>=0.1.0 <2.0'];

const IGNORE_RULES = ['/vendor/', '/target/', '/.phpunit.cache/'];

const FEATURE_NAME = '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D';

function names(string $slug): array
{
    ensure(
        strlen($slug) <= 64 && preg_match('/^[a-z][a-z0-9]*(?:-[a-z][a-z0-9]*)*$/D', $slug),
        "Invalid package name: $slug",
    );
    return [str_replace('-', '_', $slug), str_replace('-', '', ucwords($slug, '-'))];
}

function pluginVendor(string $vendor): string
{
    return $vendor === 'surfacephp' ? 'Surface' : names($vendor)[1];
}

function createPlugin(array $args): void
{
    ensure(isset($args[0]), 'Specify a plugin name');
    $slug = $args[0];
    [$plugin, $class] = names($slug);
    $vendor = $args['vendor'] ?? 'surfacephp';
    $namespace = pluginVendor($vendor);
    $java = str_replace('-', '_', $vendor);
    // Check PHP keywords before creating any files.
    token_get_all("<?php namespace $namespace\\$class; final class $class {}", TOKEN_PARSE);
    $feature = $args['feature'] ?? null;
    ensure(isset($args['android']) !== isset($feature), 'Choose --android or --feature');
    ensure(!isset($feature) || preg_match(FEATURE_NAME, $feature), 'Invalid feature name');
    $description = $args['description'] ?? "$class for SurfacePHP";
    $metadata = $feature
        ? ['features' => [$feature]]
        : [
            'plugin' => $plugin,
            'desktopPlatforms' => [],
            'android' => [
                'class' => "dev.$java.plugins.$plugin.$class",
                'sources' => 'android',
                'permissions' => [],
            ],
        ];
    $path = ($args['directory'] ?? 'plugins') . "/$slug";
    ensure(is_file(SKELETON . '/LICENSE'), 'Initialize tools/plugin-skeleton first');
    mkdir($path, 0755, true);
    writeJson("$path/composer.json", [
        'name' => "$vendor/$slug",
        'description' => $description,
        'type' => 'library',
        'license' => 'MIT',
        'require' => DEFAULTS,
        'autoload' => ['psr-4' => ["$namespace\\$class\\" => 'src/']],
        'extra' => ['surfacephp' => $metadata],
    ]);
    file_put_contents("$path/.gitignore", implode("\n", IGNORE_RULES) . "\n");
    copy(SKELETON . '/LICENSE', "$path/LICENSE");
    $title = ucwords(str_replace('-', ' ', $slug));
    $fields = [
        '@TITLE@' => $title,
        '@SIZE@' => min(90, intdiv(1260, strlen($title))),
        '@DESCRIPTION@' => htmlspecialchars($description),
        '@CLASS@' => $class,
        '@PLUGIN@' => $plugin,
        '@VENDOR@' => $vendor,
        '@NAMESPACE@' => $namespace,
        '@JAVA_VENDOR@' => $java,
        '@SLUG@' => $slug,
        '@SETUP@' => $feature ? "Rebuild your app with the `$feature` feature." : 'Rebuild your Android app.',
        '@INTRO@' => $feature ? 'In your component tree:' : 'From a button handler:',
        '@EXAMPLE@' => $feature ? "\$view = {$class}::view('example');" : "\$request = {$class}::ping();",
    ];
    $templates = [
        'banner.svg' => 'docs/banner.svg',
        'README.md' => 'README.md',
        $feature ? 'feature.php' : 'android.php' => "src/$class.php",
    ];
    if (!$feature) {
        $templates['android.java'] = "android/$class.java";
    }
    foreach ($templates as $template => $dest) {
        directory(dirname("$path/$dest"));
        file_put_contents("$path/$dest", strtr(file_get_contents(SKELETON . "/templates/$template.tpl"), $fields));
    }
    echo "$path\n";
}

function validatePlugin(string $path, object $data, string $vendor): void
{
    $slug = basename($path);
    [$plugin, $class] = names($slug);
    $namespace = pluginVendor($vendor);
    // Preserve the package's capitalization of acronyms in PSR-4 paths.
    foreach ($data->autoload->{'psr-4'} ?? [] as $prefix => $directory) {
        if (strcasecmp($prefix, "$namespace\\$class\\") === 0) {
            $class = substr($prefix, strlen($namespace) + 1, -1);
            break;
        }
    }
    ensure(
        $data->name === "$vendor/$slug"
        && $data->license === 'MIT'
        && $data->type === 'library'
        && is_object($data->require),
        "Invalid library: $path",
    );
    foreach (['LICENSE', 'README.md', "src/$class.php"] as $file) {
        ensure(is_file("$path/$file"), "Missing $path/$file");
    }
    ensure($data->autoload->{'psr-4'}->{"$namespace\\$class\\"} === 'src/', "Incorrect namespace: $path");
    $meta = $data->extra->surfacephp;
    $features = $meta->features ?? [];
    ensure(
        is_array($features) && array_all($features, fn($name) => is_string($name) && preg_match(FEATURE_NAME, $name)),
        "Invalid features: $path",
    );
    ensure(
        property_exists($meta, 'phpOnly')
            ? (array) $meta === ['phpOnly' => true]
            : (isset($meta->plugin) ? $meta->plugin === $plugin : $features && !isset($meta->android)),
        "Invalid plugin id or features: $path",
    );
    if (isset($meta->android)) {
        $folder = realpath($path . '/' . $meta->android->sources);
        $name = basename(str_replace('.', '/', $meta->android->class)) . '.java';
        ensure(
            $folder
            && str_starts_with($folder . DIRECTORY_SEPARATOR, realpath($path) . DIRECTORY_SEPARATOR)
            && array_any(iterator_to_array(filesIn($folder)), fn($file) => basename($file) === $name),
            "Missing Android entry class: $path",
        );
    }
    $phar = __DIR__ . '/composer.phar';
    $composer = is_file($phar) ? [PHP_BINARY, $phar] : composerCommand();
    output([...$composer, 'validate', '--no-check-publish', '--no-interaction', '--no-plugins', '--quiet'], $path);
    foreach (filesIn("$path/src") as $source) {
        if (str_ends_with($source, '.php')) {
            output([PHP_BINARY, '-l', $source]);
        }
    }
}

$command = $argv[1];
array_splice($argv, 1, 1);
if ($command === 'new') {
    createPlugin(options(['feature', 'directory', 'description', 'vendor'], ['android']));
    exit();
}
ensure(in_array($command, ['check', 'adopt', 'sync'], true), 'Expected new, check, adopt or sync');
$paths = [];
$write = false;
$sdk = null;
$vendor = 'surfacephp';
for ($i = 1; $i < count($argv); ++$i) {
    $arg = $argv[$i];
    if ($arg === '--write' && $command !== 'check') {
        $write = true;
    } elseif (($arg === '--sdk' || str_starts_with($arg, '--sdk=')) && $command === 'sync') {
        $sdk = $arg === '--sdk' ? $argv[++$i] : substr($arg, 6);
    } elseif ($arg === '--vendor' || str_starts_with($arg, '--vendor=')) {
        $vendor = $arg === '--vendor' ? ($argv[++$i] ?? '') : substr($arg, 9);
        pluginVendor($vendor);
    } else {
        ensure(!str_starts_with($arg, '-'), "Unexpected option $arg");
        $paths[] = $arg;
    }
}
if (!$paths && $command === 'check') {
    $paths = glob('plugins/*', GLOB_ONLYDIR);
}
ensure($paths && ($command !== 'sync' || $sdk), 'Specify packages and, for sync, --sdk');
$changes = [];
foreach ($paths as $path) {
    $manifest = "$path/composer.json";
    $ignore = "$path/.gitignore";
    ensure(!is_link($path) && !is_link($manifest) && !is_link($ignore), "Refusing symlink: $path");
    $data = readJson($manifest);
    validatePlugin($path, $data, $vendor);
    $current = is_file($ignore) ? file_get_contents($ignore) : '';
    $missing = array_diff(IGNORE_RULES, preg_split('/\R/', $current));
    if ($missing) {
        $changes[$ignore] =
            $current . ($current && !str_ends_with($current, "\n") ? "\n" : '') . implode("\n", $missing) . "\n";
    }
    foreach (DEFAULTS as $key => $value) {
        if (in_array($data->require->$key ?? null, [null, '*'], true)) {
            $data->require->$key = $value;
            $changes[$manifest] = $data;
        }
    }
    ensure(!$changes || $command === 'adopt', "$path: missing skeleton defaults; run adopt first");
    if ($command === 'sync' && ($old = $data->require->{'surfacephp/surface'}) !== $sdk) {
        echo "$path: $old -> $sdk\n";
        if ($write) {
            run([
                'composer',
                'require',
                '--no-update',
                '--no-plugins',
                '--no-scripts',
                '--no-interaction',
                "surfacephp/surface:$sdk",
            ], $path);
        }
    }
}
foreach ($changes as $file => $data) {
    echo "$file\n";
    if ($write) {
        is_string($data) ? file_put_contents($file, $data) : writeJson($file, $data);
    }
}
if ($command === 'check') {
    echo count($paths) . " packages passed\n";
} elseif ($command === 'adopt') {
    echo count($changes) . ' files ' . ($write ? 'updated' : 'would change') . "\n";
}

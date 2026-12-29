<?php

declare(strict_types=1);

require_once __DIR__ . '/build.php';
require_once __DIR__ . '/source-policy.php';

// Composer path mirrors and distribution ZIPs must use exactly the same inputs.
function packageSources(string $root, object $manifest): array
{
    $allowed = ['LICENSE', 'README.md', 'CHANGELOG.md', 'Cargo.lock', 'Cargo.toml', 'AndroidManifest.xml', 'composer.json'];
    foreach ($manifest->extra->surfacephp->android->libraries ?? [] as $name) {
        if (preg_match('/^[\w.-]+\.(?:aar|jar|dex)$/D', $name) && !str_ends_with($name, '-config.aar')) {
            $allowed[] = $name;
        }
    }
    $dirs = ['android', 'bin', 'branding', 'docs', 'ios', 'macos', 'native', 'res', 'src', 'tests'];
    $skip = ['.git', '.surface', 'target', 'vendor', 'node_modules', '__pycache__', '.phpunit.cache'];
    $pending = [''];
    $files = [];
    while ($pending) {
        $prefix = array_pop($pending);
        foreach (new FilesystemIterator("$root/$prefix") as $entry) {
            $name = $entry->getFilename();
            if ($prefix === '' && !in_array($name, $entry->isDir() ? $dirs : $allowed, true)) {
                continue;
            }
            if ($entry->isDir() && in_array($name, $skip, true)) {
                continue;
            }
            $relative = $prefix . $name;
            ensure(!$entry->isLink() && !strpbrk($name, "\\:")
                && !preg_match('/^(\.env|auth\.json$|google-services\.json$|googleservice-info\.plist$|id_(rsa|ed25519)$)|\.(jks|key|p8|pem|pfx|p12|keystore|mobileprovision|py[icw]?)$/iD', $name),
                "Unexpected package entry: $relative");
            if ($entry->isDir()) {
                $pending[] = "$relative/";
            } else {
                ensure($entry->isFile(), "Not a regular file: $relative");
                $files[$relative] = $entry->getPathname();
            }
        }
    }
    ensure(isset($files['composer.json'], $files['LICENSE'], $files['README.md']), "Incomplete package: $root");
    ksort($files, SORT_STRING);
    return $files;
}

function catalogJson(mixed $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}

function catalogPackage(string $out, string $slug, string $source, string $version, ?string $cache): array
{
    ensure(preg_match('/^[a-z][a-z0-9-]+$/D', $slug)
        && preg_match('/^\d+\.\d+\.\d+(?:-(?:beta|rc)\.[1-9]\d*)?$/D', $version)
        && !is_link($source) && !is_link("$source/composer.json"), "Invalid package: $slug");
    $manifest = readJson("$source/composer.json");
    ensure($manifest->name === "surfacephp/$slug" && !property_exists($manifest, 'version')
        && $manifest->type === 'library', "Unexpected manifest: $slug");
    $manifest->version = $version;
    $archive = "$out/packages/$slug-$version.zip";
    $files = packageSources($source, $manifest);
    $zip = new ZipArchive();
    ensure($zip->open($archive, ZipArchive::CREATE | ZipArchive::EXCL) === true, "Cannot create $archive");
    foreach ($files as $name => $path) {
        $bytes = $name === 'composer.json' ? catalogJson($manifest) : file_get_contents($path);
        $mode = fileperms($path) & 0111 ? 0100755 : 0100644;
        ensure($zip->addFromString($name, $bytes)
            && $zip->setCompressionName($name, ZipArchive::CM_DEFLATE, 9)
            && $zip->setMtimeName($name, mktime(0, 0, 0, 1, 1, 2000))
            && $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, $mode << 16), "Cannot add $name");
    }
    ensure($zip->close(), "Cannot finish $archive");
    checkSourceZip($archive);
    $native = [];
    $plugin = $manifest->extra->surfacephp->plugin ?? null;
    if ($cache !== null && $plugin !== null) {
        ensure($plugin === str_replace('-', '_', $slug), "Wrong native plugin: $slug");
        foreach (['linux', 'windows/x64', 'macos/arm64', 'macos/x86_64', 'android/x86_64', 'android/arm64-v8a'] as $platform) {
            $file = match (explode('/', $platform)[0]) {
                'windows' => "surface_plugin_$plugin.dll",
                'macos' => "libsurface_plugin_$plugin.dylib",
                default => "libsurface_plugin_$plugin.so",
            };
            $key = "$platform/$file";
            $path = "$cache/$key";
            if (is_file($path)) {
                ensure(!is_link($path) && str_starts_with(realpath($path), realpath($cache) . DIRECTORY_SEPARATOR), "Invalid library: $key");
                directory("$out/native/$platform");
                copy($path, "$out/native/$key");
                $native[$key] = hash_file('sha256', "$out/native/$key");
            }
        }
    }
    return ['version' => $version, 'sha256' => hash_file('sha256', $archive), 'native' => (object) $native];
}

function buildCatalog(array $args): void
{
    $target = $args[0] ?? '';
    ensure($target !== '' && !is_link($target) && !file_exists($target), 'Choose a new catalog directory');
    ensure(!isset($args['additional'], $args['dev-client']) && (!isset($args['cache']) || isset($args['additional'])),
        'Keep additional packages and libraries separate');
    $versions = readJson(__DIR__ . '/component-versions.json');
    $sources = [];
    $group = $args['group'] ?? 'all';
    ensure(in_array($group, ['all', 'mirrors', 'embedded'], true)
        && ($group === 'all' || !isset($args['additional']))
        && ($group !== 'embedded' || !isset($args['dev-client'])), 'Invalid catalog group');
    if (isset($args['additional'])) {
        foreach (readJson($args['additional']) as $path => $version) {
            $slug = basename($path);
            ensure(!isset($versions->plugins->$slug) && $slug !== 'dev-client' && !isset($sources[$slug]), "Duplicate package: $slug");
            $sources[$slug] = [$path, $version];
        }
    } else {
        foreach ($versions->plugins as $slug => $version) {
            $sources[$slug] = [ROOT . '/' . publicPluginPath($slug), $version];
        }
        preg_match_all('/^\s*path = plugins\/([a-z0-9-]+)\r?$/m', file_get_contents(ROOT . '/.gitmodules'), $matches);
        $embedded = inTreePlugins();
        $mirrors = array_diff_key($sources, $embedded);
        ensure(!array_diff_assoc($embedded, (array) $versions->plugins)
            && count($mirrors) === count($matches[1]) && !array_diff(array_keys($mirrors), $matches[1]),
            'Plugin pins differ from submodules or in-tree packages');
        if ($group === 'mirrors') {
            $sources = $mirrors;
        } elseif ($group === 'embedded') {
            $sources = array_intersect_key($sources, $embedded);
        }
        if (isset($args['dev-client'])) {
            $sources['dev-client'] = [$args['dev-client'], $versions->{'dev-client'}];
        }
    }
    ensure($sources !== [], 'Empty catalog');
    ksort($sources, SORT_STRING);
    directory(dirname($target));
    $work = temporary(dirname($target), '.catalog-');
    try {
        directory("$work/catalog/packages");
        $items = [];
        foreach ($sources as $slug => [$path, $version]) {
            $items["surfacephp/$slug"] = catalogPackage("$work/catalog", $slug, $path, $version, $args['cache'] ?? null);
        }
        $json = catalogJson(['schema' => 1, 'sdk' => $versions->sdk, 'packages' => $items]);
        file_put_contents("$work/catalog/catalog.json", $json);
        ensure(!is_link($target) && !file_exists($target), 'Destination occupied');
        rename("$work/catalog", $target);
        echo count($items), ' packages; ', hash('sha256', $json), " $target\n";
    } finally {
        removeTree($work);
    }
}

if (realpath($argv[0]) === __FILE__) {
    buildCatalog(options(['additional', 'dev-client', 'cache', 'group']));
}

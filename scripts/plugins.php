<?php

declare(strict_types=1);

require_once __DIR__ . '/cli.php';

const FEATURES = [
    'clipboard',
    'files',
    'haptics',
    'notifications',
    'network',
    'camera',
    'location',
    'photos',
    'push',
    'share',
    'speech',
    'editor',
    'rich-editor',
    'charts',
    'terminal',
    'highlight',
    'math',
    'emoji-picker',
];

function installedPackages(string $project, bool $productionOnly = false): array
{
    $file = "$project/vendor/composer/installed.json";
    if (!$project || !is_file($file)) {
        return [];
    }
    $metadata = readJson($file);
    ensure(is_array($metadata->packages ?? null), "Expected Composer 2 installed.json: $file");
    if ($productionOnly) {
        $dev = $metadata->{'dev-package-names'} ?? [];
        ensure(is_array($dev), "Invalid Composer dev-package-names: $file");
        return array_values(array_filter($metadata->packages, static fn($pkg) => !in_array($pkg->name ?? '', $dev, true)));
    }
    return $metadata->packages;
}

// Composer runs on the host. Check known unsupported production requirements
// separately. Both mobile profiles now include ZIP, OpenSSL, zlib and Filter.
function checkMobileExtensions(string $project, string $platform): void
{
    if ($project === '') {
        return;
    }
    $missing = [];
    $check = static function (object $package, string $name) use (&$missing): void {
        foreach (['ext-pcntl', 'ext-imagick'] as $extension) {
            if (isset($package->require->$extension)) {
                $missing[] = "$name requires $extension";
            }
        }
    };
    if (is_file("$project/composer.json")) {
        $check(readJson("$project/composer.json"), 'Project');
    }
    foreach (installedPackages($project, productionOnly: true) as $package) {
        $check($package, $package->name ?? 'Dependency');
    }
    ensure(!$missing, "Unavailable in the stock $platform native PHP runtime: " . implode('; ', $missing));
}

function nativeFeatures(string $project): array
{
    $packages = installedPackages($project);
    $manifest = "$project/composer.json";
    if ($project && is_file($manifest)) {
        $root = readJson($manifest);
        ensure(is_object($root), "Expected Composer object: $manifest");
        ensure(
            !property_exists($root, 'require') || is_object($root->require),
            "Invalid Composer requirements: $manifest",
        );
        if (!is_file("$project/vendor/composer/installed.json")) {
            foreach ($root->require ?? [] as $name => $_) {
                ensure(
                    !str_starts_with($name, 'surfacephp/') || $name === 'surfacephp/surface',
                    'Missing installed packages; run composer install',
                );
            }
        }
        $packages[] = $root;
    }
    $selected = [];
    foreach ($packages as $package) {
        ensure(is_object($package), 'Invalid Composer package');
        $name = $package->name ?? '';
        $extra = (array) ($package->extra ?? []);
        $metadata = array_key_exists('surfacephp', $extra) ? $extra['surfacephp'] : new stdClass();
        ensure(is_object($metadata), "Invalid SurfacePHP metadata for $name");
        // A standalone plugin supplies its own implementation.
        if (!property_exists($metadata, 'plugin') && str_starts_with($name, 'surfacephp/')) {
            $feature = substr($name, strlen('surfacephp/'));
            if (in_array($feature, FEATURES, true)) {
                $selected[$feature] = true;
            }
        }
        $requested = property_exists($metadata, 'features') ? $metadata->features : [];
        ensure(
            is_array($requested) && array_all($requested, fn($f) => in_array($f, FEATURES, true)),
            "Invalid native features for $name",
        );
        foreach ($requested as $feature) {
            $selected[$feature] = true;
        }
    }
    ksort($selected);
    return array_keys($selected);
}

// Only the plugin's own explicitly named build variables may enter a bundle.
function pluginSettings(string $id, mixed $settings): array
{
    ensure(is_object($settings), "Expected a settings object for '$id'");
    $values = [];
    foreach ($settings as $key => $value) {
        ensure(preg_match('/^[A-Za-z][A-Za-z0-9_.-]*$/D', $key) === 1, "Invalid setting name for '$id'");
        if (is_object($value)) {
            $env = $value->env ?? '';
            $prefix = 'SURFACE_' . strtoupper($id) . '_';
            ensure(
                is_string($env) && str_starts_with($env, $prefix) && preg_match('/^[A-Z0-9_]+$/D', $env),
                "Invalid environment variable for '$id'",
            );
            $pattern = $value->pattern ?? '.+';
            ensure(is_string($pattern) && !str_contains($pattern, '#'), "Invalid pattern for $env");
            $value = getenv($env);
            ensure(
                is_string($value) && $value !== '' && preg_match("#^(?:$pattern)$#D", $value),
                "Missing or invalid $env for plugin '$id'",
            );
        }
        ensure(is_string($value) || is_bool($value) || is_int($value), "Invalid value for $key");
        $values[$key] = $value;
    }
    return $values;
}

function androidPlugin(string $project, object $package, string $id, mixed $android): array
{
    ensure(is_object($android), "Invalid Android metadata for plugin '$id'");
    $class = $android->class ?? null;
    ensure(
        is_string($class) && preg_match('/^(?:[A-Za-z_$][\w$]*\.)+[A-Za-z_$][\w$]*$/D', $class),
        "Invalid Android class for plugin '$id'",
    );
    $name = $package->name ?? null;
    ensure(
        is_string($name) && preg_match('~^[a-z0-9]+(?:[_.-][a-z0-9]+)*/[a-z0-9]+(?:[_.-][a-z0-9]+)*$~D', $name),
        "Invalid Composer package name for plugin '$id'",
    );
    $vendor = realpath("$project/vendor");
    $install = $package->{'install-path'} ?? "../$name";
    ensure(is_string($install) && !preg_match('~^[/\\\\]|:~', $install), "Invalid install path for plugin '$id'");
    $base = realpath("$vendor/composer/$install");
    ensure(
        $base && str_starts_with($base, $vendor . DIRECTORY_SEPARATOR),
        "Plugin '$id' must be installed inside vendor",
    );
    $relative = $android->sources ?? null;
    ensure(
        is_string($relative)
        && $relative !== ''
        && !str_starts_with($relative, '/')
        && !strpbrk($relative, '\\:')
        && !in_array('..', explode('/', $relative), true),
        "Invalid Android sources path for plugin '$id'",
    );
    $sources = realpath("$base/$relative");
    ensure(
        $sources && is_dir($sources) && ($sources === $base || str_starts_with($sources, $base . DIRECTORY_SEPARATOR)),
        "Missing or unsafe Android sources for plugin '$id'",
    );
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
        $sources,
        FilesystemIterator::SKIP_DOTS,
    )) as $file) {
        if ($file->getExtension() === 'java') {
            ensure(!$file->isLink() && $file->isFile(), "Missing or unsafe Java files for plugin '$id'");
            $files[] = $file->getPathname();
        }
    }
    ensure($files !== [], "Missing or unsafe Java files for plugin '$id'");
    sort($files);
    $android = (array) $android + ['permissions' => [], 'features' => [], 'libraries' => []];
    $permissions = $android['permissions'];
    ensure(
        is_array($permissions)
        && array_all(
            $permissions,
            fn($p) => is_string($p) && preg_match('/^android\.permission\.[A-Z][A-Z0-9_]*$/D', $p),
        ),
        "Invalid Android permissions for plugin '$id'",
    );
    $libraries = $android['libraries'];
    ensure(is_array($libraries) && array_is_list($libraries), "Invalid libraries for '$id'");
    $generated = $android['generatedLibraries'] ?? [];
    ensure(
        is_array($generated) && array_is_list($generated) && array_all(
            $generated,
            static fn($path) => is_string($path) && in_array($path, $libraries, true)
                && preg_match('/^[\w-]+\.aar$/D', $path),
        ),
        "Invalid generated libraries for '$id'",
    );
    foreach ($libraries as $index => $path) {
        if ($path === 'zxing-core') {
            continue;
        }
        ensure(
            is_string($path)
            && preg_match('~^(?:[\w.-]+/)*[\w.-]+\.(jar|aar|dex)$~D', $path)
            && !in_array('..', explode('/', $path), true),
            "Invalid Android library for '$id'",
        );
        $parent = $base;
        if (in_array($path, $generated, true) && is_file("$project/.surface/local/state.json")) {
            // Keep app-specific inputs outside the Composer tree. A config
            // generated for a different application ID must never be reused.
            $appId = getenv('SURFACE_ANDROID_APP_ID');
            ensure(
                is_string($appId) && preg_match('/^[a-zA-Z][a-zA-Z0-9_]*(?:\.[a-zA-Z][a-zA-Z0-9_]*)+$/D', $appId),
                "Set SURFACE_ANDROID_APP_ID before configuring '$id'",
            );
            $parent = realpath($project);
            foreach (['.surface', 'android', $appId, $id] as $segment) {
                $parent .= DIRECTORY_SEPARATOR . $segment;
                ensure(!is_link($parent), "Invalid generated library directory for '$id'");
            }
        }
        $file = realpath("$parent/$path");
        ensure(
            $file && is_file($file) && !is_link("$parent/$path") && str_starts_with($file, $parent . DIRECTORY_SEPARATOR),
            "Missing or unsafe Android library '$path' for '$id'",
        );
        $libraries[$index] = $file;
    }
    $maven = $android['maven'] ?? [];
    ensure(
        is_array($maven)
        && array_is_list($maven)
        && array_all(
            $maven,
            fn($entry) => (
                is_string($entry)
                && preg_match('/^[\w.-]+:[\w.-]+:\d[\w.-]*$/D', $entry)
                && !str_contains($entry, '..')
                && !str_ends_with(strtoupper($entry), '-SNAPSHOT')
            ),
        ),
        "Expected pinned Maven coordinates for '$id'",
    );
    $metadata = $android['metadata'] ?? new stdClass();
    $features = [];
    ensure(is_array($android['features']), "Invalid Android features for plugin '$id'");
    foreach ($android['features'] as $entry) {
        $feature = is_string($entry) ? $entry : $entry->name ?? null;
        $required = is_object($entry) && property_exists($entry, 'required') ? $entry->required : false;
        ensure(
            is_string($feature)
            && preg_match('/^android\.(hardware|software)\.[a-zA-Z0-9_.]+$/D', $feature)
            && is_bool($required),
            "Invalid Android feature for plugin '$id'",
        );
        $features[$feature] = $required;
    }
    $appLinkHost = null;
    if (array_key_exists('appLinks', $android)) {
        ensure(is_bool($android['appLinks']), "Invalid App Links declaration for '$id'");
        $name = 'SURFACE_' . strtoupper($id) . '_HOST';
        if ($android['appLinks'] && ($host = getenv($name)) !== false) {
            ensure(validDomainName($host), "Invalid $name for plugin '$id'");
            $appLinkHost = $host;
        }
    }
    return compact('class', 'sources', 'files', 'permissions', 'libraries', 'features', 'maven', 'metadata', 'appLinkHost');
}

function validDomainName(string $host): bool
{
    return strlen($host) <= 253 && str_contains($host, '.') && !str_ends_with($host, '.')
        && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
        && preg_match('/\.[a-z][a-z0-9-]*$/D', $host) && strtolower($host) === $host;
}

function androidSettings(array $plugins): array
{
    $metadata = $maven = [];
    foreach ($plugins as $id => $plugin) {
        foreach (pluginSettings($id, $plugin['metadata']) as $name => $value) {
            ensure(!isset($metadata[$name]) || $metadata[$name] === $value, "Conflicting Android metadata: $name");
            $metadata[$name] = $value;
        }
        foreach ($plugin['maven'] as $entry) {
            $module = substr($entry, 0, strrpos($entry, ':'));
            ensure(!isset($maven[$module]) || $maven[$module] === $entry, "Conflicting versions for $module");
            $maven[$module] = $entry;
        }
    }
    return [$metadata, $maven];
}

function nativePackages(string $project): array
{
    $plugins = [];
    foreach (installedPackages($project) as $package) {
        $meta = $package->extra->surfacephp ?? null;
        if (!is_object($meta) || !property_exists($meta, 'plugin')) {
            continue;
        }
        $id = $meta->plugin;
        ensure(is_string($id) && preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $id), 'Invalid SurfacePHP plugin id');
        ensure(!property_exists($meta, 'abi') || $meta->abi === 1, "Unsupported native plugin ABI for '$id'");
        ensure(!array_key_exists($id, $plugins), "Duplicate SurfacePHP plugin id: $id");
        $plugins[$id] = [$package, $meta];
    }
    ksort($plugins);
    return $plugins;
}

function discover(string $project): array
{
    $plugins = [];
    foreach (nativePackages($project) as $id => [$package, $meta]) {
        $plugins[$id] = property_exists($meta, 'android')
            ? androidPlugin($project, $package, $id, $meta->android)
            : null;
    }
    return $plugins;
}

/** v0.1.0 and the bundled launcher have no icon assets. */
function devClientBranding(string $project): ?string
{
    foreach (installedPackages($project) as $package) {
        if (($package->name ?? null) !== 'surfacephp/dev-client') {
            continue;
        }
        $vendor = realpath("$project/vendor");
        $dir = realpath("$project/vendor/surfacephp/dev-client/branding");
        if (!$dir) {
            return null;
        }
        ensure(
            $vendor && str_starts_with($dir, $vendor . DIRECTORY_SEPARATOR),
            'Invalid Dev Client branding directory',
        );
        return $dir;
    }
    return null;
}

function stageDevIcons(string $branding, string $destination, array $files): void
{
    foreach ($files as $file) {
        $source = realpath("$branding/$file");
        ensure(
            $source && str_starts_with($source, $branding . DIRECTORY_SEPARATOR) && is_file($source),
            "Missing or invalid Dev Client icon: $file",
        );
        directory(dirname("$destination/$file"));
        ensure(copy($source, "$destination/$file"), "Cannot stage Dev Client icon: $file");
    }
}

/** Stage only the pairing launcher. The developer's PHP project runs on the host. */
function stageDevClient(string $project, string $app, string $label): void
{
    ensure(
        $project !== '' && is_file("$project/app.php") && !is_file("$project/surface.web.json"),
        'Dev Client requires a native app.php project',
    );
    ensure(
        getenv('SURFACE_ANDROID_UNSIGNED') !== '1' && getenv('SURFACE_APPLE_RELEASE') !== '1',
        'A Dev Client cannot be packaged for release',
    );
    ensure(is_file("$app/src/DevClient.php"), 'Update the SDK to build a Dev Client');
    $plugins = [];
    foreach (installedPackages($project) as $package) {
        if (($package->name ?? null) === 'surfacephp/dev-client') {
            $vendor = realpath("$project/vendor");
            $source = realpath("$project/vendor/surfacephp/dev-client/src/DevClient.php");
            ensure(
                $vendor && $source && is_file($source) && str_starts_with($source, $vendor . DIRECTORY_SEPARATOR),
                'Install surfacephp/dev-client inside vendor to use the custom launcher',
            );
            ensure(copy($source, "$app/src/DevClient.php"), 'Could not stage the Dev Client launcher');
            continue;
        }
        $id = $package->extra->surfacephp->plugin ?? null;
        if ($id === null) {
            continue;
        }
        ensure(is_string($id) && preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $id), 'Invalid Dev Client plugin ID');
        $plugins[$id] = null;
    }
    $manifest = is_file("$project/composer.json") ? readJson("$project/composer.json") : new stdClass();
    $custom = $manifest->extra->surfacephp->devClient ?? new stdClass();
    ensure(is_object($custom), 'Expected an object at extra.surfacephp.devClient');
    foreach ($custom as $id => $operations) {
        ensure(array_key_exists($id, $plugins), "Dev Client plugin '$id' is not installed");
        ensure(
            is_array($operations)
            && array_is_list($operations)
            && array_all(
                $operations,
                static fn($op) => (
                    is_string($op)
                    && $op !== 'poll'
                    && preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,127}$/D', $op)
                ),
            ),
            "Invalid Dev Client operations for '$id'",
        );
        $plugins[$id] = $operations;
    }
    ksort($plugins);
    $arguments = var_export($label, true) . ', ' . var_export($plugins, true);
    directory("$app/app");
    file_put_contents(
        "$app/app/dev.php",
        "<?php\nrequire getenv('SURFACE_AUTOLOAD');\n" . "\\Surface\\DevClient::run($arguments);\n",
    );
    echo 'Dev Client: ' . (implode(', ', array_keys($plugins)) ?: 'no native plugins') . PHP_EOL;
    if (!array_key_exists('qr_scanner', $plugins)) {
        echo "Manual pairing enabled. Install surfacephp/qr-scanner for QR pairing.\n";
    }
}

function selectedLibrary(string $platform, string $name): ?string
{
    $index = __DIR__ . '/plugin-assets.json';
    if (!is_file($index)) {
        return null;
    }
    $key = "$platform/$name";
    $hash = readJson($index)->$key ?? null;
    if ($hash === null) {
        return null;
    }
    ensure(is_string($hash) && preg_match('/^[a-f0-9]{64}$/D', $hash), "Invalid checksum for $key");
    $base = getenv('SURFACE_PLUGIN_DOWNLOAD_CACHE');
    if (!$base) {
        $home = getenv('LOCALAPPDATA') ?: getenv('XDG_CACHE_HOME')
        ?: (getenv('HOME') ? getenv('HOME') . '/.cache' : '');
        ensure($home !== '', 'Set SURFACE_PLUGIN_DOWNLOAD_CACHE to a writable directory');
        $base = "$home/surfacephp/plugins";
    }
    $cache = "$base/$hash";
    $file = "$cache/$name";
    if (is_file($file)) {
        ensure(!is_link($file) && hash_file('sha256', $file) === $hash, "Corrupt cached plugin: $file");
        return $file;
    }
    $version = trim(file_get_contents(__DIR__ . '/sdk-version'));
    ensure(preg_match('/^\d+\.\d+\.\d+(?:-[a-z0-9.]+)?$/D', $version) === 1, 'Invalid SDK version');
    $asset = str_replace('/', '-', $key);
    $local = getenv('SURFACE_PLUGIN_ASSETS') ?: localReleaseDirectory();
    $url = $local
        ? localFileUrl("$local/$asset")
        : "https://github.com/SurfacePHP/surface/releases/download/v$version/$asset";
    directory($cache);
    $temp = temporary($cache, '.download-');
    try {
        $stream = fopen("$temp/binary", 'xb');
        try {
            download($url, $stream, 134217728);
        } finally {
            fclose($stream);
        }
        ensure(hash_file('sha256', "$temp/binary") === $hash, "Checksum mismatch for $asset");
        if (!is_file($file)) {
            rename("$temp/binary", $file);
        }
        ensure(!is_link($file) && hash_file('sha256', $file) === $hash, "Invalid cached plugin: $file");
        return $file;
    } finally {
        removeTree($temp);
    }
}

function desktopBuildNumber(string $build): int
{
    ensure(
        (bool) preg_match('/^[1-9][0-9]*$/D', $build) && (string) (int) $build === $build,
        'SURFACE_APP_BUILD must be a positive integer',
    );
    return (int) $build;
}

/** Store only public build properties, outside the project's own files. */
function stageDesktopInfo(string $dir, string $id, string $name, string $version, bool $release): void
{
    $number = getenv('SURFACE_APP_BUILD');
    $build = $number === false ? 1 : desktopBuildNumber($number);
    $development = !$release;
    $info = compact('id', 'name', 'version', 'build', 'development');
    foreach ([$id, $name, $version] as $text) {
        ensure(trim($text) !== '' && !preg_match('/[\x00-\x1f]/', $text), 'Invalid desktop app metadata');
    }
    ensure(strlen(json_encode($info, JSON_THROW_ON_ERROR)) <= 16384, 'Desktop app metadata too large');
    writeJson("$dir/app-info.json", $info);
}

/** Keep per-app settings out of the SDK's shared native libraries. */
function stageUpdateSettings(string $destination): void
{
    $build = getenv('SURFACE_APP_BUILD');
    $url = getenv('SURFACE_UPDATE_URL');
    $settings = [];
    if ($build !== false) {
        $settings['build'] = (string) desktopBuildNumber($build);
    }
    if ($url !== false) {
        $parts = parse_url($url);
        ensure(
            strlen($url) <= 2048 && !str_contains($url, '\\') && filter_var($url, FILTER_VALIDATE_URL)
            && ($parts['scheme'] ?? null) === 'https' && !empty($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass']),
            'SURFACE_UPDATE_URL must be an HTTPS page without credentials',
        );
        $settings['url'] = $url;
    }
    if ($settings) {
        writeJson("$destination/force-update.json", $settings);
    }
}

/** Only declared, public connection details can be embedded in a desktop app. */
function stageDesktopSettings(string $id, mixed $fields, string $destination): void
{
    $names = ['origin' => 'ORIGIN', 'rpId' => 'RP_ID', 'ca' => 'CA_FILE'];
    ensure(
        is_array($fields) && array_is_list($fields)
        && array_all($fields, static fn($field) => is_string($field) && isset($names[$field]))
        && count($fields) === count(array_unique($fields)),
        "Invalid desktop settings for '$id'",
    );
    $settings = [];
    foreach ($fields as $field) {
        $name = 'SURFACE_' . strtoupper($id) . '_' . $names[$field];
        $value = getenv($name);
        if ($value === false) {
            continue;
        }
        $message = "Invalid $name for plugin '$id'";
        if ($field === 'ca') {
            // Never copy an arbitrary file, private key or trailing PEM object.
            ensure(
                (str_starts_with($value, '/') || preg_match('~^[A-Za-z]:[/\\\\]~', $value))
                && !is_link($value) && is_file($value) && filesize($value) <= 65536
                && function_exists('openssl_x509_read'),
                $message,
            );
            $pem = file_get_contents($value, length: 65537);
            ensure(
                is_string($pem) && strlen($pem) <= 65536
                && preg_match('~\A-----BEGIN CERTIFICATE-----\r?\n[A-Za-z0-9+/=\r\n]+-----END CERTIFICATE-----\s*\z~', $pem)
                && ($cert = @openssl_x509_read($pem)) && openssl_x509_export($cert, $public)
                && trim(str_replace("\r\n", "\n", $pem)) === trim($public)
                && str_contains(openssl_x509_parse($cert)['extensions']['basicConstraints'] ?? '', 'CA:TRUE'),
                $message,
            );
            $settings[$field] = $public;
            continue;
        }
        if ($field === 'rpId') {
            ensure(validDomainName($value), $message);
            $settings[$field] = $value;
            continue;
        }
        ensure(
            preg_match('~\Ahttps://([A-Za-z0-9.-]{1,253})(?::([1-9][0-9]{0,4}))?/?\z~', $value, $parts)
            && (int) ($parts[2] ?? 443) <= 65535
            && !str_ends_with($parts[1], '.')
            && filter_var($parts[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && (!preg_match('/(?:^|\.)(?:[0-9]+|0x[0-9a-f]+)$/iD', $parts[1])
                || filter_var($parts[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)),
            $message,
        );
        $settings[$field] = rtrim($value, '/');
    }
    if ($settings) {
        writeJson("$destination/$id.settings.json", $settings);
    }
}

function stagePlugins(
    string $project,
    string $platform,
    string $destination,
    string $fallback,
    ?string $settingsDirectory = null,
): void {
    ensure(
        in_array(
            $platform,
            ['linux', 'android/arm64-v8a', 'android/x86_64', 'macos/arm64', 'macos/x86_64', 'windows/x64'],
            true,
        ),
        "Unsupported plugin platform: $platform",
    );
    directory($destination);
    $settingsDirectory ??= $destination;
    if ($settingsDirectory !== $destination) {
        directory($settingsDirectory);
    }
    $override = getenv('SURFACE_PLUGIN_CACHE');
    $caches = $override ? [$override] : ["$project/.surface/plugins", "$project/.surface/local/native", $fallback];
    $unavailable = [];
    $os = explode('/', $platform)[0];
    foreach (nativePackages($project) as $id => [$package, $meta]) {
        if ($os === 'android' && property_exists($meta, 'android')) {
            androidPlugin($project, $package, $id, $meta->android);
            continue;
        }
        if ($os !== 'android') {
            $desktop = $meta->desktopPlatforms ?? ($id === 'nfc' ? [] : ['linux', 'macos', 'windows']);
            ensure(
                is_array($desktop) && array_is_list($desktop)
                && array_all($desktop, static fn($p) => in_array($p, ['linux', 'macos', 'windows'], true)),
                "Invalid desktop platforms for '$id'",
            );
            if (!in_array($os, $desktop, true)) {
                $unavailable[] = $id;
                continue;
            }
            if ($id === 'force_update' && $package->name === 'surfacephp/force-update') {
                stageUpdateSettings($settingsDirectory);
            }
            if (property_exists($meta, 'desktopSettings')) {
                stageDesktopSettings($id, $meta->desktopSettings, $settingsDirectory);
            }
        }
        $name = match ($os) {
            'windows' => "surface_plugin_$id.dll",
            'macos' => "libsurface_plugin_$id.dylib",
            default => "libsurface_plugin_$id.so",
        };
        foreach ($caches as $cache) {
            $path = "$cache/$platform/$name";
            if (is_file($path)) {
                ensure(
                    dirname(realpath($path)) === realpath(dirname($path)),
                    "Plugin binary is outside its cache directory: $path",
                );
                copy($path, "$destination/$name");
                continue 2;
            }
        }
        if (!$override && ($library = selectedLibrary($platform, $name)) !== null) {
            copy($library, "$destination/$name");
            continue;
        }
        throw new RuntimeException(
            "Missing binary for SurfacePHP plugin '$id' on $platform (set SURFACE_PLUGIN_CACHE or build the plugin)",
        );
    }
    if ($unavailable) {
        fwrite(STDERR, "Plugins unavailable on $platform: " . implode(', ', $unavailable) . "\n");
    }
}

if (realpath($argv[0]) === __FILE__) {
    switch ($argv[1]) {
        case 'features':
            echo implode(',', nativeFeatures($argv[2])) . "\n";
            break;
        case 'all':
            echo implode(',', FEATURES) . "\n";
            break;
        case 'discover':
            echo json_encode((object) discover($argv[2]), JSON_THROW_ON_ERROR);
            break;
        case 'stage':
            stagePlugins(...array_slice($argv, 2));
            break;
        case 'stage-project':
            stageProject($argv[2], $argv[3], ($argv[4] ?? 'native') !== 'native');
            break;
        case 'stage-info':
            ensure($argc === 6 && in_array($argv[5], ['0', '1'], true), 'Expected desktop app metadata');
            stageDesktopInfo($argv[2], rtrim(file_get_contents($argv[2] . '/app-id'), "\r\n"), $argv[3], $argv[4], $argv[5] === '1');
            break;
        default:
            throw new RuntimeException('Expected features, all, discover, stage, stage-info or stage-project');
    }
}

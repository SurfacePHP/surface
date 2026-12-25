<?php

declare(strict_types=1);

require_once __DIR__ . '/plugins.php';

/** Only the explicit additional catalog may supplement the SDK's pinned list. */
function localPackages(): array
{
    $catalogs = [];
    if (is_file(__DIR__ . '/catalog.sha256')) {
        $base = localReleaseDirectory();
        ensure($base !== null, 'Set SURFACE_LOCAL_RELEASE to the directory containing the SDK ZIP and catalog');
        $catalogs["$base/catalog"] = trim(file_get_contents(__DIR__ . '/catalog.sha256'));
    }
    if ($extra = getenv('SURFACE_PLUGIN_CATALOG')) {
        $dir = realpath($extra);
        ensure($dir && is_dir($dir) && !isset($catalogs[$dir]), 'Invalid additional plugin catalog');
        $catalogs[$dir] = getenv('SURFACE_PLUGIN_CATALOG_SHA256') ?: null;
    }
    ensure($catalogs !== [], 'No local catalog. Use Composer or set SURFACE_PLUGIN_CATALOG.');
    $version = trim(file_get_contents(__DIR__ . '/sdk-version'));
    $available = [];
    foreach ($catalogs as $dir => $digest) {
        $file = "$dir/catalog.json";
        ensure(is_file($file), 'Missing catalog.json. Keep the release directory or set SURFACE_LOCAL_RELEASE.');
        $raw = file_get_contents($file);
        ensure($digest === null || hash('sha256', $raw) === $digest, 'Local catalog SHA-256 mismatch');
        $catalog = json_decode($raw, flags: JSON_THROW_ON_ERROR);
        ensure($catalog->schema === 1 && $catalog->sdk === $version, "Expected a catalog for SDK $version");
        foreach ($catalog->packages as $name => $info) {
            ensure(
                !isset($available[$name]) && preg_match('~^surfacephp/[a-z][a-z0-9-]+$~D', $name)
                && preg_match('/^\d+\.\d+\.\d+(?:-(?:beta|rc)\.\d+)?$/D', $info->version)
                && preg_match('/^[a-f0-9]{64}$/D', $info->sha256) && is_object($info->native),
                "Duplicate or invalid local package: $name",
            );
            $available[$name] = [$dir, $info];
        }
    }
    ksort($available);
    return $available;
}

/** A dry run verifies the source in place. Installs verify the actual staged bytes. */
function verifyArtifact(string $from, ?string $to, string $digest): void
{
    ensure(is_file($from) && !is_link($from), 'Missing local package file: ' . basename($from));
    if ($to !== null) {
        directory(dirname($to));
        ensure(copy($from, $to), 'Cannot stage local package file: ' . basename($from));
    }
    ensure(hash_file('sha256', $to ?? $from) === $digest, 'SHA-256 mismatch: ' . basename($from));
}

function managedTree(string $path, bool $artifacts = false): string
{
    $items = [];
    $source = new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS);
    $mode = $artifacts ? RecursiveIteratorIterator::SELF_FIRST : RecursiveIteratorIterator::LEAVES_ONLY;
    foreach (new RecursiveIteratorIterator($source, $mode) as $entry) {
        $name = substr($entry->getPathname(), strlen($path) + 1);
        if ($artifacts && !$entry->isLink()) {
            if ($entry->isDir()) {
                $items[$name] = 'directory';
                continue;
            }
            if ($name === 'state.json' && $entry->isFile()) {
                continue;
            }
        }
        ensure(!$entry->isLink() && $entry->isFile(), "Unsupported local package file: $entry");
        $items[$name] = hash_file('sha256', $entry->getPathname());
    }
    ksort($items);
    return hash('sha256', json_encode($items, JSON_THROW_ON_ERROR));
}

/** Fingerprint the entire set that is about to be replaced, including absences. */
function packageSnapshot(string $project): array
{
    clearstatcache();
    $snapshot = [];
    foreach (['composer.json', 'composer.lock', 'vendor', '.surface/local', '.surface/local/state.json'] as $name) {
        $file = "$project/$name";
        ensure(!is_link($file), "Refusing to replace a symbolic link: $name");
        if (!file_exists($file)) {
            $snapshot[$name] = null;
        } elseif ($name === 'vendor' || $name === '.surface/local') {
            ensure(is_dir($file), "Expected a directory: $name");
            $snapshot[$name] = managedTree($file, $name === '.surface/local');
        } else {
            ensure(is_file($file), "Expected a file: $name");
            $snapshot[$name] = hash_file('sha256', $file);
        }
    }
    return $snapshot;
}

/** Commit only after Composer has installed and verified the complete set. */
function activatePackages(string $project, string $stage, array $before): void
{
    $old = "$stage/backup";
    directory("$old/.surface");
    $moved = [];
    $added = [];
    try {
        ensure(packageSnapshot($project) === $before, 'Project files changed during installation. Retry after saving changes.');
        foreach (['.surface/local', 'vendor', 'composer.lock', 'composer.json'] as $name) {
            if (file_exists("$project/$name")) {
                rename("$project/$name", "$old/$name");
                $moved[] = $name;
            }
            rename("$stage/$name", "$project/$name");
            $added[] = $name;
        }
        ensure(packageSnapshot($old) === $before, 'Project files changed during activation. Restoring the original files.');
    } catch (Throwable $error) {
        foreach (array_reverse($added) as $name) {
            rename("$project/$name", "$stage/$name");
        }
        foreach (array_reverse($moved) as $name) {
            rename("$old/$name", "$project/$name");
        }
        throw $error;
    }
    removeTree($old);
}

function checkLocalPin(string $name, mixed $previous, string $next): void
{
    ensure(
        is_string($previous) && preg_match('/^\d+\.\d+\.\d+(?:-(?:beta|rc)\.\d+)?$/D', $previous),
        "Expected an exact version for $name. Review your Composer settings first.",
    );
    ensure(version_compare($next, $previous, '>='), "Refusing to downgrade $name: $previous -> $next");
}

function installPackages(string $project, ?string $stage, string $action, array $names, array $available): void
{
    $dryRun = $action === 'update' && $names === ['--dry-run'];
    ensure($dryRun === ($stage === null), 'Invalid package staging directory');
    $before = packageSnapshot($project);
    $local = "$project/.surface/local";
    $manifest = readJson("$project/composer.json");
    $managed = is_file("$local/state.json");
    ensure(!file_exists($local) || $managed, 'Another directory already exists at .surface/local');
    ensure($managed || $before['vendor'] === null, 'Existing Composer project: use Composer with the catalog/packages artifact repository.');
    $legacy = false;
    if ($managed) {
        $state = readJson("$local/state.json");
        ensure(
            $before['vendor'] === null || $state->vendor === $before['vendor'],
            'Local vendor files changed; save your changes before reinstalling dependencies.',
        );
        $legacy = !isset($state->composerLock) && !isset($state->artifacts);
        if ($legacy) {
            ensure($action === 'sync', 'Run surface plugin sync to verify and upgrade the local package state first.');
        } else {
            ensure(
                $before['composer.lock'] === null || $state->composerLock === $before['composer.lock'],
                'Local composer.lock changed; save your changes before reinstalling dependencies.',
            );
            ensure(
                $state->artifacts === $before['.surface/local'],
                'Local artifacts changed; save your changes before reinstalling dependencies.',
            );
        }
    }
    $locked = $before['composer.lock'] === null ? null : readJson("$project/composer.lock");
    if ($locked !== null && !$managed) {
        foreach ([...$locked->packages, ...($locked->{'packages-dev'} ?? [])] as $entry) {
            ensure(
                str_starts_with($entry->dist->url ?? '', '.surface/local/packages/'),
                'Unmanaged composer.lock detected. Use Composer with the catalog/packages artifact repository.',
            );
        }
    }
    $repo = [['type' => 'artifact', 'url' => '.surface/local/packages'], ['packagist.org' => false]];
    ensure(
        !isset($manifest->{'require-dev'}) && !isset($manifest->config)
        && (!isset($manifest->repositories) || $manifest->repositories == json_decode(json_encode($repo))),
        'Custom Composer settings detected. Use Composer with the catalog/packages artifact repository.',
    );
    $required = (array) ($manifest->require ?? []);
    $updating = $action === 'update';
    $sdk = trim(file_get_contents(__DIR__ . '/sdk-version'));
    $previousSdk = $manifest->provide->{'surfacephp/surface'} ?? null;
    if ($managed || $previousSdk !== null) {
        checkLocalPin('surfacephp/surface', $previousSdk, $sdk);
    }
    $pinned = array_column($locked->packages ?? [], 'version', 'name');
    if ($updating) {
        ensure($managed && $before['composer.lock'] !== null, 'Update requires a managed project and its composer.lock.');
        $selected = array_filter($required, static fn($key) => str_contains($key, '/'), ARRAY_FILTER_USE_KEY);
        ensure($selected == $pinned, 'Installed package pins differ from composer.json. Review your changes first.');
        if ($sdk !== $previousSdk) {
            echo "surfacephp/surface: $previousSdk -> $sdk\n";
        }
    }
    foreach ($updating ? [] : $names as $name) {
        $name = str_contains($name, '/') ? $name : "surfacephp/$name";
        if ($action === 'remove') {
            ensure(isset($required[$name]) && str_starts_with($name, 'surfacephp/'), "Not installed: $name");
            unset($required[$name]);
        } else {
            ensure(isset($available[$name]), "Unknown local package: $name. Run surface plugin list.");
            if (array_key_exists($name, $required)) {
                checkLocalPin($name, $required[$name], $available[$name][1]->version);
            }
            $required[$name] = $available[$name][1]->version;
        }
    }
    $packages = [];
    if (!$dryRun) {
        directory("$stage/.surface/local/packages");
    }
    foreach ($required as $name => $version) {
        if (!str_contains($name, '/')) {
            continue;
        }
        ensure(isset($available[$name]), "Missing local package: $name. Check SURFACE_PLUGIN_CATALOG.");
        [$dir, $info] = $available[$name];
        if (array_key_exists($name, $pinned)) {
            checkLocalPin($name, $pinned[$name], $info->version);
        }
        if ($updating && $version !== $info->version) {
            echo "$name: $version -> $info->version\n";
            $required[$name] = $version = $info->version;
        }
        ensure($info->version === $version, "Run surface plugin add $name to select $info->version, or plugin update for all pins");
        $packages[$name] = $version;
        $slug = basename($name);
        $path = "packages/$slug-$version.zip";
        verifyArtifact("$dir/$path", $dryRun ? null : "$stage/.surface/local/$path", $info->sha256);
        $id = str_replace('-', '_', $slug);
        foreach ($info->native as $key => $sha) {
            ensure(
                preg_match("~^(linux|windows/x64|macos/(arm64|x86_64)|android/(arm64-v8a|x86_64))/(lib)?surface_plugin_$id\\.(dll|dylib|so)$~D", $key) === 1,
                "Invalid native asset for $name",
            );
            verifyArtifact("$dir/native/$key", $dryRun ? null : "$stage/.surface/local/native/$key", $sha);
        }
    }
    if ($dryRun) {
        ensure(packageSnapshot($project) === $before, 'Project files changed during verification. Retry after saving changes.');
        echo "Verified local artifacts for " . count($packages) . " packages. No changes made.\n";
        return;
    }
    $manifest->repositories = $repo;
    $manifest->provide ??= new stdClass();
    $manifest->provide->{'surfacephp/surface'} = $sdk;
    $manifest->require = (object) $required;
    writeJson("$stage/composer.json", $manifest);
    // Do not inherit a global Composer repository, authentication or install paths.
    foreach (array_keys(getenv()) as $key) {
        if ($key === 'COMPOSER' || str_starts_with($key, 'COMPOSER_')) {
            putenv($key);
        }
    }
    putenv("COMPOSER_HOME=$stage/home");
    putenv('COMPOSER_DISABLE_NETWORK=1');
    putenv('COMPOSER_NO_INTERACTION=1');
    // The staging directory is not a VCS package. Do not let Composer
    // derive the app version from the enclosing checkout.
    putenv('COMPOSER_ROOT_VERSION=dev-main');
    $phar = __DIR__ . '/composer.phar';
    $composer = is_file($phar)
        ? (PHP_OS_FAMILY === 'Windows' ? [PHP_BINARY, $phar] : [PHP_BINARY, '-n', $phar])
        : composerCommand();
    run([...$composer, 'update', '--no-audit', '--no-plugins', '--no-scripts', '--no-progress', '--no-cache'], $stage);
    $installed = array_column(installedPackages($stage), 'version', 'name');
    ensure($installed == $packages, 'Composer installed an unexpected package set');
    $new = packageSnapshot($stage);
    if ($legacy) {
        ensure(
            $new['composer.lock'] === $before['composer.lock'] && $new['.surface/local'] === $before['.surface/local'],
            'Cannot verify the previous package state. Back up composer.lock, vendor and .surface/local before restoring.',
        );
    }
    writeJson("$stage/.surface/local/state.json", [
        'vendor' => $new['vendor'], 'composerLock' => $new['composer.lock'], 'artifacts' => $new['.surface/local'],
    ]);
    activatePackages($project, $stage, $before);
    echo 'Local packages installed: ' . count($packages) . "\n";
}

$arguments = array_slice($argv, 1);
if (($arguments[0] ?? null) === 'plugin') {
    array_shift($arguments);
}
$action = array_shift($arguments) ?? 'list';
if ($action === 'new' || $action === 'check') {
    ensure(is_file(__DIR__ . '/plugin.php'), 'This SDK was built without the plugin skeleton.');
    $argv = [__DIR__ . '/plugin.php', $action, ...$arguments];
    require __DIR__ . '/plugin.php';
    exit();
}
ensure(
    match ($action) {
        'list', 'sync' => !$arguments,
        'update' => !$arguments || $arguments === ['--dry-run'],
        'add', 'remove' => (bool) $arguments,
        default => false,
    },
    'Usage: surface plugin list | sync | update [--dry-run] | add <name>... | remove <name>...',
);
$available = localPackages();
if ($action === 'list') {
    foreach ($available as $name => [, $info]) {
        echo "$name $info->version\n";
    }
    exit();
}
$project = getcwd();
ensure(is_file("$project/composer.json"), 'Run surface plugin from a Surface project with composer.json');
ensure(!is_link("$project/.surface"), 'Expected a local .surface directory');
$lockFile = "$project/.surface/local.lock";
ensure(!is_link($lockFile) && (!file_exists($lockFile) || is_file($lockFile)), 'Invalid local package lock');
$dryRun = $action === 'update' && $arguments === ['--dry-run'];
if (!$dryRun) {
    directory("$project/.surface");
}
if (!$dryRun || is_file($lockFile)) {
    $lock = fopen($lockFile, $dryRun ? 'r' : 'c');
    ensure(flock($lock, ($dryRun ? LOCK_SH : LOCK_EX) | LOCK_NB), 'Another package installation is running');
}
if ($dryRun) {
    installPackages($project, null, $action, $arguments, $available);
    exit();
}
$stage = temporary("$project/.surface", 'install-');
try {
    installPackages($project, $stage, $action, $arguments, $available);
} finally {
    if (!is_dir("$stage/backup")) {
        removeTree($stage);
    }
}

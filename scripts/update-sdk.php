<?php

declare(strict_types=1);

require __DIR__ . '/cli.php';

const MAX_INDEX = 1048576;

const MAX_ARCHIVE = 4294967296;

function version(string $value): string
{
    ensure((bool) preg_match('/^v?\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/D', $value), "Invalid SurfacePHP version: $value");
    return ltrim($value, 'v');
}

function target(): string
{
    $os = match (PHP_OS_FAMILY) {
        'Windows' => 'windows',
        'Linux' => 'linux',
        'Darwin' => 'macos',
        default => throw new RuntimeException('Unsupported platform'),
    };
    $arch = match (strtolower(php_uname('m'))) {
        'amd64', 'x86_64' => 'x64',
        'aarch64', 'arm64' => 'arm64',
        default => throw new RuntimeException('Unsupported architecture'),
    };
    return "$os-$arch";
}

function validateSdk(string $root, ?string $expected = null): string
{
    $launcher = PHP_OS_FAMILY === 'Windows' ? 'surface.cmd' : 'surface';
    $runtime = match (PHP_OS_FAMILY) {
        'Windows' => 'surface-native.exe',
        'Darwin' => 'Surface.app/Contents/MacOS/surface.bin',
        default => 'surface.bin',
    };
    $php = match (PHP_OS_FAMILY) {
        'Windows' => 'php.exe',
        'Darwin' => 'Surface.app/Contents/MacOS/php',
        default => 'php.bin',
    };
    foreach ([$launcher, $runtime, $php, 'cli.php', 'update-sdk.php', 'plugins.php', 'templates/app.php', 'templates/composer.json'] as $file) {
        ensure(is_file("$root/$file") && !is_link("$root/$file"), "Incomplete SDK: $file");
    }
    if (PHP_OS_FAMILY !== 'Windows') {
        foreach ([$launcher, $runtime, $php] as $file) {
            ensure(is_executable("$root/$file"), "SDK file is not executable: $file");
        }
    }
    $file = "$root/sdk-version";
    $version = is_file($file) ? version(trim(file_get_contents($file))) : '0.1.0';
    ensure(
        $expected === null || is_file($file) && $expected === $version,
        "Archive does not contain SDK version $expected",
    );
    return $version;
}

function channel(string $root): string
{
    $base = getenv('SURFACE_RELEASE_INDEX')
    ?: (is_file("$root/release-index-url") ? trim(file_get_contents("$root/release-index-url")) : '');
    ensure($base !== '', 'No release channel configured. Set SURFACE_RELEASE_INDEX to the official release-index URL.');
    if (!str_contains($base, '://')) {
        $base = localFileUrl($base);
    }
    return $base;
}

// A test build keeps the component versions of its compatibility baseline.
// Only the disposable producer can exercise a local ZIP update on that SHA.
function integrationUpdate(string $sha, string $url): void
{
    ensure(
        preg_match('/^[0-9a-f]{40}$/D', $sha) && str_starts_with($url, 'file:///')
        && getenv('GITHUB_ACTIONS') === 'true'
        && getenv('RUNNER_ENVIRONMENT') === 'github-hosted' && getenv('GITHUB_REPOSITORY') === 'SurfacePHP/surface'
        && getenv('GITHUB_REF_NAME') === 'ci/v1-integration' && getenv('GITHUB_SHA') === $sha,
        'Integration builds are for isolated tests only. Use a published SDK for updates.',
    );
}

function integrationMarker(string $root): ?string
{
    $path = "$root/integration-commit";
    ensure(!is_link($path), 'Linked integration marker');
    if (!file_exists($path)) {
        return null;
    }
    ensure(is_file($path) && filesize($path) === 41, 'Invalid integration marker');
    $raw = file_get_contents($path);
    ensure(preg_match('/^[0-9a-f]{40}\n$/D', $raw) === 1, 'Invalid integration marker');
    return trim($raw);
}

function release(string $root, ?string $requested, bool $preview): array
{
    $base = channel($root);
    $installed = integrationMarker($root);
    if ($installed !== null) {
        integrationUpdate($installed, $base);
    }
    $input = tmpfile();
    download($base, $input, MAX_INDEX);
    rewind($input);
    $index = json_decode(stream_get_contents($input), flags: JSON_THROW_ON_ERROR);
    fclose($input);
    ensure($index->schema === 1 && is_array($index->releases), 'Unsupported release index');
    $integration = null;
    if (property_exists($index, 'integration')) {
        ensure(is_string($index->integration), 'Invalid integration index');
        $integration = $index->integration;
        integrationUpdate($integration, $base);
    }
    ensure($installed === null || $installed === $integration, 'Different integration update channel');
    $target = target();
    $seen = [];
    $choices = [];
    foreach ($index->releases as $item) {
        $name = version($item->version);
        ensure(!isset($seen[$name]), "Duplicate release version: $name");
        $seen[$name] = true;
        if (
            isset($item->artifacts->$target)
            && ($requested !== null ? $requested === $name : $preview || !str_contains($name, '-'))
        ) {
            $choices[$name] = $item->artifacts->$target;
        }
    }
    ensure(
        $choices !== [],
        $requested ? "SurfacePHP $requested is unavailable for $target" : "No stable SurfacePHP release for $target",
    );
    uksort($choices, 'version_compare');
    $name = array_key_last($choices);
    $artifact = $choices[$name];
    $url = artifactUrl($base, $artifact->url);
    if ($integration !== null) {
        integrationUpdate($integration, $url);
    }
    return [$base, $name, $url, $artifact->sha256, $integration];
}

function artifactUrl(string $base, string $url): string
{
    if (!parse_url($url, PHP_URL_SCHEME)) {
        $parts = parse_url($base);
        $origin =
            $parts['scheme'] . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $url = match (true) {
            str_starts_with($url, '//') => $parts['scheme'] . ':' . $url,
            str_starts_with($url, '/') => $origin . $url,
            default => $origin . rtrim(dirname($parts['path']), '/') . '/' . $url,
        };
    }
    ensure(
        !str_starts_with($base, 'https://') || str_starts_with($url, 'https://'),
        'Remote release index must reference HTTPS artifacts',
    );
    return $url;
}

function archivePath(string $root, string $name): string
{
    ensure(
        $name !== ''
        && !str_starts_with($name, '/')
        && !strpbrk($name, "\\:\0")
        && !str_contains($name, '//')
        && !array_intersect(['.', '..'], explode('/', $name)),
        "Unsafe archive path: $name",
    );
    return "$root/$name";
}

function writeMember(string $path, int $size, int $mode, $input, int &$total): void
{
    ensure($size >= 0 && ($total += $size) <= MAX_ARCHIVE, 'Extracted SDK exceeds the size limit');
    directory(dirname($path));
    $output = fopen($path, 'xb');
    ensure(stream_copy_to_stream($input, $output, $size) === $size, "Incomplete SDK file: $path");
    fclose($output);
    chmod($path, $mode & 0755 ?: 0644);
}

function extractSdk(string $archive, string $root): string
{
    directory($root);
    $total = 0;
    $isZip = file_get_contents($archive, length: 2) === 'PK';
    if ($isZip && class_exists(ZipArchive::class)) {
        $zip = new ZipArchive();
        ensure($zip->open($archive, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'Invalid ZIP archive');
        ensure($zip->numFiles <= 100000, 'Too many SDK archive entries');
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $entry = $zip->statIndex($i);
            $name = $entry['name'];
            $path = archivePath($root, $name);
            $zip->getExternalAttributesIndex($i, $os, $attributes);
            $mode = $attributes >> 16;
            ensure(
                in_array($mode & 0170000, [0, 0100000, 0040000], true),
                'SDK archive contains links or special files',
            );
            if (str_ends_with($name, '/')) {
                directory($path);
            } else {
                $stream = $zip->getStreamIndex($i);
                writeMember($path, $entry['size'], $mode, $stream, $total);
                fclose($stream);
                ensure(hash_file('crc32b', $path) === sprintf('%08x', $entry['crc']), "Corrupt SDK member: $name");
            }
        }
        $zip->close();
    } else {
        // Read tarballs and the minimal macOS runtime's ZIPs as data, never execute an archive.
        $package = new PharData($archive);
        $entries = new RecursiveIteratorIterator($package, RecursiveIteratorIterator::SELF_FIRST);
        foreach ($entries as $entry) {
            $path = archivePath($root, $entries->getSubPathname());
            ensure(!$entry->isLink(), 'SDK archive contains links');
            if ($entry->isDir()) {
                directory($path);
            } else {
                ensure($entry->isFile(), 'SDK archive contains special files');
                $stream = fopen($entry->getPathname(), 'rb');
                // PharData does not expose Unix permission bits from ZIP's external attributes.
                $mode = $entry->getPerms();
                if (
                    $isZip
                    && (
                        in_array(basename($path), ['surface', 'surface-core.bin'], true)
                        || str_contains($path, '/Surface.app/Contents/MacOS/')
                    )
                ) {
                    $mode = 0755;
                }
                writeMember($path, $entry->getSize(), $mode, $stream, $total);
                fclose($stream);
            }
        }
    }
    $items = array_values(array_diff(scandir($root), ['.', '..']));
    return count($items) === 1 && is_dir("$root/$items[0]") ? "$root/$items[0]" : $root;
}

function moveSdkDirectory(string $from, string $to): void
{
    // A Windows process can briefly hold a file without FILE_SHARE_DELETE.
    // Retry only the individual move, never the entire swap or the download.
    $deadline = hrtime(true) + 8_000_000_000;
    $waiting = false;
    while (true) {
        clearstatcache(true);
        ensure(is_dir($from) && !is_link($from), "Missing SDK directory: $from");
        ensure(!file_exists($to) && !is_link($to), "SDK destination already exists: $to");
        try {
            rename($from, $to);
            clearstatcache(true);
            return;
        } catch (RuntimeException $error) {
            if (PHP_OS_FAMILY !== 'Windows' || hrtime(true) >= $deadline
                || !preg_match('/\(code: (5|32|33)\)/', $error->getMessage())) {
                throw $error;
            }
            if (!$waiting) {
                fwrite(STDERR, "Waiting for Windows to release the SDK directory: $from\n");
                $waiting = true;
            }
            usleep(200000);
        }
    }
}

function replaceSdk(string $root, string $replacement, string $backup, string $work): void
{
    try {
        if (file_exists($backup)) {
            validateSdk($backup);
            moveSdkDirectory($backup, "$work/older");
        }
        moveSdkDirectory($root, $backup);
        try {
            moveSdkDirectory($replacement, $root);
        } catch (Throwable $error) {
            moveSdkDirectory($backup, $root);
            throw $error;
        }
    } catch (Throwable $error) {
        if (is_dir("$work/older") && !file_exists($backup)) {
            moveSdkDirectory("$work/older", $backup);
        }
        throw $error;
    }
}

$args = options(['sdk'], ['check', 'rollback']);
$root = realpath($args['sdk']);
ensure($root !== false && !isset($args['check'], $args['rollback']), 'Invalid SDK or conflicting update options');
$installed = validateSdk($root);
$rollback = isset($args['rollback']);
if (!$rollback) {
    [$base, $name, $url, $digest, $integration] = release(
        $root,
        isset($args[0]) ? version($args[0]) : null,
        str_contains($installed, '-'),
    );
    echo "Installed: $installed; available: $name\n";
    if (isset($args['check']) || $installed === $name || !isset($args[0]) && version_compare($name, $installed, '<')) {
        exit();
    }
} else {
    ensure(!isset($args[0]), '--rollback does not accept a version');
}
$parent = dirname($root);
chdir($parent);
$prefix = $parent . '/.' . basename($root);
$backup = "$prefix.previous";
$lock = "$prefix.update-lock";
ensure(@mkdir($lock, 0700), 'Another SDK update is in progress');
try {
    $guard = fopen("$prefix.studio-lock", 'c');
    ensure(flock($guard, LOCK_EX | LOCK_NB), 'Stop Surface Studio before updating');
    ensure(validateSdk($root) === $installed, 'SDK changed during update. Retry.');
    ensure(!is_link($backup), 'Previous SDK path is a symbolic link');
    $work = temporary($parent, '.surface-update-');
    if ($rollback) {
        ensure(is_dir($backup), 'No previous SDK version is available');
        $restored = validateSdk($backup);
        if (($commit = integrationMarker($root)) !== null) {
            integrationUpdate($commit, localFileUrl($root));
        }
        if (($commit = integrationMarker($backup)) !== null) {
            integrationUpdate($commit, localFileUrl($backup));
        }
        moveSdkDirectory($backup, "$work/restore");
        try {
            replaceSdk($root, "$work/restore", $backup, $work);
        } catch (Throwable $error) {
            moveSdkDirectory("$work/restore", $backup);
            throw $error;
        }
        echo "SurfacePHP $installed -> $restored\n";
    } else {
        ensure((bool) preg_match('/^[0-9a-f]{64}$/iD', $digest), 'Release artifact has no valid SHA-256 checksum');
        $archive = "$work/sdk.archive";
        $output = fopen($archive, 'xb');
        try {
            download($url, $output, MAX_ARCHIVE);
        } finally {
            fclose($output);
        }
        ensure(hash_file('sha256', $archive) === strtolower($digest), 'SDK archive SHA-256 mismatch');
        $replacement = extractSdk($archive, "$work/extracted");
        validateSdk($replacement, $name);
        ensure(integrationMarker($replacement) === $integration, 'SDK and index channels differ');
        if (is_dir("$replacement/studio")) {
            ensure(trim(file_get_contents("$replacement/studio/studio-version")) === $name, 'Studio version mismatch');
            foreach ([
                'start.php',
                'mcp.php',
                'public/index.php',
                'vendor/autoload.php',
                'public/build/app.js',
                'public/build/app.css',
                'templates/surface-build.yml',
            ] as $file) {
                ensure(is_file("$replacement/studio/$file"), "Incomplete Studio: missing $file");
            }
        } elseif (is_dir("$root/studio")) {
            throw new RuntimeException(
                'Replacement SDK is missing Studio. Use --rollback to restore the previous SDK.',
            );
        }
        file_put_contents("$replacement/release-index-url", "$base\n");
        replaceSdk($root, $replacement, $backup, $work);
        echo "Updated SurfacePHP to $name. Use surface update --rollback to restore $installed.\n";
    }
} finally {
    rmdir($lock);
    // Preserve the only remaining copy if recovery itself failed.
    if (isset($work) && !is_dir("$work/restore") && (!is_dir("$work/older") || is_dir($root) && is_dir($backup))) {
        removeTree($work);
    }
}

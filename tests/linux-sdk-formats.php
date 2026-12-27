<?php

declare(strict_types=1);

require_once __DIR__ . '/process.php';
require_once ROOT . '/scripts/rc-archive.php';

const LINUX_SDK_FORMATS = ['deb', 'rpm', 'pkg.tar.zst', 'AppImage', 'flatpak'];

function extractSdk(string $kind, string $source, string $work, string $version, Closure $run): string
{
    $dir = "$work/Unpacked SDK";
    mkdir($dir, 0700);
    $prefix = "$dir/usr";
    switch ($kind) {
        case 'deb':
            ensure($run(['dpkg-deb', '-f', $source, 'Version'])
            === str_replace('-', '~', $version) . '-1', 'Incorrect DEB version');
            $run(['dpkg-deb', '-x', $source, $dir]);
            break;
        case 'flatpak':
            $ref = 'app/dev.surfacephp.Studio/x86_64/' . (str_contains($version, '-') ? 'beta' : 'stable');
            $repo = "$work/repo";
            $run(['ostree', 'init', "--repo=$repo", '--mode=archive-z2']);
            $run(['flatpak', 'build-import-bundle', $repo, $source]);
            $run(['ostree', 'checkout', '-U', "--repo=$repo", $ref, "$work/export"]);
            $prefix = "$work/export/files";
            $metadata = file_get_contents("$work/export/metadata");
            ensure(
                str_contains($metadata, 'org.gnome.Platform/x86_64/51') && str_contains($metadata, 'command=surface'),
                'Flatpak metadata',
            );
            break;
        case 'AppImage':
            $offset = $run([$source, '--appimage-offset']);
            ensure(ctype_digit($offset), 'Unexpected AppImage offset');
            $run(['unsquashfs', '-d', "$work/squashfs-root", '-processors', '1', '-offset', $offset, $source]);
            $prefix = "$work/squashfs-root/usr";
            ensure(
                file_get_contents("$work/squashfs-root/.DirIcon", false, null, 0, 8) === "\x89PNG\r\n\x1a\n",
                'Expected a PNG',
            );
            ensure($run([$source, '--version']) === "SurfacePHP $version", 'AppImage default launcher');
            break;
        case 'rpm':
        case 'pkg.tar.zst':
            $run(['bsdtar', '-xf', $source, '-C', $dir]);
            if ($kind === 'rpm') {
                $value = $run(['rpm', '--dbpath', "$work/tmpdb", '-qp', '--queryformat', '%{VERSION}', $source]);
                ensure($value === str_replace('-', '~', $version), "RPM version: $value");
            } else {
                $expected = str_replace(['-beta.', '-rc.'], ['beta', 'rc'], $version);
                ensure(
                    in_array("pkgver = $expected-1", file("$dir/.PKGINFO", FILE_IGNORE_NEW_LINES), true),
                    'Arch version',
                );
            }
            break;
        default:
            throw new RuntimeException('Unsupported Linux format');
    }
    return $prefix;
}

function testLinuxSdk(string $kind, string $source, string $work, string $version, string $sha, RcStream $budget): array
{
    $home = "$work/Home";
    mkdir($home, 0700);
    $env =
        [
            'PATH' => getenv('PATH'),
            'HOME' => $home,
            'TMPDIR' => $work,
            'LANG' => 'C.UTF-8',
            'COMPOSER_DISABLE_NETWORK' => '1',
            'XDG_CACHE_HOME' => "$home/.cache",
            'APPIMAGE_EXTRACT_AND_RUN' => '1',
        ] + array_intersect_key(getenv(), array_flip(['LD_LIBRARY_PATH', 'RPM_CONFIGDIR']));
    $run = static function (array $cmd, ?string $cwd = null, bool $failure = false) use ($work, $env): string {
        [$code, $out, $err] = testProcess($cmd, 150, $cwd ?? $work, $env, false);
        ensure($failure ? $code > 0 : $code === 0, "$cmd[0] exited $code: " . substr($out . $err, -750));
        return trim($out . $err);
    };
    $prefix = extractSdk($kind, $source, $work, $version, $run);
    $cli = "$prefix/bin/surface";
    $payload = "$prefix/share/surfacephp";
    ensure($budget->digest("$payload/surface-sdk-linux-x64.zip") === $sha, 'Embedded SDK changed');
    ensure((fileperms($cli) & 5) === 5, 'Launcher unusable for a regular user');
    $tree = new RecursiveDirectoryIterator($payload, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($tree, RecursiveIteratorIterator::SELF_FIRST) as $file) {
        $bits = $file->isDir() ? 5 : 4;
        ensure(($file->getPerms() & $bits) === $bits, "Unreadable packaged file: $file");
    }
    ensure($run([$cli, '--version']) === "SurfacePHP $version", 'SDK version');
    ensure(
        str_contains($run([$cli, 'upgrade', '--check']), 'managed by your Linux package'),
        'Missing update guidance',
    );
    $run([$cli, 'update'], failure: true);
    $expected = array_map(fn($entry) => $entry->version, (array) readJson("$payload/catalog/catalog.json")->packages);
    $actual = [];
    foreach (preg_split('/\R/', $run([$cli, 'plugin', 'list'])) as $line) {
        $parts = preg_split('/\s+/', trim($line));
        ensure(count($parts) === 2 && !isset($actual[$parts[0]]), 'Invalid package listing');
        $actual[$parts[0]] = $parts[1];
    }
    ksort($actual);
    ksort($expected);
    ensure($actual === $expected, 'Catalog mismatch');
    $project = "$work/Проба SDK";
    $run([$cli, 'new', $project]);
    $run([$cli, 'plugin', 'add', 'device'], $project);
    file_put_contents("$project/app.php", <<<'PHP'
        <?php
        require getenv('SURFACE_AUTOLOAD');
        require __DIR__.'/vendor/autoload.php';
        $info = Surface\Device\Device::info();
        Surface\App::run(new Surface\Text('test', 'Result: '.$info['platform']));
        PHP);
    ensure(str_contains($run([$cli, 'check', $project]), 'Result: linux'), 'Device did not execute');
    $mode = 'extracted launcher on host';
    if ($kind === 'AppImage') {
        ensure(
            str_contains($run([$source, 'check', $project]), 'Result: linux'),
            'Portable launcher did not execute Device',
        );
        $mode .= ' and AppImage extract-and-run';
    }
    return [
        'level' => 'runtime',
        'mode' => $mode,
        'packages' => count($expected),
        'launcher' => hash_file('sha256', $cli),
        'sdkSha256' => $sha,
    ];
}

umask(0022);
[$script, $packages, $release, $report] = $argv;
ensure(is_dir($packages) && !is_link($report) && !file_exists($report), 'Expected packages and a fresh report');
$packages = realpath($packages);
$formats = [];
for ($i = 4; $i < count($argv); ++$i) {
    ensure($argv[$i] === '--format' && in_array($argv[$i + 1], LINUX_SDK_FORMATS, true), 'Invalid Linux format');
    $formats[] = $argv[++$i];
}
$marker = preg_split('/\s+/', trim(file_get_contents("$release/install-linux-x64.txt")));
ensure(count($marker) === 2 && preg_match('/^[a-f0-9]{64}$/D', $marker[1]), 'Invalid installer metadata');
[$version, $sha] = $marker;
$sums = [];
foreach (file("$packages/SHA256SUMS", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    ensure(
        preg_match('~^([a-f0-9]{64})\s+(?:\./)?(.+)$~D', $line, $match) && !isset($sums[$match[2]]),
        'Invalid checksum list',
    );
    $sums[$match[2]] = $match[1];
}
$data = ['host' => php_uname(), 'version' => $version, 'command' => $argv, 'cases' => []];
$budget = new RcStream();
$stream = fopen($report, 'xb');
foreach (array_unique($formats ?: LINUX_SDK_FORMATS) as $kind) {
    $work = temporary(sys_get_temp_dir(), 'surface-formats-');
    try {
        $sources = glob("$packages/*.$kind");
        ensure(count($sources) === 1 && !is_link($sources[0]), "Expected one $kind package");
        $source = $sources[0];
        $digest = $budget->digest($source);
        ensure($digest === $sums[basename($source)], 'Package SHA-256 mismatch');
        $case =
            ['status' => 'PASS', 'sha256' => $digest] + testLinuxSdk($kind, $source, $work, $version, $sha, $budget);
    } catch (Throwable $error) {
        $case = ['status' => 'FAIL', 'error' => $error->getMessage()];
    } finally {
        removeTree($work);
    }
    echo "$kind ", json_encode($case, JSON_THROW_ON_ERROR), "\n";
    $data['cases'][$kind] = $case;
    $json = testReportJson($data);
    rewind($stream);
    ensure(
        ftruncate($stream, 0) && fwrite($stream, $json) === strlen($json) && fflush($stream),
        'Incomplete format report',
    );
}
fclose($stream);
exit((int) in_array('FAIL', array_column($data['cases'], 'status'), true));

<?php

declare(strict_types=1);

require_once ROOT . '/scripts/studio-build.php';
require_once ROOT . '/scripts/studio-catalog.php';

// Only accept a single pair of output lines from the job which uploaded
// this exact catalog. A partial retry may have reused an earlier producer.
function matchSourceRestore(string $log, array $result): void
{
    preg_match_all('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d+Z Rebuilt source (manifest|checksums): ([^\r\n]*)\r?$/m',
        $log, $matches);
    ensure($matches[1] === ['manifest', 'checksums'] && rcHash($result['manifest']) && rcHash($result['checksums'])
        && $matches[2] === [$result['manifest'], $result['checksums']], 'Different source restoration by catalog producer');
}

// Assemble only regular files from the two pinned public Git trees. The
// observer, release binaries and its other inputs stay outside the source set.
function collectTree(string $repo, string $sha, string $target, RcStream $budget): array
{
    $raw = output(['git', '--no-replace-objects', 'ls-tree', '-rz', $sha], $repo);
    $files = [];
    foreach (explode("\0", rtrim($raw, "\0")) as $row) {
        [$metadata, $name] = explode("\t", $row, 2);
        ensure(preg_match('/^100(644|755) blob ([0-9a-f]{40})$/D', $metadata, $m) === 1, "Unexpected mode: $name");
        checkSourceName(sourcePath($name));
        $path = "$repo/$name";
        ensure(is_file($path) && !is_link($path), "Missing source: $name");
        $data = file_get_contents($path);
        $budget->pace(strlen($data));
        ensure(sha1('blob ' . strlen($data) . "\0" . $data) === $m[2], "Changed Git input: $name");
        directory(dirname("$target/$name"));
        ensure(file_put_contents("$target/$name", $data) === strlen($data)
            && chmod("$target/$name", octdec($m[1])), "Cannot stage $name");
        $files[$name] = octdec($m[1]);
    }
    return $files;
}

function componentArchive(string $path, string $base, array $paths, RcStream $budget): array
{
    $stream = gzopen($path, 'wb9');
    $hashes = [];
    ksort($paths, SORT_STRING);
    try {
        foreach ($paths as $name => $mode) {
            $file = "$base/$name";
            ensure(strlen($name) <= 100 && is_file($file) && !is_link($file)
                && (fileperms($file) & 0777) === $mode, "Unexpected archive input: $name");
            $data = file_get_contents($file);
            $budget->pace(strlen($data));
            if (preg_match('/\.(zip|aar|jar|apk|aab|ipa|msix)$/iD', $name)) {
                checkSourceZip($file, pace: $budget->pace(...));
            } elseif ($name !== 'AGENTS.md') {
                checkSourceText($name, $data);
            }
            $hashes[$name] = hash('sha256', $data);
            $header = pack('a100a8a8a8a12a12a8a1a100a6a2', $name, sprintf('%07o', $mode),
                '0000000', '0000000', sprintf('%011o', strlen($data)), sprintf('%011o', 946684800),
                '        ', '0', '', 'ustar', '00');
            $header = str_pad($header, 512, "\0");
            $sum = sprintf("%06o\0 ", array_sum(unpack('C*', $header)));
            $record = substr_replace($header, $sum, 148, 8) . $data . str_repeat("\0", (512 - strlen($data) % 512) % 512);
            ensure(gzwrite($stream, $record) === strlen($record), "Incomplete archive member: $name");
        }
        ensure(gzwrite($stream, str_repeat("\0", 1024)) === 1024, 'Missing archive trailer');
    } finally {
        gzclose($stream);
    }
    return $hashes;
}

function restoreProof(object $source, string $root, string $data, string $catalogHash, string $studioPath = ROOT . '/../studio'): array
{
    $studio = realpath($studioPath);
    $base = trim(file_get_contents(ROOT . '/scripts/studio-revision'));
    ensure($studio !== false && $base === '2bd736a4592c1457e436dca802fcd4f9425cc446'
        && trim(output(['git', 'rev-parse', 'HEAD'], $studio)) === $base
        && trim(output(['git', 'rev-parse', 'HEAD^{tree}'], $studio)) === 'a2fe9266035a05e74e5e6bc00ac22eafddb58888',
        'Different Studio tree');
    $rate = new RcStream();
    $stage = "$root/export";
    $dest = "$root/verified/public";
    directory($dest);
    $files = collectTree(ROOT, $source->sha, $stage, $rate);
    $app = "$stage/apps/studio";
    $ui = collectTree($studio, $base, $app, $rate);
    $count = count($files);
    ensure($count >= 1743 && count($ui) === 45 && !array_filter(array_keys($files),
        fn($key) => str_starts_with($key, 'apps/studio/')), 'Different Git inventories');
    $env = ['PATH' => getenv('PATH'), 'LANG' => 'C.UTF-8', 'TZ' => 'UTC', 'HOME' => $root,
        'GIT_CEILING_DIRECTORIES' => $root, 'CARGO_NET_OFFLINE' => 'true', 'COMPOSER_DISABLE_NETWORK' => '1',
        'CARGO_HOME' => getenv('CARGO_HOME') ?: getenv('HOME') . '/.cargo',
        'RUSTUP_HOME' => getenv('RUSTUP_HOME') ?: getenv('HOME') . '/.rustup'];
    output(['git', '-c', 'core.autocrlf=false', 'apply', ROOT . '/scripts/studio-formats.patch'], $app, $env);
    foreach ($ui as $key => $mode) {
        $file = "$app/$key";
        // git apply recreates edited files under the runner's 0077 umask.
        // Preserve the pinned executable bit and put back the Git read modes.
        clearstatcache(true, $file);
        ensure(is_file($file) && !is_link($file) && (fileperms($file) & 0100) === ($mode & 0100)
            && chmod($file, $mode), "Changed Studio file type or executable bit: $key");
        if ($key === 'src/Release.php') {
            file_put_contents($file, studioCatalogWorker(file_get_contents($file)));
        } elseif (in_array($key, ['src/Workspace.php', 'templates/surface-build.yml'], true)) {
            file_put_contents($file, studioBuildSource($key, file_get_contents($file)));
        }
        $files["apps/studio/$key"] = $mode;
    }
    $pins = readJson(ROOT . '/scripts/component-versions.json');
    $versions = ['.' => $pins->sdk, 'apps/studio' => $pins->studio, 'apps/surface-go' => $pins->go,
        'tools/plugin-skeleton' => $pins->{'plugin-skeleton'}, 'tools/local-dev-client' => $pins->{'dev-client'}];
    $packages = ['tools/local-dev-client' => 'surfacephp/dev-client'];
    foreach ($pins->plugins as $slug => $version) {
        $versions[publicPluginPath($slug)] = $version;
        $packages[publicPluginPath($slug)] = "surfacephp/$slug";
    }
    $catalog = (array) readJson("$data/catalog/catalog.json")->packages;
    $groups = array_fill_keys(array_keys($versions), []);
    foreach ($files as $name => $mode) {
        $prefix = implode('/', array_slice(explode('/', $name), 0, 2));
        $group = isset($groups[$prefix]) ? $prefix : '.';
        $groups[$group][$group === '.' ? $name : substr($name, strlen($group) + 1)] = $mode;
    }
    foreach ($groups as $dir => $paths) {
        ensure($paths !== [], "Empty component: $dir");
        $archive = ($dir === '.' ? 'surface' : str_replace('/', '-', $dir)) . '.tar.gz';
        $part = ['archive' => $archive, 'directory' => $dir, 'version' => $versions[$dir],
            'base' => $dir === 'apps/studio' ? $base : $source->sha];
        if (isset($packages[$dir])) {
            $package = $packages[$dir];
            ensure($catalog[$package]->version === $versions[$dir], "Unpinned $package");
            $part += ['package' => $package, 'artifactSha256' => $catalog[$package]->sha256];
            unset($catalog[$package]);
        }
        $part['files'] = componentArchive("$dest/$archive", "$stage/$dir", $paths, $rate);
        $part['sha256'] = $rate->digest("$dest/$archive");
        $components[] = $part;
    }
    ensure(!$catalog && count($components) === 89, 'Missing package sources');
    ensure($catalogHash === $rate->digest("$data/catalog/catalog.json"), 'Different source catalog');
    writeJson("$dest/sources.json", ['schema' => 1, 'target' => '1.0.0', 'sdk' => $pins->sdk,
        ...($source->branch === 'ci/v1-integration' ? ['channel' => 'integration', 'distributable' => false] : []),
        'commit' => $source->sha, 'tree' => $source->tree, 'catalogSha256' => $catalogHash, 'components' => $components]);
    ensure(copy(ROOT . '/scripts/restore-source.php', "$dest/restore-source.php"), 'Missing restore command');
    $sums = rcKitSums(rcInventory($dest, $rate));
    file_put_contents("$dest/SHA256SUMS", $sums);
    output(['sha256sum', '--strict', '--quiet', '-c', 'SHA256SUMS'], $dest, $env);
    $restored = "$root/Restored Ω";
    echo output([PHP_BINARY, "$dest/restore-source.php", $restored], $root, $env);
    $expected = rcInventory($stage, $rate);
    ensure(count($expected) === $count + 45 && count($expected) === count($files)
        && rcInventory($restored, $rate) === $expected, 'Restored source differs');
    foreach ($files as $name => $mode) {
        ensure((fileperms("$restored/$name") & 0777) === $mode, "Wrong restored mode: $name");
    }
    echo output([PHP_BINARY, 'scripts/component-versions.php'], $restored, $env);
    echo output([PHP_BINARY, '-d', 'date.timezone=UTC', 'scripts/package-catalog.php', "$root/rebuilt",
        '--dev-client', 'tools/local-dev-client'], $restored, $env);
    ensure(rcInventory("$root/rebuilt", $rate) === rcInventory("$data/catalog", $rate), 'Rebuilt catalog differs');
    echo "Reproduced all 85 ZIPs from 89 restored components\n";
    return ['studio' => $base, 'catalog' => $catalogHash, 'files' => count($expected), 'components' => count($components),
        'manifest' => $rate->digest("$dest/sources.json"), 'checksums' => hash('sha256', $sums)];
}

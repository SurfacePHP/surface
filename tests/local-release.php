<?php

declare(strict_types=1);

require_once __DIR__ . '/acceptance-process.php';
require_once ROOT . '/scripts/rc-archive.php';

function localSnapshot(string $project): array
{
    $hashes = [];
    foreach (filesIn($project) as $name => $file) {
        $hashes[$name] = hash_file('sha256', $file);
    }
    ksort($hashes);
    return $hashes;
}

function localPins(string $project, string $sdk, array $pins): void
{
    ksort($pins);
    $manifest = readJson("$project/composer.json");
    $required = array_filter((array) $manifest->require, fn($name) => str_contains($name, '/'), ARRAY_FILTER_USE_KEY);
    ksort($required);
    ensure(
        $manifest->provide->{'surfacephp/surface'} === $sdk && $required === $pins,
        'Different SDK or package selection',
    );
    foreach (['composer.lock', 'vendor/composer/installed.json'] as $name) {
        $rows = readJson("$project/$name")->packages;
        $packages = array_column($rows, 'version', 'name');
        ksort($packages);
        ensure(count($rows) === count($pins) && $packages === $pins, "Unexpected versions in $name");
    }
}

function localMetadata(string $dir, RcStream $budget): string
{
    $index = readJson("$dir/release-index.json");
    $release = $index->releases[0];
    $file = $release->artifacts->{'linux-x64'};
    ensure($file->url === 'surface-sdk-linux-x64.zip', 'Expected a local artifact');
    $path = "$dir/$file->url";
    ensure($budget->digest($path) === $file->sha256, 'SDK SHA-256 mismatch');
    ensure(
        preg_split('/\s+/', trim(file_get_contents("$dir/install-linux-x64.txt"))) === [
            $release->version,
            $file->sha256,
        ],
        'Installer metadata does not match release index',
    );
    $zip = new ZipArchive();
    ensure($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'Corrupt archive');
    try {
        foreach (rcZipMembers($zip) as [$member]) {
            rcZipDigest($zip, $member, $budget);
        }
        foreach (['sdk-version', 'studio/studio-version'] as $key) {
            ensure(trim($zip->getFromName($key)) === $release->version, "Wrong $key");
        }
        ensure(
            $zip->getFromName('integration-commit')
            === (isset($index->integration) ? "$index->integration\n" : false),
            'Local index and SDK channels differ',
        );
    } finally {
        $zip->close();
    }
    echo "$release->version $file->sha256\n";
    return $release->version;
}

function localUpgrade(
    string $work,
    string $kit,
    string $previous,
    array &$env,
    Closure $run,
    string $version,
    RcStream $budget,
): void {
    $oldVersion = localMetadata($previous, $budget);
    $home = $env['HOME'];
    $sdk = $env['SURFACE_INSTALL_DIR'] = "$home/Обновление SDK";
    $run(['sh', "$kit/install.sh", '--from', $previous]);
    $cli = "$sdk/surface";
    $marker = "$home/Studio/example.db";
    directory(dirname($marker));
    file_put_contents($marker, 'retained');
    $project = "$work/Existing project";
    $run([$cli, 'new', $project]);
    $before = hash_file('sha256', "$project/app.php");
    $managed = is_file("$previous/catalog/catalog.json");
    if ($managed) {
        $old = readJson("$previous/catalog/catalog.json")->packages;
        $new = readJson("$kit/catalog/catalog.json")->packages;
        $names = ['surfacephp/device', 'surfacephp/charts', 'surfacephp/clipboard'];
        foreach ($names as $name) {
            $installed[$name] = $old->$name->version;
            $expected[$name] = $new->$name->version;
        }
        $run([$cli, 'plugin', 'add', ...$names], $project);
        localPins($project, $oldVersion, $installed);
        file_put_contents("$project/.surface/user-notes", 'preserve');
        $saved = localSnapshot($project);
    }
    $verify = static function (string $pin) use ($run, $cli, $sdk, $project, $marker, $before) {
        ensure(
            $run([$cli, '--version']) === "SurfacePHP $pin"
            && trim(file_get_contents("$sdk/studio/studio-version")) === $pin,
            'SDK or Studio version mismatch',
        );
        ensure(str_contains($run([$cli, 'check', $project]), 'Count: 2'), 'Existing application failed');
        ensure(
            file_get_contents($marker) === 'retained' && hash_file('sha256', "$project/app.php") === $before,
            'User data changed',
        );
    };
    $verify($oldVersion);
    $channel = "$work/channel";
    rename($kit, $channel);
    $env['SURFACE_RELEASE_INDEX'] = "$channel/release-index.json";
    $run([$cli, 'update', '--check', $version]);
    $archive = "$channel/surface-sdk-linux-x64.zip";
    $size = filesize($archive);
    file_put_contents($archive, 'corruption', FILE_APPEND);
    $run([$cli, 'update', $version], expect: 'SHA-256 mismatch');
    $verify($oldVersion);
    $stream = fopen($archive, 'r+b');
    ensure(ftruncate($stream, $size), 'Cannot restore archive');
    fclose($stream);
    $run([$cli, 'upgrade', $version]);
    unset($env['SURFACE_RELEASE_INDEX']);
    $verify($version);
    ensure(str_contains($run([$cli, 'plugin', 'list']), 'surfacephp/device '), 'Missing catalog after update');
    if ($managed) {
        ensure(localSnapshot($project) === $saved, 'SDK upgrade edited project dependencies');
        $copy = "$work/Updated copy Ω";
        copyTree($project, $copy);
        $update = [$cli, 'plugin', 'update'];
        $dry = [...$update, '--dry-run'];
        $plan = $run($dry, $copy);
        ensure(str_contains($plan, 'No changes made.') && localSnapshot($copy) === $saved, 'Dry run edited the app');
        foreach ($expected + ['surfacephp/surface' => $version] as $name => $target) {
            $prior = $installed[$name] ?? $oldVersion;
            ensure(
                str_contains($plan, "$name: $prior -> $target") === ($target !== $prior),
                "Invalid update plan: $name",
            );
        }
        $zip = "$channel/catalog/packages/device-{$expected['surfacephp/device']}.zip";
        $data = file_get_contents($zip);
        file_put_contents($zip, 'corrupt', FILE_APPEND);
        foreach ([$dry, $update] as $command) {
            $run($command, $copy, 'SHA-256 mismatch');
            ensure(localSnapshot($copy) === $saved, 'Failed update changed the project');
        }
        file_put_contents($zip, $data);
        $run($update, $copy);
        localPins($copy, $version, $expected);
        ensure(
            str_contains($run([$cli, 'check', $copy]), 'Count: 2')
            && file_get_contents("$copy/.surface/user-notes") === 'preserve'
            && hash_file('sha256', "$copy/app.php") === $before,
            'Updated app failed or lost files',
        );
        $updated = localSnapshot($copy);
        ensure(
            !str_contains($run($dry, $copy), ' -> ') && localSnapshot($copy) === $updated,
            'Non-idempotent dependency update',
        );
        echo 'Managed dependencies: ', json_encode($installed), ' -> ', json_encode($expected), "\n";
    }
    $run([$cli, 'update', '--rollback']);
    $verify($oldVersion);
    if ($managed) {
        ensure(
            localSnapshot($project) === $saved && localSnapshot($copy) === $updated,
            'Rollback overwrote project data',
        );
        localPins($project, $oldVersion, $installed);
        $run([$cli, 'plugin', 'sync'], $project);
        localPins($project, $oldVersion, $installed);
    }
    $run([$cli, 'update', '--rollback']);
    $verify($version);
    if ($managed) {
        localPins($copy, $version, $expected);
        ensure(str_contains($run([$cli, 'check', $copy]), 'Count: 2'), 'Restored app failed');
    }
    echo "Real archive update, failure recovery, rollback and restore passed\n";
}

function localReleaseTest(string $work, string $release, ?string $previous): void
{
    $home = "$work/Home";
    $blocked = "$work/blocked";
    mkdir($home, 0700);
    mkdir($blocked, 0700);
    foreach (['composer', 'surface', 'php', 'curl', 'cargo', 'git', 'npm'] as $name) {
        file_put_contents("$blocked/$name", "#!/bin/sh\necho \"\$0\" >> \"\$HOME/unexpected-tools\"\nexit 77\n");
        chmod("$blocked/$name", 0700);
    }
    $sdk = "$home/Установка SDK";
    $env = localUpdateEnvironment($release) + [
        'HOME' => $home,
        'XDG_CACHE_HOME' => "$home/.cache",
        'TMPDIR' => $work,
        'LANG' => 'C.UTF-8',
        'COMPOSER_DISABLE_NETWORK' => '1',
        'COMPOSER_HOME' => "$home/composer",
        'PATH' => "$blocked:/usr/bin:/bin",
        'SURFACE_STUDIO_DATA' => "$home/Studio",
        'SURFACE_INSTALL_DIR' => $sdk,
    ];
    $kit = "$work/Поставка %1 # Local";
    mkdir($kit, 0700);
    $budget = new RcStream();
    copyTree("$release/catalog", "$kit/catalog");
    foreach (new FilesystemIterator($release) as $item) {
        $name = $item->getFilename();
        if (
            str_starts_with($name, 'linux-libsurface_plugin_')
            || in_array(
                $name,
                ['install.sh', 'install-linux-x64.txt', 'release-index.json', 'surface-sdk-linux-x64.zip'],
                true,
            )
        ) {
            ensure($item->isFile() && !$item->isLink(), "Unexpected release file: $name");
            $stream = fopen($item->getPathname(), 'rb');
            try {
                rcWriteMember($stream, "$kit/$name", $item->getSize(), $item->getPerms(), $budget);
            } finally {
                fclose($stream);
            }
        }
    }
    $version = localMetadata($kit, $budget);
    $run = static function (array $argv, ?string $cwd = null, ?string $expect = null) use ($work, &$env): string {
        $command = ['argv' => $argv, 'cwd' => $cwd ?? $work];
        $text = captureAcceptance($command, $work, $env, 180);
        $exit = $command['exit'];
        echo basename($argv[0]), ' ', implode(' ', array_slice($argv, 1, 2)), " exit $exit\n";
        ensure(
            $expect === null ? $exit === 0 : $exit > 0 && str_contains($text, $expect),
            'Unexpected result: ' . substr($text, -1200),
        );
        return $text;
    };
    $cli = "$sdk/surface";
    $install = ['sh', "$kit/install.sh", '--from', $kit];
    $run($install);
    $run($install, expect: 'already exists');
    ensure(
        str_contains($run([$cli, '--version']), $version) && str_contains($run([$cli, '--help']), 'plugin add'),
        'Version/help mismatch',
    );
    ensure(str_contains($run([$cli, 'update', '--check', $version]), "available: $version"), 'Local channel mismatch');
    $app = "$work/Проект # Ω";
    $run([$cli, 'new', $app]);
    ensure(str_contains($run([$cli, 'check', $app]), 'Count: 2'), 'Initial events failed');
    ensure(!file_exists("$sdk/plugins") && !file_exists("$sdk/packages"), 'Unexpected embedded plugins');
    ensure(str_contains($run([$cli, 'plugin', 'list']), 'surfacephp/device '), 'Device unavailable');
    $catalog = "$kit/catalog/catalog.json";
    $device = readJson($catalog)->packages->{'surfacephp/device'};
    $add = [$cli, 'plugin', 'add', 'device'];
    foreach ([$catalog, "$kit/catalog/packages/device-$device->version.zip"] as $path) {
        $data = file_get_contents($path);
        file_put_contents($path, "\n", FILE_APPEND);
        $run($add, $app, 'SHA-256 mismatch');
        ensure(!file_exists("$app/vendor"), 'Invalid archive was installed');
        file_put_contents($path, $data);
    }
    $run($add, $app);
    file_put_contents("$app/app.php", <<<'PHP'
        <?php
        require getenv('SURFACE_AUTOLOAD');
        require __DIR__.'/vendor/autoload.php';
        $info = Surface\Device\Device::info();
        Surface\App::run(new Surface\Text('device', 'Device result: '.$info['platform']));
        PHP);
    file_put_contents("$app/.env.local", "EXAMPLE=omit\n");
    $library = "$kit/linux-libsurface_plugin_device.so";
    $data = file_get_contents($library);
    file_put_contents($library, 'changed', FILE_APPEND);
    $run([$cli, 'check', $app], expect: 'Checksum mismatch');
    file_put_contents($library, $data);
    ensure(str_contains(strtolower($run([$cli, 'check', $app])), 'device result: linux'), 'Plugin dispatch failed');
    $bundle = "$work/Готовый проект";
    $run([$cli, 'build', $app, $bundle]);
    $libs = glob("$bundle/lib/plugins/*");
    ensure(count($libs) === 1 && $budget->digest($libs[0]) === $budget->digest($library), 'Wrong library selection');
    ensure(!file_exists("$bundle/app/.env.local") && !file_exists("$bundle/app/.surface"), 'Local state leaked');
    $run([$cli, 'plugin', 'remove', 'device'], $app);
    ensure(!file_exists("$app/vendor/surfacephp/device"), 'Removal failed');
    removeTree($app);
    rename($sdk, "$work/hidden-sdk");
    rename($kit, "$work/hidden-release");
    if (is_dir("$home/.cache")) {
        removeTree("$home/.cache");
    }
    ensure(
        str_contains(strtolower($run(["$bundle/surface", '--check'])), 'device result: linux'),
        'Standalone needs SDK or source',
    );
    removeTree($bundle);
    removeTree("$work/hidden-sdk");
    rename("$work/hidden-release", $kit);
    $run($install);
    ensure(str_contains($run([$cli, '--version']), $version), 'Reinstallation failed');
    echo "Clean install, corruption checks, selection, standalone and reinstall passed\n";
    if ($previous !== null) {
        removeTree($sdk);
        localUpgrade($work, $kit, $previous, $env, $run, $version, $budget);
    }
    ensure(!file_exists("$home/unexpected-tools"), 'Unexpected global tools');
}

if (realpath($argv[0]) === __FILE__) {
    umask(0077);
    $args = options(['previous']);
    ensure(
        isset($args[0]) && is_dir($args[0]) && (!isset($args['previous']) || is_dir($args['previous'])),
        'Expected local release directories',
    );
    interruptAcceptance();
    $work = temporary(realpath(sys_get_temp_dir()), 'surface-release-');
    try {
        localReleaseTest($work, realpath($args[0]), isset($args['previous']) ? realpath($args['previous']) : null);
    } finally {
        removeTree($work);
    }
}

<?php

declare(strict_types=1);

require_once __DIR__ . '/acceptance-process.php';
require_once __DIR__ . '/process.php';
require_once __DIR__ . '/android-libraries.php';
require_once __DIR__ . '/package-abi.php';

function assetHashes(string $path, array $platforms): array
{
    $root = realpath($path);
    ensure($root && is_dir($root), 'Missing external assets');
    $assets = [];
    foreach ([
        'windows' => 'windows/x64/surface_plugin_*.dll',
        'macos' => 'macos/*/libsurface_plugin_*.dylib',
    ] as $os => $pattern) {
        if (in_array($os, $platforms, true)) {
            foreach (glob("$root/$pattern") as $file) {
                ensure(is_file($file) && !is_link($file) && realpath($file) === $file, "Invalid asset: $file");
                $assets[substr($file, strlen($root) + 1)] = hash_file('sha256', $file);
            }
        }
    }
    return $assets;
}

function verifyIosLinkInputs(array $entries, string $output): array
{
    $expected = [];
    foreach ($entries as $meta) {
        if (!isset($meta->plugin)) {
            continue;
        }
        foreach (['libraries', 'frameworks', 'weakFrameworks'] as $type) {
            foreach ($meta->ios->$type ?? [] as $value) {
                $expected["$type $value"] = true;
            }
        }
        foreach ($meta->ios->xcframeworks ?? [] as $name => $archive) {
            $expected["xcframeworks $name $archive->sha256 $archive->url"] = true;
        }
    }
    $lines = $output === '' ? [] : explode("\n", str_replace("\r\n", "\n", $output));
    foreach ($lines as $line) {
        ensure(isset($expected[$line]), "Unexpected iOS link input: $line");
        unset($expected[$line]);
    }
    ensure(!$expected, 'Missing iOS link input: ' . array_key_first($expected));
    return $lines;
}

function projectGroups(array $selected, bool $combined, array $subset): array
{
    $groups = ['empty' => []];
    if (!$combined) {
        foreach ($selected as $name) {
            $groups[$name] = [$name];
        }
    }
    if ($combined || count($selected) > 1) {
        $groups['combined'] = $selected;
        $mobile = array_values(array_diff($selected, ['archive', 'websocket']));
        if ($mobile && $mobile !== $selected) {
            $groups['mobile-compatible'] = $mobile;
        }
    }
    ensure(!array_diff($subset, array_keys($groups)), 'Unknown project group');
    return $subset ? array_intersect_key($groups, array_flip($subset)) : $groups;
}

function kitVersions(string $folder, object $catalog, string $sdk, string $digest, bool $extra): array
{
    $manifest = dirname($folder) . '/versions.json';
    if (!is_file($manifest)) {
        return [];
    }
    $pins = readJson($manifest);
    ensure(
        $pins->sdk === $catalog->sdk && $pins->catalogSha256 === hash_file('sha256', "$folder/catalog.json"),
        'Catalog pin mismatch',
    );
    $details = ['versionsSha256' => hash_file('sha256', $manifest)];
    if ($extra) {
        $expected = (array) $pins->packages;
    } else {
        $expected = ['surfacephp/dev-client' => $pins->{'dev-client'}];
        foreach ($pins->plugins as $slug => $version) {
            $expected["surfacephp/$slug"] = $version;
        }
        ensure(
            (array) $pins->platforms->{'linux-x64'} == ['url' => 'surface-sdk-linux-x64.zip', 'sha256' => $digest],
            'SDK pin mismatch',
        );
        $compat = trim(file_get_contents("$sdk/studio/studio-version"));
        $marker = "$sdk/studio/component-version";
        $component = file_exists($marker) ? trim(file_get_contents($marker)) : $compat;
        $base = trim(file_get_contents("$sdk/studio/studio-revision"));
        ensure(
            $compat === $pins->sdk && $component === $pins->studio && $base === $pins->studioBase,
            'Studio pin mismatch',
        );
        $details += ['studioVersion' => $component, 'studioBase' => $base];
    }
    foreach ($catalog->packages as $name => $item) {
        ensure($expected[$name] === $item->version, "Wrong version for $name");
        unset($expected[$name]);
    }
    ensure(!$expected, 'Missing catalog packages');
    return $details;
}

function acceptanceArgs(array $args): array
{
    $result = ['group' => [], 'platform' => [], 'package' => [], 'profile' => []];
    while ($args) {
        $arg = array_shift($args);
        if (!str_starts_with($arg, '--')) {
            ensure(!isset($result['release']), 'Expected one kit');
            $result['release'] = realpath($arg);
            continue;
        }
        [$key, $value] = array_pad(explode('=', substr($arg, 2), 2), 2, null);
        if (in_array($key, ['combined-only', 'check-only', 'profiles-only', 'keep-apks'], true)) {
            ensure($value === null, "Unexpected argument to $arg");
            $result[$key] = true;
            continue;
        }
        $value ??= array_shift($args);
        ensure($value !== null && $value !== '' && !str_starts_with($value, '--'), "Missing value: $arg");
        if (in_array($key, ['group', 'platform', 'package', 'profile'], true)) {
            $result[$key][] = $key === 'package' ? preg_replace('~^surfacephp/~', '', $value) : $value;
        } else {
            ensure(
                in_array(
                    $key,
                    [
                        'report',
                        'catalog',
                        'fixtures',
                        'assets',
                        'previous',
                        'objc-prefix',
                        'android-json',
                        'web-fixtures',
                        'wine-php',
                        'wine-redist',
                        'extra-suite',
                    ],
                    true,
                )
                && !isset($result[$key]),
                "Invalid argument: $arg",
            );
            $result[$key] = str_starts_with($value, '/') ? $value : getcwd() . "/$value";
        }
    }
    $result['platform'] = array_values(array_unique($result['platform'] ?: ['linux']));
    $result['profile'] = array_values(array_unique($result['profile']));
    ensure(!array_diff($result['platform'], ['linux', 'android', 'ios', 'windows', 'macos']), 'Unknown target');
    ensure(
        ($result['release'] ?? false)
        && isset($result['report'])
        && !file_exists($result['report'])
        && !is_link($result['report']),
        'Supply a release and a fresh --report directory',
    );
    ensure(!$result['group'] || !$result['profile'] && !isset($result['combined-only']), 'Invalid group filter');
    ensure(
        !isset($result['profiles-only'])
        || $result['profile'] && !isset($result['combined-only']) && !isset($result['check-only']),
        'Invalid profile filter',
    );
    if ($result['profile']) {
        require_once __DIR__ . '/acceptance-profiles.php';
        validateProfiles($result);
    }
    return $result;
}

class Acceptance
{
    public array $env;
    public array $report;
    public array $current;
    public array $catalog = [];
    public array $packages = [];
    public array $entries = [];
    public array $fixtures;
    public array $libraries;
    public string $sdk;
    public string $cli;
    public string $out;

    public function __construct(
        public array $args,
        public string $work,
    ) {
        $this->out = $args['report'];
        $home = "$work/Temporary Home";
        mkdir($home, 0700);
        $this->sdk = "$work/Установка SDK";
        $this->cli = "$this->sdk/surface";
        $this->env = [
            'HOME' => $home,
            'PATH' => getenv('PATH'),
            'LANG' => 'C.UTF-8',
            'TMPDIR' => $work,
            'XDG_CACHE_HOME' => "$home/.cache",
            'XDG_DATA_HOME' => "$home/.local/share",
            'XDG_CONFIG_HOME' => "$home/.config",
            'SURFACE_INSTALL_DIR' => $this->sdk,
            'COMPOSER_HOME' => "$home/composer",
            'COMPOSER_DISABLE_NETWORK' => '1',
        ];
        $this->fixtures = isset($args['fixtures'])
            ? json_decode(file_get_contents($args['fixtures']), true, flags: JSON_THROW_ON_ERROR)
            : [];
        $this->report = [
            'schema' => 1,
            'command' => $_SERVER['argv'],
            'runnerSha256' => hash_file('sha256', __FILE__),
            'processRunnerSha256' => hash_file('sha256', __DIR__ . '/acceptance-process.php'),
            'androidBuildSha256' => hash_file('sha256', __DIR__ . '/android-libraries.php'),
            'packageAbiSha256' => hash_file('sha256', __DIR__ . '/package-abi.php'),
            'packageFixtureSha256' => hash_file('sha256', __DIR__ . '/runtime/package/app.php'),
            'fixturesSha256' => isset($args['fixtures']) ? hash_file('sha256', $args['fixtures']) : null,
            'host' => php_uname(),
            'runnerPhp' => PHP_VERSION,
            'targets' => $args['platform'],
            'tests' => [],
            'levels' => [
                'linux' => 'standalone --check and native ABI',
                'android' => isset($args['check-only']) ? 'plugin configuration' : 'dual-ABI APK build and manifest',
                'ios' => 'plugin configuration and link inputs',
                'windows' => 'native library selection',
                'macos' => 'native library selection',
            ],
        ];
    }

    public function save(): void
    {
        $this->report['counts'] = array_count_values(array_column($this->report['tests'], 'status'));
        writeJson("$this->out/results.tmp", $this->report);
        rename("$this->out/results.tmp", "$this->out/results.json");
    }

    public function check(string $name, string $level, string $expected, callable $action): bool
    {
        ensure(!isset($this->report['tests'][$name]), "Duplicate test: $name");
        $this->report['tests'][$name] = compact('level', 'expected') + ['commands' => [], 'status' => 'NOT_RUN'];
        $this->current = &$this->report['tests'][$name];
        $start = hrtime(true);
        $this->save();
        try {
            $this->current += $action() ?? [];
            $this->current['status'] = 'PASS';
        } catch (Throwable $error) {
            $this->current['status'] = match (true) {
                $error instanceof AcceptanceBlocked => 'BLOCKED',
                $error instanceof AcceptanceNA => 'N/A',
                default => 'FAIL',
            };
            $this->current['reason'] = substr($error->getMessage(), 0, 1600);
            if ($error instanceof AcceptanceInterrupted) {
                throw $error;
            }
        } finally {
            $this->current['seconds'] = round((hrtime(true) - $start) / 1e9, 3);
            $this->save();
        }
        echo "$name {$this->current['status']} ", substr($this->current['reason'] ?? '', 0, 300), "\n";
        return $this->current['status'] === 'PASS';
    }

    public function command(
        array $argv,
        ?string $cwd = null,
        array $env = [],
        int $timeout = 120,
        ?string $expect = null,
        ?string $log = null,
    ): string {
        $commands = &$this->current['commands'];
        $commands[] = ['argv' => $argv, 'cwd' => $cwd ?? $this->work];
        $command = &$commands[array_key_last($commands)];
        if ($expect !== null) {
            $command['expectedError'] = $expect;
        }
        if ($log !== null) {
            $command['log'] = $log;
            $this->save();
        }
        $text = captureAcceptance($command, $this->out, $env + $this->env, $timeout);
        ensure(
            $expect === null ? $command['exit'] === 0 : $command['exit'] !== 0 && str_contains($text, $expect),
            basename($argv[0]) . " exited {$command['exit']}: " . substr($text, -1300),
        );
        return $text;
    }

    public function php(string $file, array $values, array $env = [], ?string $cwd = null): string
    {
        $file = str_starts_with($file, '/') ? $file : "$this->sdk/$file";
        return $this->command(["$this->sdk/php.bin", '-n', $file, ...$values], $cwd, [
            'LD_LIBRARY_PATH' => "$this->sdk/lib",
        ] + $env);
    }

    public function install(): array
    {
        $dir = $this->args['release'];
        [$version, $digest] = preg_split('/\s+/', trim(file_get_contents("$dir/install-linux-x64.txt")));
        $this->report += ['version' => $version, 'sdkSha256' => $digest];
        ensure(hash_file('sha256', "$dir/surface-sdk-linux-x64.zip") === $digest, 'Wrong SDK checksum');
        $this->command(['sh', "$dir/install.sh", '--from', $dir]);
        ensure($this->command([$this->cli, '--version']) === "SurfacePHP $version"
        && str_contains($this->command([$this->cli, '--help']), 'plugin add'), 'Wrong SDK or missing plugin CLI');
        ensure(!file_exists("$this->sdk/packages") && !file_exists("$this->sdk/plugins"), 'Bundled plugin directory');
        $this->report['php'] = explode("\n", $this->command(["$this->sdk/php.bin", '-n', '-v'], env: [
            'LD_LIBRARY_PATH' => "$this->sdk/lib",
        ]))[0];
        $this->libraries = (array) readJson("$this->sdk/plugin-assets.json");
        $versions = [];
        foreach (array_filter(["$dir/catalog", $this->args['catalog'] ?? null]) as $i => $folder) {
            $catalog = readJson("$folder/catalog.json");
            $hash = hash_file('sha256', "$folder/catalog.json");
            ensure($catalog->schema === 1 && $catalog->sdk === $version, 'Wrong catalog version');
            if ($i === 1) {
                $this->env += ['SURFACE_PLUGIN_CATALOG' => $folder, 'SURFACE_PLUGIN_CATALOG_SHA256' => $hash];
            }
            $this->report['catalogs'][] =
                ['sha256' => $hash, 'entries' => count((array) $catalog->packages)]
                + kitVersions($folder, $catalog, $this->sdk, $digest, $i === 1);
            foreach ($catalog->packages as $name => $entry) {
                ensure(
                    preg_match('~^surfacephp/([a-z][a-z0-9-]+)$~D', $name, $match) && !isset($this->catalog[$name]),
                    "Invalid package: $name",
                );
                $this->catalog[$name] = [$folder, $entry];
                $versions[$name] = $entry->version;
                if ($name !== 'surfacephp/dev-client') {
                    $this->packages[$match[1]] = $entry;
                }
            }
        }
        foreach (explode("\n", $this->command([$this->cli, 'plugin', 'list'])) as $line) {
            [$name, $pin] = preg_split('/\s+/', $line);
            ensure($versions[$name] === $pin, "Inventory mismatch: $name");
            unset($versions[$name]);
        }
        ensure(!$versions, 'Incomplete inventory');
        $selected = array_unique($this->args['package'] ?: array_keys($this->packages));
        sort($selected);
        ensure($selected && !array_diff($selected, array_keys($this->packages)), 'Unknown or empty selection');
        $this->report['selection'] = array_replace(
            array_fill_keys($selected, null),
            array_intersect_key($this->packages, array_flip($selected)),
        );
        if (!isset($this->args['profiles-only'])) {
            $assets = isset($this->args['assets']) ? assetHashes($this->args['assets'], $this->args['platform']) : [];
            $this->report['assetHashes'] = (object) $assets;
            $this->report['androidRuntime'] = in_array('android', $this->args['platform'], true)
            && !isset($this->args['check-only'])
                ? (object) templateRuntime("$this->sdk/android")
                : new stdClass();
            $this->report['projects'] = projectGroups(
                $selected,
                isset($this->args['combined-only']),
                $this->args['group'],
            );
        }
        return [
            'plugins' => count($this->packages),
            'selected' => count($selected),
            'cliSha256' => hash_file('sha256', $this->cli),
        ];
    }

    public function prepare(string $project, array $names): array
    {
        $this->command([$this->cli, 'new', $project]);
        $this->entries = [];
        $count = 0;
        if ($names) {
            $this->command([$this->cli, 'plugin', 'add', ...$names], $project);
        }
        copy(__DIR__ . '/runtime/package/app.php', "$project/app.php");
        if ($names) {
            $packages = readJson("$project/vendor/composer/installed.json")->packages;
            foreach ([$packages, readJson("$project/composer.lock")->packages] as $rows) {
                $expected = [];
                foreach ($names as $slug) {
                    $expected["surfacephp/$slug"] = $this->packages[$slug]->version;
                }
                foreach ($rows as $row) {
                    ensure($row->version === $expected[$row->name], 'Unexpected Composer package');
                    unset($expected[$row->name]);
                }
                ensure(!$expected, 'Missing Composer package');
            }
            ensure(
                readJson("$project/composer.json")->provide->{'surfacephp/surface'} === $this->report['version'],
                'Wrong SDK pin',
            );
            foreach ($packages as $package) {
                $name = $package->name;
                $slug = basename($name);
                [$folder, $entry] = $this->catalog[$name];
                $file = "$slug-$entry->version.zip";
                $archive = "$project/.surface/local/packages/$file";
                ensure(
                    hash_file('sha256', $archive) === $entry->sha256
                    && hash_file('sha256', "$folder/packages/$file") === $entry->sha256,
                    "Changed ZIP: $slug",
                );
                $zip = apkFile($archive);
                $remaining = apkEntries($zip);
                $mirror = "$project/vendor/$name";
                ensure(realpath($mirror) === $mirror, "Unexpected mirror: $name");
                foreach (filesIn($mirror) as $relative => $source) {
                    ensure(
                        isset($remaining[$relative]) && file_get_contents($source) === $zip->getFromName($relative),
                        "Modified mirror: $relative",
                    );
                    unset($remaining[$relative]);
                    ++$count;
                }
                ensure(!$remaining, "Missing files: $name");
                $zip->close();
                $meta = $package->extra->surfacephp ?? new stdClass();
                ensure(
                    ($meta->abi ?? 1) === 1
                    && isset($package->require->{'surfacephp/surface'})
                    && (!isset($meta->plugin) || $meta->plugin === str_replace('-', '_', $slug)),
                    'Incompatible plugin',
                );
                $this->entries[$slug] = $meta;
                foreach ($entry->native as $key => $hash) {
                    ensure(
                        hash_file('sha256', "$project/.surface/local/native/$key") === $hash,
                        "Changed library: $key",
                    );
                }
            }
        }
        $features = array_unique(array_merge(...array_values(array_map(fn($m) => $m->features ?? [], $this->entries))));
        sort($features);
        ensure($this->php('plugins.php', ['features', $project]) === implode(',', $features), 'Wrong NSH features');
        file_put_contents("$project/.env.local", "FIXTURE=omit\n");
        return [
            'packages' => $names,
            'verifiedFiles' => $count,
            'features' => $features,
            'fixtureSha256' => hash_file('sha256', "$project/app.php"),
        ];
    }

    public function desktop(string $project, string $os): array
    {
        $paths = match ($os) {
            'linux' => ['linux'],
            'windows' => ['windows/x64'],
            'macos' => ['macos/arm64', 'macos/x86_64'],
        };
        $parent = dirname($project);
        $files = $checked = [];
        foreach ($this->entries as $meta) {
            if (isset($meta->plugin) && in_array($os, $meta->desktopPlatforms ?? [$os], true)) {
                $name = match ($os) {
                    'windows' => "surface_plugin_{$meta->plugin}.dll",
                    'linux' => "libsurface_plugin_{$meta->plugin}.so",
                    'macos' => "libsurface_plugin_{$meta->plugin}.dylib",
                };
                $files[$name] = $meta->plugin;
            }
        }
        if ($os === 'linux') {
            $marker = 'Loaded packages: ' . count($this->entries);
            ensure(str_contains($this->command([$this->cli, 'check', $project]), $marker), 'Missing plugin classes');
            $bundle = "$parent/Standalone bundle";
            $this->command([$this->cli, 'build', $project, $bundle]);
            ensure(
                !file_exists("$bundle/app/.surface")
                && !file_exists("$bundle/app/.env.local")
                && hash_file('sha256', "$bundle/app/app.php") === hash_file('sha256', "$project/app.php"),
                'Leaked state or wrong entry',
            );
            ensure(str_contains($this->command(["$bundle/surface", '--check']), $marker), 'Standalone startup failed');
        }
        foreach ($paths as $path) {
            $libs = $os === 'linux' ? "$bundle/lib/plugins" : "$parent/selected/$path";
            if ($os !== 'linux') {
                $fallback = $this->args['assets'] ?? "$this->sdk/plugins";
                foreach ($files as $name => $_) {
                    if (
                        !is_file("$fallback/$path/$name")
                        && !is_file("$project/.surface/local/native/$path/$name")
                        && !isset($this->libraries["$path/$name"])
                    ) {
                        throw new AcceptanceBlocked("Supply $path via --assets");
                    }
                }
                $this->php('plugins.php', ['stage', $project, $path, $libs, $fallback]);
            }
            $actual = array_diff(scandir($libs), ['.', '..']);
            ensure(
                count($actual) === count($files) && !array_diff($actual, array_keys($files)),
                'Unexpected native library set',
            );
            foreach ($files as $name => $plugin) {
                $key = "$path/$name";
                $sha =
                    $this->libraries[$key]
                    ?? $this->packages[str_replace('_', '-', $plugin)]->native->$key
                    ?? $this->report['assetHashes']->$key
                    ?? null;
                ensure(hash_file('sha256', "$libs/$name") === $sha, "Wrong companion: $key");
                if ($os === 'linux') {
                    $this->command(abiCommand(__DIR__ . '/package-abi.php', "$libs/$name", $plugin));
                } elseif ($os === 'windows') {
                    $exports = $this->command(['llvm-readobj', '--coff-exports', "$libs/$name"]);
                    ensure(
                        str_contains($exports, 'COFF-x86-64')
                        && array_all(['id', 'abi_version', 'call', 'free'], fn($symbol) => str_contains(
                            $exports,
                            "Name: surface_plugin_$symbol",
                        )),
                        'Invalid Windows DLL',
                    );
                }
                $checked[$key] = $sha;
            }
        }
        return ['libraries' => (object) $checked];
    }

    public function ios(string $project): array
    {
        $env = ['SURFACE_ADMOB_APP_ID' => 'ca-app-pub-3940256099942544~1458002511'] + ($this->fixtures['ios'] ?? []);
        $cmd = [$this->cli, 'check', $project, '--platform', 'ios'];
        if (isset($this->entries['admob'])) {
            $this->command(
                $cmd,
                env: ['SURFACE_ADMOB_APP_ID' => 'invalid'] + $env,
                expect: 'Missing or invalid SURFACE_ADMOB_APP_ID',
            );
        }
        $out = $this->command($cmd, env: $env);
        ensure(str_contains($out, 'iOS plugin configuration OK'), 'iOS check failed');
        $link = $this->php('mobile.php', ['ios-link', $project], $env);
        $sources = [];
        foreach ($this->entries as $slug => $meta) {
            if (!isset($meta->plugin)) {
                continue;
            }
            $source = "$project/vendor/surfacephp/$slug/native/apple-mobile/Plugin.m";
            ensure(
                in_array($meta->plugin, explode("\n", $out), true) && is_file($source),
                "Missing Apple backend: $slug",
            );
            $sources[$slug] = hash_file('sha256', $source);
        }
        return ['sources' => (object) $sources, 'link' => verifyIosLinkInputs($this->entries, $link)];
    }

    public function group(string $group, array $packages): void
    {
        $dir = temporary($this->work, 'case-');
        $project = "$dir/Проект Ω";
        try {
            if (!$this->check(
                "composer/$group",
                'runtime',
                'Install exact packages independently and verify mirrors',
                fn() => $this->prepare($project, $packages),
            )) {
                return;
            }
            foreach ($this->args['platform'] as $target) {
                if (
                    in_array($target, ['android', 'ios'], true) && array_intersect($packages, ['archive', 'websocket'])
                ) {
                    $this->check(
                        "$target/$group",
                        'analysis/negative',
                        'Reject unsupported mobile dependencies',
                        function () use ($target, $project, $packages) {
                            $missing = [];
                            foreach (['archive' => 'ext-zip', 'websocket' => 'ext-openssl'] as $slug => $extension) {
                                if (in_array($slug, $packages, true)) {
                                    $missing[] = "surfacephp/$slug requires $extension";
                                }
                            }
                            $reason = "Unavailable in the stock $target native PHP runtime: " . implode('; ', $missing);
                            $this->command([$this->cli, 'check', $project, '--platform', $target], expect: $reason);
                            return ['unavailable' => $missing];
                        },
                    );
                    continue;
                }
                $level = match ($target) {
                    'linux' => 'runtime',
                    'ios' => 'analysis',
                    'android' => isset($this->args['check-only']) ? 'analysis' : 'build',
                    default => 'build',
                };
                $this->check("$target/$group", $level, $this->report['levels'][$target], fn() => match ($target) {
                    'android' => checkAndroidProject($this, $project, $group),
                    'ios' => $this->ios($project),
                    default => $this->desktop($project, $target),
                });
            }
            if ($packages) {
                $this->check(
                    "remove/$group",
                    'runtime',
                    'Remove only managed packages and verify rediscovery',
                    function () use ($project, $packages) {
                        $this->command([$this->cli, 'plugin', 'remove', ...$packages], $project);
                        ensure(
                            readJson("$project/vendor/composer/installed.json")->packages === []
                            && $this->php('plugins.php', ['features', $project]) === ''
                            && json_decode(
                                $this->php('plugins.php', ['discover', $project]),
                                flags: JSON_THROW_ON_ERROR,
                            ) == new stdClass()
                            && !file_exists("$project/.surface/local/native"),
                            'Retained managed packages, registration or native libraries',
                        );
                    },
                );
            }
        } finally {
            removeTree($dir);
        }
    }

    public function execute(): int
    {
        if (!$this->check(
            'install',
            'runtime',
            'Local installer, SDK version, inventory and help',
            $this->install(...),
        )) {
            return 1;
        }
        if (isset($this->args['previous'])) {
            $this->check('upgrade', 'runtime', 'Corruption, upgrade, rollback and restore with real SDKs', function () {
                $lines = explode("\n", $this->command([
                    PHP_BINARY,
                    __DIR__ . '/local-release.php',
                    $this->args['release'],
                    '--previous',
                    $this->args['previous'],
                ], timeout: 600));
                return ['result' => end($lines)];
            });
        }
        foreach ($this->report['projects'] ?? [] as $group => $packages) {
            $this->group($group, $packages);
        }
        if ($this->args['profile']) {
            runProfiles($this);
        }
        return (int) (bool) array_diff(array_keys($this->report['counts']), ['PASS', 'N/A']);
    }
}

if (realpath($argv[0]) === __FILE__) {
    require_once __DIR__ . '/acceptance-android.php';
    umask(0077);
    try {
        $args = acceptanceArgs(array_slice($argv, 1));
    } catch (RuntimeException $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(2);
    }
    interruptAcceptance();
    mkdir($args['report'], 0700, true);
    $work = temporary(realpath(sys_get_temp_dir()), 'surface-acceptance-');
    try {
        $session = new Acceptance($args, $work);
        $code = $session->execute();
    } finally {
        removeTree($work);
        $file = $args['report'] . '/results.json';
        if (is_file($file)) {
            echo "Results: $file SHA-256: ", hash_file('sha256', $file), "\n";
        }
    }
    exit($code);
}

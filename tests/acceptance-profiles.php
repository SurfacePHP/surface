<?php

declare(strict_types=1);

const PROFILE_TARGETS = [
    'cli' => ['linux'],
    'studio' => ['linux'],
    'native' => ['linux', 'android'],
    'web' => ['linux', 'android'],
    'frameworks' => ['linux', 'android'],
    'plugins' => ['linux', 'android'],
    'pairing' => ['linux', 'android'],
    'third-party' => ['android'],
    'jvm' => ['android'],
    'apple' => ['ios', 'macos'],
    'windows' => ['windows'],
    'additional' => ['linux', 'android', 'windows', 'macos', 'ios'],
];

const PROFILE_NSH = [
    'editor',
    'rich-editor',
    'terminal',
    'charts',
    'math',
    'syntax-highlight',
    'emoji-picker',
    'push',
    'speech',
    'photos',
];

function validateProfiles(array $args): void
{
    foreach ($args['profile'] as $name) {
        ensure(
            isset(PROFILE_TARGETS[$name]) && array_intersect(PROFILE_TARGETS[$name], $args['platform']),
            "Invalid platform for $name",
        );
        ensure(
            !isset($args['check-only'])
            || !in_array('android', array_intersect(PROFILE_TARGETS[$name], $args['platform']), true),
            'Mobile profiles conflict with --check-only',
        );
        ensure(
            $name !== 'additional' || isset($args['catalog'], $args['extra-suite']),
            'Missing --catalog or --extra-suite',
        );
    }
}

function profileOptions(string $flag, array $values): array
{
    $args = [];
    foreach ($values as $value) {
        array_push($args, $flag, $value);
    }
    return $args;
}

final class Profiles
{
    private array $env;
    private array $public;
    private string $out;
    private string $cli;
    private string $work;
    private array $args;

    public function __construct(
        private Acceptance $session,
    ) {
        $this->args = $session->args;
        $this->cli = $session->cli;
        $this->work = $session->work;
        $this->out = "$session->out/profiles";
        mkdir($this->out, 0700);
        $session->report['profiles'] = $this->args['profile'];
        $session->report['profileRunnerSha256'] = hash_file('sha256', __FILE__);
        $this->public = array_values(array_filter(
            array_keys($session->report['selection']),
            fn($name) => $session->catalog["surfacephp/$name"][0] === $this->args['release'] . '/catalog',
        ));
        $this->env = array_intersect_key(getenv(), array_flip([
            'ANDROID_HOME',
            'ANDROID_SDK_ROOT',
            'JAVA_HOME',
            'GRADLE',
            'GRADLE_USER_HOME',
            'TESSDATA_PREFIX',
            'SURFACE_TEST_XVFB',
            'SURFACE_TEST_GLIB',
            'SURFACE_PLAYWRIGHT',
            'SURFACE_CHROMIUM',
            'SURFACE_ANDROID_EMULATOR_SDK',
            'SURFACE_TEST_LOOPBACK_NS',
            'CARGO_BUILD_JOBS',
            'CARGO_PROFILE_DEV_DEBUG',
            'CARGO_INCREMENTAL',
            'SURFACE_ANDROID_RAM_MB',
            'SURFACE_ANDROID_BOOT_TIMEOUT',
            'RAYON_NUM_THREADS',
            'OMP_NUM_THREADS',
            'OMP_THREAD_LIMIT',
            'MAGICK_THREAD_LIMIT',
            'OPENBLAS_NUM_THREADS',
            'GOMAXPROCS',
            'CMAKE_BUILD_PARALLEL_LEVEL',
        ]));
        $this->env += [
            'CARGO_HOME' => getenv('CARGO_HOME') ?: getenv('HOME') . '/.cargo',
            'RUSTUP_HOME' => getenv('RUSTUP_HOME') ?: getenv('HOME') . '/.rustup',
            'CARGO_NET_OFFLINE' => 'true',
            'SURFACE_SDK' => $session->cli,
            'SURFACE_GRADLE_OFFLINE' => '1',
            'SURFACE_ANDROID_EPHEMERAL' => '1',
            'XDG_RUNTIME_DIR' => "$session->work/run",
            'DOTNET_CLI_TELEMETRY_OPTOUT' => '1',
            'POWERSHELL_TELEMETRY_OPTOUT' => '1',
            'SURFACE_ANDROID_RAM_MB' => '1536',
        ];
        mkdir("$session->work/run", 0700);
    }

    private function command(string $name, array $cmd, array $env = [], int $timeout = 360): void
    {
        foreach (['bash', 'unshare', 'setpriv', 'ip', $cmd[0]] as $tool) {
            if (testProcess(['sh', '-c', 'command -v "$1"', 'tool', $tool], 5, check: false)[0] !== 0) {
                throw new AcceptanceBlocked("Missing tool: $tool");
            }
        }
        $argv = ['bash', __DIR__ . '/loopback-only.sh', ...$cmd];
        foreach ($argv as $file) {
            if (preg_match('/\.(php|sh|ps1|apk)$/D', $file) && is_file($file)) {
                $this->session->current['inputs'][$file] = hash_file('sha256', $file);
            }
        }
        $this->session->command($argv, realpath(ROOT), $env + $this->env, $timeout, log: "profiles/$name.log");
    }

    private function test(
        string $name,
        array|Closure $action,
        array $packages = [],
        string $level = 'runtime',
        array $env = [],
        int $timeout = 360,
    ): bool {
        return $this->session->check(
            "profile/$name",
            $level,
            "Verify $name in an isolated environment",
            function () use ($action, $packages, $name, $env, $timeout) {
                sort($packages);
                $this->session->current['packages'] = $packages;
                try {
                    if ($action instanceof Closure) {
                        $action();
                    } else {
                        $this->command($name, $action, $env, $timeout);
                    }
                } finally {
                    if (is_dir("$this->out/$name")) {
                        foreach (filesIn("$this->out/$name") as $path => $file) {
                            $this->session->current['evidence']["$name/$path"] = hash_file('sha256', $file);
                        }
                    }
                }
            },
        );
    }

    private function fixtures(): string
    {
        $from = $this->args['web-fixtures'] ?? getenv('SURFACE_WEB_FIXTURES');
        foreach (['laravel', 'symfony'] as $name) {
            if (!$from || !is_file("$from/$name/vendor/autoload.php")) {
                throw new AcceptanceBlocked('Prepare Laravel and Symfony and supply --web-fixtures');
            }
            if (!is_dir("$this->work/frameworks/$name")) {
                copyTree("$from/$name", "$this->work/frameworks/$name");
            }
        }
        return "$this->work/frameworks";
    }

    private function linux(string $name): void
    {
        $tests = __DIR__;
        $browser = isset($this->env['SURFACE_TEST_XVFB'])
            ? ['WEBKIT_DISABLE_DMABUF_RENDERER' => '1', 'GSK_RENDERER' => 'cairo']
            : [];
        switch ($name) {
            case 'cli':
                $this->test('cli', ['bash', "$tests/cli.sh", $this->cli], env: ['SURFACE_TEST_CORE' => '1']);
                foreach ([
                    'packages' => 'local-plugins',
                    'versions' => 'local-version-guard',
                    'runtime' => 'linux-runtime',
                ] as $key => $script) {
                    $this->test("cli-$key", [PHP_BINARY, "$tests/$script.php", $this->cli]);
                }
                break;
            case 'pairing':
                $this->pairing();
                break;
            case 'studio':
                $this->test('studio', [
                    PHP_BINARY,
                    "$tests/studio-browser.php",
                    "$this->out/studio",
                    $this->args['release'] . '/start-studio.sh',
                ]);
                break;
            case 'native':
                foreach (['contracts', 'sizing', 'reload', 'main', 'finance'] as $case) {
                    $env = $case === 'main' ? [] : ['SURFACE_' . strtoupper($case) . '_ONLY' => '1'];
                    $this->test("native-$case", [PHP_BINARY, "$tests/gui.php", "$this->out/native-$case"], env: $env);
                }
                $this->test('native-idle', [PHP_BINARY, "$tests/linux-idle.php", "$this->out/native-idle"]);
                break;
            case 'web':
                foreach (['web', 'hybrid'] as $case) {
                    $this->test(
                        $case,
                        [PHP_BINARY, "$tests/web-gui.php", ...($case === 'hybrid' ? ['--hybrid'] : [])],
                        env: $browser + ['SURFACE_WEB_EVIDENCE' => "$this->out/$case"],
                    );
                }
                $this->test('web-plugins', [
                    PHP_BINARY,
                    "$tests/web-plugins.php",
                    $this->cli,
                    "$this->out/web-plugins",
                ]);
                break;
            case 'frameworks':
                $this->test($name, function () use ($tests, $browser) {
                    $env = [
                        'SURFACE_WEB_FIXTURES' => $this->fixtures(),
                        'SURFACE_WEB_EVIDENCE' => "$this->out/frameworks",
                    ];
                    $sdk = $this->session->sdk;
                    $this->command(
                        'frameworks-http',
                        [PHP_BINARY, "$tests/web-frameworks/verify.php"],
                        $env + ['PHP_BIN' => "$sdk/php.bin", 'LD_LIBRARY_PATH' => "$sdk/lib"],
                    );
                    $this->command('frameworks-ui', [PHP_BINARY, "$tests/web-frameworks/gui.php"], $env + $browser);
                });
                break;
            case 'plugins':
                $actions = array_intersect(
                    $this->public,
                    explode(
                        ' ',
                        'background-tasks ble calendar camera clipboard contacts device force-update location native-maps network notifications qr-scanner share shortcuts text-to-speech',
                    ),
                );
                foreach ([
                    'actions' => [
                        $actions,
                        'linux-actions',
                        $this->cli,
                        "$this->out/actions",
                        ...profileOptions('--package', $actions),
                    ],
                    'biometrics' => [['biometrics'], 'biometrics', $this->cli, '--timeout'],
                    'storage' => [['secure-storage'], 'secure-storage', $this->cli],
                    'documents' => [
                        ['files', 'share', 'screenshots', 'haptics'],
                        'linux-documents',
                        '--build',
                        "$this->out/documents",
                    ],
                    'portals' => [
                        ['location', 'screenshots'],
                        'linux-portals',
                        $this->cli,
                        "$this->out/portals",
                        '--timeout',
                    ],
                    'nsh' => [PROFILE_NSH, 'gui', "$this->out/nsh"],
                    'photos' => [['photos'], 'linux-photos', "$this->out/photos"],
                    'speech' => [['speech'], 'linux-speech', "$this->out/speech"],
                    'push' => [['push'], 'linux-push', "$this->out/push"],
                ] as $key => $row) {
                    [$packages, $script] = $row;
                    if (array_intersect($this->public, $packages)) {
                        $env = $key === 'nsh'
                            ? ['SURFACE_PLUGINS_ONLY' => '1', 'SURFACE_TEST_PLUGIN_BUNDLE' => '1']
                            : [];
                        $mock = in_array($key, ['actions', 'biometrics', 'portals', 'speech', 'push'], true);
                        $this->test(
                            $key,
                            [PHP_BINARY, "$tests/$script.php", ...array_slice($row, 2)],
                            $packages,
                            $mock ? 'runtime/mock' : 'runtime',
                            $env,
                        );
                    }
                }
                foreach (array_intersect($this->public, ['admob', 'nfc', 'permissions', 'haptics']) as $slug) {
                    $this->test(
                        "linux-$slug",
                        fn() => throw new AcceptanceNA('No supported Linux operation'),
                        [$slug],
                        'analysis',
                    );
                }
        }
    }

    private function pairing(): void
    {
        $sdk = $this->session->sdk;
        $autoload = "$sdk/sdk/autoload.php";
        $this->test('preview-protocol', [PHP_BINARY, __DIR__ . '/preview-protocol.php', $this->cli]);
        foreach (['builtin', 'standalone'] as $name) {
            $this->test(
                "preview-$name",
                function () use ($sdk, $name, $autoload) {
                    $extra = [];
                    if ($name === 'standalone') {
                        $project = "$this->work/Launcher";
                        $this->session->command([$this->cli, 'new', $project]);
                        $this->session->command([$this->cli, 'plugin', 'add', 'dev-client'], $project);
                        [$folder, $entry] = $this->session->catalog['surfacephp/dev-client'];
                        $file = "dev-client-$entry->version.zip";
                        $archive = "$project/.surface/local/packages/$file";
                        ensure(
                            $folder === $this->args['release'] . '/catalog'
                            && hash_file('sha256', $archive) === $entry->sha256
                            && hash_file('sha256', "$folder/packages/$file") === $entry->sha256,
                            'Launcher archive mismatch',
                        );
                        foreach (['composer.lock', 'vendor/composer/installed.json'] as $manifest) {
                            $rows = readJson("$project/$manifest")->packages;
                            ensure(
                                count($rows) === 1
                                && $rows[0]->name === 'surfacephp/dev-client'
                                && $rows[0]->version === $entry->version,
                                'Unexpected launcher installation',
                            );
                        }
                        $path = "$project/vendor/surfacephp/dev-client/src/DevClient.php";
                        ensure(
                            !is_link($path)
                            && file_get_contents($path) === apkFile($archive)->getFromName('src/DevClient.php'),
                            'Changed launcher',
                        );
                        $this->session->current['launcher'] = $entry;
                        $extra[] = $path;
                    }
                    $this->command("$name-codes", [
                        PHP_BINARY,
                        __DIR__ . '/launcher-pairing.php',
                        $autoload,
                        ...$extra,
                    ]);
                    $this->command("$name-connection", [PHP_BINARY, __DIR__ . '/dev-client.php', $sdk, ...$extra]);
                },
                level: 'runtime/mock',
            );
        }
        $this->test(
            'go-launcher',
            function () use ($autoload) {
                $src = ROOT . '/apps/surface-go';
                $go = readJson("$src/composer.json");
                $pins = [];
                foreach ($this->session->catalog as $name => [$folder, $entry]) {
                    if (
                        $folder === $this->args['release'] . '/catalog'
                        && !in_array($name, ['surfacephp/dev-client', 'surfacephp/admob'], true)
                    ) {
                        $pins[$name] = $entry->version;
                    }
                }
                ensure(
                    count($pins) === 33
                    && (array) $go->require == (['php' => '^8.4.1'] + $pins)
                    && $go->provide->{'surfacephp/surface'} === $this->session->report['version'],
                    'Go package mismatch',
                );
                $project = "$this->work/Go";
                $this->session->current['installation'] = $this->session->prepare($project, array_map(
                    'basename',
                    array_keys($pins),
                ));
                directory("$project/tests");
                foreach (['app.php', 'Servers.php', 'tests/launcher.php'] as $file) {
                    copy("$src/$file", "$project/$file");
                    $this->session->current['goSources'][$file] = hash_file('sha256', "$project/$file");
                }
                $this->command(
                    'go-launcher',
                    [PHP_BINARY, "$project/tests/launcher.php"],
                    ['SURFACE_AUTOLOAD' => $autoload],
                );
            },
            level: 'runtime/mock',
        );
    }

    private function emulator(string $key, array $args, array $env = [], int $timeout = 2400): void
    {
        $this->command(
            $key,
            ['bash', __DIR__ . '/run-android-emulator.sh', ...$args],
            $env
            + [
                'SURFACE_ANDROID_TEST_WORK' => "$this->work/avd-$key",
                'SURFACE_ANDROID_TEST_ARTIFACTS' => "$this->out/$key",
            ],
            $timeout,
        );
    }

    private function nativeApps(string $profile): void
    {
        $prefix = "android-$profile";
        $apps = "$this->work/$prefix";
        $provider = "$apps-provider.apk";
        $groups = [
            'device' => ['device'],
            'plugins' => explode(
                ' ',
                'background-tasks ble device force-update nfc screenshots shortcuts text-to-speech',
            ),
            'intents' => ['contacts', 'calendar', 'speech', 'push', 'photos'],
            'providers' => ['contacts', 'calendar'],
            'checks' => explode(
                ' ',
                'camera permissions biometrics location haptics qr-scanner share native-maps force-update shortcuts background-tasks ble nfc',
            ),
            'extensions' => ['files', 'haptics', 'screenshots', 'share'],
            'storage' => ['secure-storage'],
            'admob' => ['admob'],
            'biometrics' => ['biometrics'],
            'features' => PROFILE_NSH,
            'actions' => explode(
                ' ',
                'background-tasks ble camera clipboard force-update location native-maps network nfc notifications permissions qr-scanner share shortcuts text-to-speech',
            ),
            'scan' => ['qr-scanner'],
            'radio' => ['ble'],
        ];
        $names = ['counter', 'native', 'todo', 'accessibility', 'window', 'adaptive'];
        if ($profile === 'plugins') {
            $names = array_keys(array_filter($groups, fn($group) => array_intersect($group, $this->public)));
            if ($this->public && !$this->args['package']) {
                $names[] = 'go';
            }
        }
        if (!$names) {
            return;
        }
        $wanted = array_unique(array_map(
            fn($k) => ['accessibility' => 'window', 'providers' => 'intents', 'scan' => 'actions'][$k] ?? $k,
            $names,
        ));
        sort($wanted);
        if (!$this->test(
            "$prefix-build",
            function () use ($names, $prefix, $provider, $apps, $wanted) {
                if (array_intersect($names, ['features', 'actions', 'scan', 'providers', 'checks', 'extensions'])) {
                    $this->command("$prefix-provider", ['bash', __DIR__ . '/android-provider/build.sh', $provider]);
                }
                $this->command(
                    "$prefix-build",
                    [PHP_BINARY, __DIR__ . '/android-apps.php', $this->cli, $apps, ...profileOptions('--app', $wanted)],
                    timeout: 720 * count($wanted),
                );
                copy("$apps/results.json", "$this->out/$prefix-build.json");
                $this->session->current['manifestSha256'] = hash_file('sha256', "$apps/results.json");
                if (isset($this->args['keep-apks'])) {
                    directory("$this->out/$prefix-build");
                    foreach ([
                        "$apps/results.json",
                        ...glob("$apps/*.apk"),
                        ...(is_file($provider) ? [$provider] : []),
                    ] as $file) {
                        copy($file, "$this->out/$prefix-build/" . basename($file));
                    }
                }
            },
            level: 'build',
        )) {
            return;
        }
        $isolated = ['features', 'actions', 'scan'];
        $batches = ['main' => array_diff($names, ['radio', ...$isolated])];
        foreach (array_intersect($isolated, $names) as $case) {
            $batches[$case] = [$case];
        }
        foreach (array_filter($batches) as $label => $batch) {
            $key = "$prefix-$label";
            $packages = array_unique(array_merge(...array_values(array_intersect_key($groups, array_flip($batch)))));
            $this->test(
                $key,
                function () use ($key, $label, $apps, $provider, $batch) {
                    $env = $label === 'main' ? [] : ['SURFACE_ANDROID_SMALL_DISPLAY' => '1'];
                    if ($label === 'scan') {
                        $env['SURFACE_ANDROID_CAMERA_IMAGE'] = "$this->work/camera.png";
                        $this->command('android-qr', [
                            PHP_BINARY,
                            __DIR__ . '/android-qr.php',
                            "$this->work/camera.png",
                        ]);
                    }
                    $this->emulator(
                        $key,
                        [
                            'suite',
                            PHP_BINARY,
                            __DIR__ . '/android-native-suite.php',
                            $apps,
                            "$this->out/$key",
                            ...(is_file($provider) ? ['--provider', $provider] : []),
                            ...profileOptions('--case', $batch),
                        ],
                        $env,
                        480 * (count($batch) + 1),
                    );
                },
                $packages,
                'emulator',
            );
        }
        if (in_array('radio', $names, true)) {
            $this->test(
                'android-ble',
                fn() => $this->emulator('android-ble', ['ble', "$apps/radio.apk"]),
                ['ble'],
                'emulator',
            );
        }
    }

    private function android(string $profile): void
    {
        if (in_array($profile, ['native', 'plugins'], true)) {
            $this->nativeApps($profile);
        } elseif ($profile === 'jvm') {
            $this->jvm();
        } elseif ($profile === 'pairing') {
            $this->test(
                'pairing',
                [
                    PHP_BINARY,
                    __DIR__ . '/android-pairing-suite.php',
                    $this->cli,
                    $this->args['release'] . '/android',
                    "$this->out/pairing",
                ],
                level: 'emulator',
                timeout: 2400,
            );
        } elseif ($profile === 'third-party') {
            $apps = "$this->work/third-party";
            if ($this->test(
                'third-build',
                [PHP_BINARY, __DIR__ . '/third-party.php', $this->cli, $apps, '--source', realpath(ROOT)],
                level: 'build',
                timeout: 950,
            )) {
                copy("$apps/build.json", "$this->out/third-build.json");
                $this->test(
                    'third-ui',
                    fn() => $this->emulator('third-ui', [
                        'suite',
                        PHP_BINARY,
                        __DIR__ . '/android-native-suite.php',
                        $apps,
                        "$this->out/third-ui",
                        '--case',
                        'third',
                    ]),
                    level: 'emulator',
                );
                $this->test(
                    'third-preview',
                    [
                        PHP_BINARY,
                        __DIR__ . '/android-pairing-suite.php',
                        $this->cli,
                        $apps,
                        "$this->out/third-preview",
                        '--client',
                        'third-dev',
                        '--method',
                        'manual',
                    ],
                    level: 'emulator',
                    timeout: 850,
                );
            }
        } else {
            $key = "android-$profile";
            $this->test(
                $key,
                function () use ($profile, $key) {
                    $apps = "$this->work/$key";
                    $names = $profile === 'web' ? ['webplain'] : ['laravel', 'symfony'];
                    $this->command(
                        "$key-build",
                        [
                            PHP_BINARY,
                            __DIR__ . '/android-web-apps.php',
                            $this->cli,
                            $apps,
                            ...($profile === 'frameworks' ? ['--fixtures', $this->fixtures()] : []),
                            ...profileOptions('--app', $names),
                        ],
                        timeout: 720,
                    );
                    $path = "$this->out/$key-build.json";
                    copy("$apps/results.json", $path);
                    $this->session->current['manifestSha256'] = hash_file('sha256', $path);
                    $this->emulator($key, [
                        'suite',
                        'bash',
                        __DIR__ . '/android-web-suite.sh',
                        "$this->out/$key",
                        ...array_map(fn($name) => "$name=$apps/$name.apk", $names),
                    ]);
                    $cases = readJson($path)->cases;
                    foreach ($names as $name) {
                        $item = readJson("$this->out/$key/$name/installed.json");
                        ensure(
                            $item->versionPinned
                            && array_all(
                                ['apkSha256', 'id', 'versionName', 'versionCode'],
                                fn($field) => $item->$field === $cases->$name->$field,
                            ),
                            "Wrong WebView installation: $name",
                        );
                    }
                },
                level: 'emulator',
            );
        }
    }

    private function jvm(): void
    {
        require_once __DIR__ . '/jvm-fixtures.php';
        foreach (['plugins' => JVM_PLUGINS, 'admob' => ['admob']] as $kind => $group) {
            if (!array_intersect($group, $this->public)) {
                continue;
            }
            $name = "jvm-$kind";
            $this->test(
                $name,
                function () use ($name, $kind, $group) {
                    $main = $kind === 'plugins';
                    $args = [];
                    if ($main) {
                        $sdk = $this->env['ANDROID_HOME'] ?? $this->env['ANDROID_SDK_ROOT'] ?? '';
                        $jar = $this->args['android-json'] ?? getenv('SURFACE_ANDROID_JSON_JAR');
                        if (!is_file("$sdk/platforms/android-36/android.jar") || !$jar || !is_file($jar)) {
                            throw new AcceptanceBlocked('Supply API 36 and --android-json');
                        }
                        $zxing = $this->session->sdk . '/android/zxing-core-3.5.3.jar';
                        $args = [$jar, '--sdk', $sdk, '--zxing', $zxing];
                    }
                    $app = "$this->work/$name";
                    $row = &$this->session->current;
                    $row['installation'] = $this->session->prepare($app, $group);
                    $root = "$app/vendor/surfacephp";
                    $script = __DIR__ . ($main ? '/android-callbacks.php' : '/admob-callbacks.php');
                    $test = __DIR__ . ($main ? '/AndroidCallbacks.java' : '/AdMobCallbacks.java');
                    $inputs = [$script, $test, ROOT . '/platform/android/SurfacePlugin.java'];
                    foreach ($group as $slug) {
                        $files = preg_grep('/\.java$/D', iterator_to_array(filesIn("$root/$slug/android")));
                        ensure($files !== [], "No Java sources: $slug");
                        array_push($inputs, ...array_values($files));
                    }
                    $this->command($name, [PHP_BINARY, $script, ...$args, '--source', $root]);
                    $log = file_get_contents("$this->out/$name.log");
                    foreach ($inputs as $file) {
                        ensure(
                            in_array(basename($file) . ' ' . hash_file('sha256', $file), explode("\n", $log), true),
                            "Unverified source: $file",
                        );
                    }
                    if ($main) {
                        $row += [
                            'androidJsonSha256' => hash_file('sha256', $jar),
                            'zxingSha256' => hash_file('sha256', $zxing),
                        ];
                        $row += jvmCounts($log, file_get_contents($test));
                    } else {
                        ensure(
                            str_contains(
                                $log,
                                '34 AdMob operations, exactly one completion each, no pending deadlines',
                            ),
                            'Missing AdMob completions',
                        );
                        $row += ['calls' => 34, 'completions' => 34];
                    }
                },
                $group,
                'unit/mock',
            );
        }
    }

    private function apple(): void
    {
        $this->test(
            'apple-privacy',
            [PHP_BINARY, __DIR__ . '/apple-privacy.php', '--php-sdk', $this->session->sdk . '/sdk'],
            level: 'unit/mock',
        );
        if (in_array('ios', $this->args['platform'], true)) {
            $this->test('ios-builder', [PHP_BINARY, __DIR__ . '/ios-builder.php'], level: 'build');
        }
        foreach (array_intersect(['ios', 'macos'], $this->args['platform']) as $target) {
            $folder = __DIR__ . '/apple-mocks' . ($target === 'macos' ? '/macos' : '');
            $packages = array_values(array_intersect($this->public, array_map(fn($file) => basename(
                $file,
                '.m',
            ), glob("$folder/*.m"))));
            foreach ($target === 'ios' ? ['ios-bridge', 'ios-callbacks'] : ['macos-callbacks'] as $name) {
                $bridge = $name === 'ios-bridge';
                $this->test(
                    $name,
                    function () use ($target, $name, $packages, $bridge) {
                        if (!isset($this->args['objc-prefix']) || !$bridge && !$packages) {
                            throw new AcceptanceBlocked('Supply --objc-prefix and select Apple callbacks');
                        }
                        $path = "$this->out/$name.json";
                        $flags = ['--bridge'];
                        if (!$bridge) {
                            $app = "$this->work/$name";
                            $this->session->current['installation'] = $this->session->prepare($app, $packages);
                            $flags = [
                                '--target',
                                $target,
                                '--plugins',
                                "$app/vendor/surfacephp",
                                ...profileOptions('--package', $packages),
                            ];
                        }
                        $this->command($name, [
                            PHP_BINARY,
                            __DIR__ . '/apple-callbacks.php',
                            ...$flags,
                            '--prefix',
                            $this->args['objc-prefix'],
                            '--report',
                            $path,
                        ]);
                        $this->session->current['reportSha256'] = hash_file('sha256', $path);
                    },
                    $bridge ? [] : $packages,
                    'unit/mock',
                );
            }
        }
    }

    private function windows(): void
    {
        $work = "$this->work/windows";
        if (
            $this->test(
                'windows-install',
                [
                    'pwsh',
                    '-NoProfile',
                    '-File',
                    __DIR__ . '/windows-kit.ps1',
                    '-Release',
                    $this->args['release'],
                    '-Work',
                    $work,
                ],
                level: 'build',
            )
            && isset($this->args['wine-php'])
        ) {
            $this->test(
                'wine',
                function () use ($work) {
                    if (!isset($this->args['assets'])) {
                        throw new AcceptanceBlocked('Supply --assets for Wine');
                    }
                    $this->command(
                        'wine',
                        [
                            PHP_BINARY,
                            __DIR__ . '/windows-wine.php',
                            $this->args['wine-php'],
                            "$this->out/wine",
                            '--assets',
                            $this->args['assets'],
                            '--sdk',
                            "$work/SDK А",
                            '--release',
                            $this->args['release'],
                            '--portable',
                            ...(isset($this->args['wine-redist']) ? ['--redist', $this->args['wine-redist']] : []),
                        ],
                        timeout: 2400,
                    );
                },
                level: 'compatibility',
            );
        }
    }

    private function additional(): void
    {
        $packages = array_values(array_diff(array_keys($this->session->report['selection']), $this->public));
        $this->test(
            'additional',
            function () use ($packages) {
                if (!$packages || !is_file($this->args['extra-suite'])) {
                    throw new AcceptanceBlocked('Missing supplemental packages or suite');
                }
                $apple = [];
                if (array_intersect($this->args['platform'], ['macos', 'ios'])) {
                    $project = "$this->work/additional-apple";
                    $this->session->current['installation'] = $this->session->prepare($project, $packages);
                    $apple = ['--installed', "$project/vendor/surfacephp"];
                    if (isset($this->args['objc-prefix'])) {
                        array_push($apple, '--objc-prefix', $this->args['objc-prefix']);
                    }
                }
                $path = "$this->out/additional/results.json";
                $failed = null;
                try {
                    $this->command(
                        'additional',
                        [
                            PHP_BINARY,
                            $this->args['extra-suite'],
                            $this->cli,
                            $this->args['catalog'],
                            dirname($path),
                            ...profileOptions('--platform', $this->args['platform']),
                            ...$apple,
                            ...profileOptions('--package', $packages),
                        ],
                        timeout: 14400,
                    );
                } catch (RuntimeException $error) {
                    if (
                        !is_file($path)
                        || array_filter(array_column($this->session->current['commands'], 'interrupted'))
                    ) {
                        throw $error;
                    }
                    $failed = $error;
                }
                $cases = (array) readJson($path)->cases;
                $counts = array_count_values(array_column($cases, 'status'));
                $this->session->current += ['counts' => $counts, 'reportSha256' => hash_file('sha256', $path)];
                ensure(
                    $cases
                    && array_sum($counts) === count($cases)
                    && !array_diff(array_keys($counts), ['PASS', 'BLOCKED', 'N/A'])
                    && !array_diff($packages, array_merge(...array_column($cases, 'packages'))),
                    'Incomplete or failed supplemental tests',
                );
                foreach ($cases as $name => $row) {
                    if ($row->status === 'BLOCKED') {
                        throw new AcceptanceBlocked($row->reason ?? $name);
                    }
                }
                if ($failed) {
                    throw $failed;
                }
                if (($counts['PASS'] ?? 0) === 0) {
                    throw new AcceptanceNA('No applicable supplemental tests');
                }
            },
            $packages,
            'integration',
        );
    }

    public function run(): void
    {
        foreach ($this->args['profile'] as $name) {
            $before = count($this->session->report['tests']);
            if (in_array($name, ['apple', 'windows', 'additional'], true)) {
                $this->$name();
            } else {
                foreach (array_intersect(PROFILE_TARGETS[$name], $this->args['platform']) as $target) {
                    $this->$target($name);
                }
            }
            if ($before === count($this->session->report['tests'])) {
                $this->test(
                    $name,
                    fn() => throw new AcceptanceBlocked('No matching functional tests'),
                    level: 'analysis',
                );
            }
        }
    }
}

function jvmCounts(string $log, string $source): array
{
    preg_match_all('/^\s*scenario\("([^"]+)"/m', $source, $names);
    preg_match_all('/^PASS (.+)$/m', $log, $passed);
    preg_match_all('/^(\d+) calls, (\d+) completions, (\d+) failed scenarios$/m', $log, $totals, PREG_SET_ORDER);
    ensure(
        $names[1]
        && array_unique($names[1]) === $names[1]
        && $passed[1] === $names[1]
        && count($totals) === 1
        && !preg_match('/^FAIL /m', $log),
        'Incomplete JVM scenarios',
    );
    [, $calls, $completions, $failed] = array_map('intval', $totals[0]);
    ensure($calls > 0 && $calls === $completions && $failed === 0, 'Lost or duplicate JVM completion');
    return compact('calls', 'completions') + ['scenarios' => count($names[1])];
}

function runProfiles(Acceptance $session): void
{
    new Profiles($session)->run();
}

<?php

declare(strict_types=1);

require __DIR__ . '/process.php';

function goApi(string $project, string $work): void
{
    $script = <<<'PHP'
        require 'src/Json.php';
        require 'src/Native.php';
        require 'src/NativeRequest.php';
        require getenv('GO_AUTOLOAD');
        function surface_native_call($plugin, $op, $payload) {
            return json_encode(['ok' => true, 'value' => [$plugin, $op, json_decode($payload, true)]]);
        }
        require 'tests/runtime/ios-go/plugins.php';
        if (!Surface\NativeRequest::tick() || Surface\NativeRequest::hasPending()) exit(2);
        PHP;
    testProcess([PHP_BINARY, '-r', $script], 20, ROOT, array_replace(getenv(), [
        'SURFACE_DATA_DIR' => $work,
        'GO_AUTOLOAD' => "$project/vendor/autoload.php",
    ]));
    $methods = [
        'device' => 'info',
        'camera' => 'isAvailable',
        'biometrics' => 'isAvailable',
        'permissions' => 'status',
        'network' => 'status',
        'force_update' => 'check',
        'ble' => 'state',
        'nfc' => 'available',
        'text_to_speech' => 'isSpeaking',
        'screenshots' => 'isProtected',
        'background_tasks' => 'drain',
        'shortcuts' => 'ids',
    ];
    $payload = ['permissions' => ['permission' => 'camera'], 'force_update' => ['minimum' => 1]];
    foreach (file("$work/plugins.jsonl") as $row) {
        [$name, $class, $method, $args] = json_decode($row, true, flags: JSON_THROW_ON_ERROR);
        $slug = str_replace('_', '', ucwords($name, '_'));
        ensure(
            $class === "Surface\\$slug\\$slug"
            && $methods[$name] === $method
            && $args === [$name, $method, $payload[$name] ?? []],
            "Different plugin call: $name",
        );
        unset($methods[$name]);
    }
    ensure(!$methods, 'Missing plugin calls');
    echo "PASS 12 PHP plugin methods with simulated native transport\n";
}

$options = options(['composer-phar']);
$work = temporary(sys_get_temp_dir(), 'go-test-');
try {
    $src = "$work/Go Ω";
    directory($src);
    $go = ROOT . '/apps/surface-go';
    foreach (['prepare.php', 'composer.json', 'composer.lock', 'Servers.php', 'app.php'] as $name) {
        copy("$go/$name", "$src/$name");
    }
    copyTree("$go/branding", "$src/branding");
    $dest = "$work/prepared app";
    $env = array_replace(getenv(), [
        'SURFACE_SOURCE_ROOT' => realpath(ROOT),
        'COMPOSER_DISABLE_NETWORK' => '1',
        'HOME' => $work,
        'COMPOSER_VENDOR_DIR' => "$work/outside",
    ]);
    $cmd = [PHP_BINARY, "$src/prepare.php", $dest];
    if (isset($options['composer-phar'])) {
        $cmd = [...$cmd, '--composer-phar', realpath($options['composer-phar'])];
    }
    $invoke = static function ($label, $error = null) use ($cmd, $work, $env): void {
        [$code, $out, $err] = testProcess($cmd, 60, $work, $env, false);
        $log = $out . $err;
        ensure(
            ($error === null ? $code === 0 : $code !== 0)
            && str_contains($log, $error ?? 'Prepared 33 local packages')
            && !file_exists("$work/outside")
            && !glob("$work/.go-*"),
            "$label: " . substr($log, -500),
        );
        echo "PASS $label\n";
    };
    mkdir($dest);
    file_put_contents("$dest/keep", 'original');
    $invoke('occupied directory', 'Choose a new build directory');
    ensure(file_get_contents("$dest/keep") === 'original', 'Changed original target');
    removeTree($dest);
    symlink("$work/absent", $dest);
    $invoke('dangling link', 'Choose a new build directory');
    unlink($dest);
    foreach ([
        ['wrong version', fn($p) => $p->version = '99.0.0', 'Unexpected package'],
        ['non-local path', fn($p) => $p->dist->url = '../missing', 'Expected local mirror'],
        [
            'stale registration',
            fn($p) => $p->extra->surfacephp->android->class = 'org.example.OldClass',
            'Stale Go metadata',
        ],
        ['symlink override', fn($p) => $p->{'transport-options'}->symlink = true, 'Expected local mirror'],
    ] as [$label, $edit, $error]) {
        $lock = readJson("$go/composer.lock");
        $edit($lock->packages[0]);
        writeJson("$src/composer.lock", $lock);
        $invoke($label, $error);
        ensure(!file_exists($dest) && !is_link($dest), 'Invalid lock published a project');
    }
    copy("$go/composer.lock", "$src/composer.lock");
    $invoke('offline mirror');
    $mirrors = "$dest/vendor/surfacephp";
    ensure(
        count(array_diff(scandir($mirrors), ['.', '..'])) === 33 && !file_exists("$mirrors/admob"),
        'Unexpected package set',
    );
    goApi($dest, $work);
    foreach (new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dest, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    ) as $item) {
        ensure(
            !$item->isLink() && !in_array($item->getFilename(), ['.git', 'target', '.surface'], true),
            'Cache or link copied',
        );
    }
} finally {
    removeTree($work);
}

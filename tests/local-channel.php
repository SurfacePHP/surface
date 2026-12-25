<?php

declare(strict_types=1);

require __DIR__ . '/support.php';

function rejects(array $args, string $expected): void
{
    $process = proc_open($args, [STDIN, STDOUT, ['pipe', 'w']], $pipes);
    $message = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    ensure(proc_close($process) !== 0 && str_contains($message, $expected), "Expected '$expected': $message");
}

function packageFixture(string $dir, string $version, ?string $omit = null, ?string $extra = null): void
{
    $zip = new ZipArchive();
    $file = "$dir/surface-sdk-linux-x64.zip";
    ensure($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'Cannot open fixture');
    $files = [
        'surface',
        'surface.bin',
        'surface-core.bin',
        'surface-web.bin',
        'php.bin',
        'lib/libphp.so',
        'sdk-version',
        'sdk/autoload.php',
        'sdk/vendor/autoload.php',
        'cli.php',
        'plugins.php',
        'update-sdk.php',
        'templates/app.php',
        'templates/composer.json',
    ];
    if ($extra !== null) {
        $files[] = $extra;
    }
    foreach ($files as $path) {
        if ($path !== $omit) {
            $zip->addFromString($path, "$version\n");
            $zip->setExternalAttributesName($path, ZipArchive::OPSYS_UNIX, 0100755 << 16);
        }
    }
    ensure($zip->close(), 'Cannot save fixture');
    $hash = hash_file('sha256', $file);
    file_put_contents("$dir/install-linux-x64.txt", "$version $hash\n");
    writeJson("$dir/release-index.json", [
        'schema' => 1,
        'releases' => [[
            'version' => $version,
            'artifacts' => ['linux-x64' => ['url' => basename($file), 'sha256' => $hash]],
        ]],
    ]);
}

$home = workspace('install');
$folder = "$home/Пакеты 100% #1";
$sdk = "$home/Local SDK";
$state = "$home/studio.db";
mkdir($folder);
putenv("HOME=$home");
putenv("SURFACE_INSTALL_DIR=$sdk");
putenv('SURFACE_RELEASE_INDEX');
putenv('SURFACE_RELEASE_BASE');
$install = ['sh', ROOT . '/installer/install.sh', '--from', $folder];
$update = [PHP_BINARY, ROOT . '/scripts/update-sdk.php', '--sdk', $sdk];
$current = '1.0.0-rc.1';
$next = '1.0.0-rc.2';
file_put_contents($state, 'retained');
packageFixture($folder, $current);
run($install);
rejects($install, 'already exists');
$assertWorking = static function (string $version) use ($home, $state, $sdk): void {
    clearstatcache();
    ensure(file_get_contents($state) === 'retained', 'User data changed');
    ensure(is_executable("$sdk/php.bin") && trim(file_get_contents("$sdk/sdk-version")) === $version, 'Broken SDK');
    ensure(!glob("$home/.surface-update-*") && !glob("$home/.surface-install.*"), 'Abandoned staging files');
};
$assertWorking($current);
packageFixture($folder, $next, 'php.bin');
rejects($update, 'php.bin');
$assertWorking($current);
packageFixture($folder, $next, null, 'nested/../unexpected');
rejects($update, 'Unsafe archive path');
$assertWorking($current);
packageFixture($folder, $next);
file_put_contents("$folder/surface-sdk-linux-x64.zip", 'damaged', FILE_APPEND);
rejects($update, 'SHA-256 mismatch');
$assertWorking($current);
putenv("SURFACE_INSTALL_DIR=$home/reinstall");
rejects($install, 'SHA-256 mismatch');
ensure(!file_exists("$home/reinstall"), 'Corrupt installation survived');
packageFixture($folder, $next);
$lock = fopen("$home/.Local SDK.studio-lock", 'c');
ensure(flock($lock, LOCK_SH), 'Cannot simulate Studio');
rejects($update, 'Stop Surface Studio');
fclose($lock);
run([...$update, '--check']);
$assertWorking($current);
run($update);
$assertWorking($next);
run([...$update, '--rollback']);
$assertWorking($current);
run([...$update, '--rollback']);
$assertWorking($next);
run($install);
ensure(trim(file_get_contents("$home/reinstall/sdk-version")) === $next, 'Fresh reinstall failed');
echo "Local channel: spaces, Unicode, integrity, busy Studio, rollback and reinstall passed\n";

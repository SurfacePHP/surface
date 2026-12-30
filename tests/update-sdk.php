<?php

declare(strict_types=1);

require __DIR__ . '/support.php';
$dir = workspace('update');
$sdk = "$dir/sdk";
$layout = static function (string $path, string $version): void {
    mkdir($path);
    mkdir("$path/templates");
    foreach ([
        'surface',
        'surface.bin',
        'sdk-version',
        'php.bin',
        'cli.php',
        'update-sdk.php',
        'plugins.php',
        'templates/app.php',
        'templates/composer.json',
    ] as $name) {
        file_put_contents("$path/$name", "$version\n");
        chmod("$path/$name", 0755);
    }
};
$layout($sdk, '0.8.1');
foreach (['0.9.9', '1.0.0', '1.1.0-beta.1', '1.1.0-beta.2'] as $version) {
    $layout("$dir/$version", $version);
    $archive = new PharData("$dir/$version.tar");
    foreach (filesIn("$dir/$version") as $name => $path) {
        $archive->addFile($path, "sdk/$name");
    }
    $archive->compress(Phar::GZ);
    $releases[] = [
        'version' => $version,
        'artifacts' => ['linux-x64' => [
            'url' => "$version.tar.gz",
            'sha256' => hash_file('sha256', "$dir/$version.tar.gz"),
        ]],
    ];
}
$index = "$dir/releases.json";
putenv("SURFACE_RELEASE_INDEX=$index");
writeJson($index, ['schema' => 1, 'releases' => $releases]);
$command = [PHP_BINARY, ROOT . '/scripts/update-sdk.php', '--sdk', $sdk];
$refuse = static function (string $version, string $action = '1.0.0') use ($command, $sdk): void {
    $proc = proc_open([...$command, $action], [STDIN, STDOUT, ['pipe', 'w']], $pipes);
    $message = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    ensure(
        proc_close($proc) !== 0
        && str_contains($message, 'Integration builds are for isolated tests only')
        && trim(file_get_contents("$sdk/sdk-version")) === $version,
        'Accepted integration upgrade or changed the installed SDK',
    );
};
$other = str_repeat('a', 40);
writeJson($index, ['schema' => 1, 'releases' => $releases, 'integration' => $other]);
$refuse('0.8.1');
writeJson($index, ['schema' => 1, 'releases' => $releases]);
file_put_contents("$sdk/integration-commit", "$other\n");
$refuse('0.8.1');
unlink("$sdk/integration-commit");
foreach ([
    ['--check',      '0.8.1'],
    ['0.9.9',        '0.9.9'],
    [null,           '1.0.0'],
    ['--rollback',   '0.9.9'],
    ['1.1.0-beta.1', '1.1.0-beta.1'],
    [null,           '1.1.0-beta.2'],
    ['0.9.9',        '0.9.9'],
] as [$action, $expected]) {
    run($action ? [...$command, $action] : $command);
    ensure(trim(file_get_contents("$sdk/sdk-version")) === $expected, 'Unexpected installed version');
}
foreach ([$sdk, "$dir/.sdk.previous"] as $root) {
    file_put_contents("$root/integration-commit", "$other\n");
    $refuse('0.9.9', '--rollback');
    ensure(
        trim(file_get_contents("$dir/.sdk.previous/sdk-version")) === '1.1.0-beta.2'
        && !file_exists("$dir/.sdk.update-lock"),
        'Rejected rollback changed the backup or left the SDK locked',
    );
    unlink("$root/integration-commit");
}
$marked = new ZipArchive();
ensure($marked->open("$dir/integration.zip", ZipArchive::CREATE) === true, 'Missing test ZIP');
foreach (filesIn("$dir/1.0.0") as $name => $file) {
    $marked->addFile($file, $name);
    $marked->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100755 << 16);
}
$marked->addFromString('integration-commit', "$other\n");
ensure($marked->close(), 'Cannot write test ZIP');
$trial = $releases;
$trial[1]['artifacts']['linux-x64'] = [
    'url' => 'integration.zip',
    'sha256' => hash_file('sha256', "$dir/integration.zip"),
];
writeJson($index, ['schema' => 1, 'releases' => $trial]);
$process = proc_open([...$command, '1.0.0'], [STDIN, STDOUT, ['pipe', 'w']], $pipes);
$message = stream_get_contents($pipes[2]);
fclose($pipes[2]);
ensure(
    proc_close($process) !== 0
    && str_contains($message, 'SDK and index channels differ')
    && trim(file_get_contents("$sdk/sdk-version")) === '0.9.9',
    'Accepted integration ZIP in a release channel',
);
$releases[1]['artifacts']['linux-x64']['sha256'] = str_repeat('0', 64);
writeJson($index, ['schema' => 1, 'releases' => $releases]);
$process = proc_open([...$command, '1.0.0'], [STDIN, STDOUT, STDERR], $pipes);
ensure(proc_close($process) !== 0 && trim(file_get_contents("$sdk/sdk-version")) === '0.9.9', 'Bad checksum accepted');
echo "SDK update, version selection, rollback and checksum validation passed\n";

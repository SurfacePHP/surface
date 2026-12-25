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
$releases[1]['artifacts']['linux-x64']['sha256'] = str_repeat('0', 64);
writeJson($index, ['schema' => 1, 'releases' => $releases]);
$process = proc_open([...$command, '1.0.0'], [STDIN, STDOUT, STDERR], $pipes);
ensure(proc_close($process) !== 0 && trim(file_get_contents("$sdk/sdk-version")) === '0.9.9', 'Bad checksum accepted');
echo "SDK update, version selection, rollback and checksum validation passed\n";

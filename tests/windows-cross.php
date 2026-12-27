<?php

declare(strict_types=1);

require_once __DIR__ . '/process.php';
require_once ROOT . '/scripts/rc-archive.php';

const MSVC_TARGET = 'x86_64-pc-windows-msvc';

function verifyWindowsRuntime(string $work, string $script): array
{
    ensure(preg_match('~^\$version = \'([0-9]+\.[0-9]+\.[0-9]+)\'~m', $script, $match) === 1, 'Missing PHP version');
    $version = $match[1];
    $base = "$work/windows/php-$version";
    ensure(realpath($base) === $base, 'Use a local Windows runtime');
    $pattern = '~^Expand-VerifiedArchive "([^"/]+)" `\s*\'([a-f0-9]{64})\' "\$work/(runtime|devel)"~m';
    ensure(
        preg_match_all($pattern, $script, $rows, PREG_SET_ORDER) === 2
        && array_column($rows, 3) === ['runtime', 'devel'],
        'Expected runtime and development archives',
    );
    $budget = new RcStream();
    foreach ($rows as [, $name, $expected, $folder]) {
        $archive = "$base/" . str_replace('$version', $version, $name);
        ensure(realpath($archive) === $archive && $budget->digest($archive) === $expected, "Wrong checksum: $archive");
        $zip = new ZipArchive();
        ensure($zip->open($archive, ZipArchive::RDONLY) === true, "Invalid ZIP: $archive");
        try {
            foreach (rcZipMembers($zip) as $member => [$index, , $size, $dir]) {
                if ($dir) {
                    continue;
                }
                $path = "$base/$folder/$member";
                ensure(
                    realpath($path) === $path
                    && is_file($path)
                    && filesize($path) === $size
                    && $budget->digest($path) === rcZipDigest($zip, $index, $budget),
                    "Runtime differs from archive: $path",
                );
            }
        } finally {
            $zip->close();
        }
        echo basename($archive), " $expected\n";
    }
    return [$base, $version];
}

if (realpath($argv[0]) !== __FILE__) {
    return;
}
$args = options([], ['headers-only']);
$work = realpath($args[0]);
ensure($work && is_dir($work), 'Expected a work directory with xwin-cache and windows');
$windows = realpath(ROOT . '/platform/windows');
[$base, $version] = verifyWindowsRuntime($work, file_get_contents("$windows/build-runtime.ps1"));
$xwin = "$work/xwin-cache";
$um = "$xwin/xwin/sdk/include/um";
ensure(realpath($um) === $um, 'Use an isolated local xwin cache');
$alias = "$um/Ws2tcpip.h";
if (!file_exists($alias)) {
    $header = array_find(scandir($um), fn($file) => strcasecmp($file, basename($alias)) === 0);
    ensure($header && symlink($header, $alias), 'Missing Winsock header');
}
ensure(is_file($alias) && str_starts_with(realpath($alias), "$work/"), 'Unexpected Winsock header path');
$include = "$base/devel/php-$version-devel-vs17-x64/include";
$folders = array_map(fn($dir) => "$include/$dir", ['.', 'main', 'Zend', 'TSRM', 'ext']);
ensure(
    preg_match("~CFLAGS = '([^']+)'~", file_get_contents("$windows/build-sdk.ps1"), $flags) === 1,
    'Missing PHP flags',
);
$target = "$work/win-sdk-target";
ensure(!is_link($target), 'Invalid target directory');
$env =
    [
        'PHP_INCLUDE_DIRS' => implode(PATH_SEPARATOR, $folders),
        'PHP_LIB_DIR' => "$base/runtime",
        'PHP_LINK_KIND' => 'static',
        'PHP_LINK_NAME' => 'php8embed',
        'CFLAGS' => $flags[1],
        'XWIN_CACHE_DIR' => $xwin,
        'CARGO_TARGET_DIR' => $target,
        'CARGO_NET_OFFLINE' => 'true',
        'CARGO_BUILD_JOBS' => '1',
    ] + getenv();
$paths = ["$xwin/xwin/crt/include", ...array_map(fn($dir) => dirname($um) . "/$dir", [
    'ucrt',
    'um',
    'shared',
    'winrt',
])];
testProcess(
    [
        'clang-cl',
        '--target=' . MSVC_TARGET,
        ...preg_split('/\s+/', $flags[1]),
        ...array_map(fn($dir) => "/I$dir", $folders),
        ...array_map(fn($dir) => "/imsvc$dir", $paths),
        '/Zs',
        'runtime/php_bridge.c',
    ],
    120,
    ROOT,
    $env,
);
if (isset($args['headers-only'])) {
    exit();
}
$cmd = ['cargo', 'xwin', 'build', '--locked', '--offline', '--release', '--target', MSVC_TARGET];
testProcess([...$cmd, '--bin', 'surface', '--bin', 'surface-app'], 7200, ROOT, $env);
$out = "$target/" . MSVC_TARGET . '/release';
copy("$out/surface-app.exe", "$out/surface-full.exe");
$config = trim(testProcess([PHP_BINARY, 'scripts/prepare-nsh.php', '--features', ''], 120, ROOT, $env)[1]);
ensure((bool) json_decode($config, flags: JSON_THROW_ON_ERROR), 'Missing NSH overlay');
testProcess([...$cmd, '--config', "paths=$config", '--no-default-features', '--bin', 'surface-app'], 7200, ROOT, $env);
copy("$out/surface-app.exe", "$out/surface-core.exe");
$names = ['surface', 'surface-full', 'surface-core'];
if (
    version_compare(readJson(ROOT . '/scripts/component-versions.json')->sdk, '1.0.0-rc.3', '>=')
    || is_file("$windows/installer/Cargo.toml")
) {
    testProcess([...$cmd, '--target-dir', $target], 7200, "$windows/installer", $env);
    array_push($names, 'surface-pack', 'surface-setup');
}
foreach ($names as $name) {
    echo "$out/$name.exe ", hash_file('sha256', "$out/$name.exe"), "\n";
}

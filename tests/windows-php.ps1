param([string]$Runtime, [string]$Work)

# Run before MSVC. This uses the authenticated PHP runtime and does not
# require the Rust binaries, a global Composer installation or a project.
$ErrorActionPreference = 'Stop'
$sdk = Join-Path $Work ('SDK ' + [char]0x0410 + [char]0x03A9)
$project = Join-Path $Work ('App ' + [char]0x041F)
Copy-Item -LiteralPath $Runtime -Destination $sdk -Recurse
New-Item -ItemType Directory -Path $project | Out-Null
foreach ($file in 'php.ini', 'surface.cmd', 'surface.ps1', 'windows-php.ps1') {
    Copy-Item -LiteralPath "$PSScriptRoot/../platform/windows/$file" -Destination $sdk
}
$probe = @'
<?php
$ini = php_ini_loaded_file();
$ext = ini_get('extension_dir');
if (!$ini || !is_file(PHP_BINARY) || !is_dir($ext) ||
    hash_file('sha256', PHP_BINARY) !== hash_file('sha256', __DIR__ . '/php.exe') ||
    hash_file('sha256', $ini) !== hash_file('sha256', __DIR__ . '/php.ini') ||
    hash_file('sha256', $ext . '/php_mbstring.dll') !== hash_file('sha256', __DIR__ . '/ext/php_mbstring.dll') ||
    !extension_loaded('mbstring') || !extension_loaded('zip') || !extension_loaded('pdo_sqlite') ||
    !extension_loaded('openssl') || php_ini_scanned_files()) {
    throw new RuntimeException('Wrong bundled PHP: ' . json_encode([PHP_BINARY, $ini, $ext, get_loaded_extensions()]));
}
if ($argv[1] === 'fail') { exit(73); }
if ($argv[1] === 'child') {
    echo "Bundled subprocess OK\n";
    exit(0);
}
if ($argv[1] !== 'build' || realpath($argv[2]) !== getcwd() || $argv[3] !== 'output with spaces' ||
    $argv[4] !== '--release' || mb_strtolower("\u{0410}") !== "\u{0430}") {
    throw new RuntimeException('Changed arguments or working directory');
}
$p = proc_open([PHP_BINARY, __FILE__, 'child'], [STDIN, STDOUT, STDERR], $pipes);
exit(proc_close($p));
'@
[IO.File]::WriteAllText("$sdk/windows-build.php", $probe)
$saved = @($env:TEMP, $env:TMP, $env:PHPRC, $env:SURFACE_PHP_EXTENSION_DIR, $env:PHP_INI_SCAN_DIR)
$aliasRoot = Join-Path $Work 'php-links'
New-Item -ItemType Directory -Path $aliasRoot | Out-Null
Push-Location -LiteralPath $project
try {
    $env:TEMP = $env:TMP = $aliasRoot
    $env:PHPRC = $env:SURFACE_PHP_EXTENSION_DIR = $env:PHP_INI_SCAN_DIR = $project
    [IO.File]::WriteAllText("$project/unrelated.ini", 'memory_limit = 32M')
    & "$sdk/windows-php.ps1" "$sdk/windows-build.php" fail
    if ($LASTEXITCODE -ne 73) { throw 'Lost PHP exit status' }
    $cmd = & "$sdk/surface.cmd" build $project 'output with spaces' --release
    if ($LASTEXITCODE -or $cmd -cne 'Bundled subprocess OK') { throw "CMD failed: $cmd" }
    $ps = & "$sdk/surface.ps1" build $project 'output with spaces' -Release
    if ($LASTEXITCODE -or $ps -cne 'Bundled subprocess OK') { throw "PowerShell failed: $ps" }
    if ($env:PHPRC -cne $project -or $env:SURFACE_PHP_EXTENSION_DIR -cne $project -or $env:PHP_INI_SCAN_DIR -cne $project) {
        throw 'Launcher changed the calling environment'
    }
    if (Get-ChildItem -LiteralPath $aliasRoot -Filter 'surface-php-*' -Force) { throw 'Left a runtime alias' }
    if (-not (Test-Path -LiteralPath "$sdk/php.exe")) { throw 'Removed the runtime' }
    Write-Host 'Unicode SDK: CMD, PowerShell, PHP extensions, cwd, arguments and child process passed'
} finally {
    $env:TEMP, $env:TMP, $env:PHPRC, $env:SURFACE_PHP_EXTENSION_DIR, $env:PHP_INI_SCAN_DIR = $saved
    Pop-Location
}

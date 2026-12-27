param(
    [ValidateSet('release', 'dev')][string]$Profile = 'release',
    [string]$OutputDirectory
)
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path "$PSScriptRoot/../..").Path
$work = Join-Path $root '.surface/windows/php-8.5.12'
$target = 'x86_64-pc-windows-msvc'
$php = Join-Path $work 'runtime'
$includes = Join-Path $work 'devel/php-8.5.12-devel-vs17-x64/include'
$destination = if ($OutputDirectory) {
    $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($OutputDirectory)
} else {
    Join-Path $root "dist/surface-sdk-windows-x64-$Profile"
}
if (Test-Path -LiteralPath $destination) {
    throw "Choose a new -OutputDirectory. SDK already exists: $destination"
}
$buildProfile = if ($Profile -eq 'dev') { 'debug' } else { $Profile }

# stage-sdk.php authenticates each packaged DLL against the original ZIP.
# A previously expanded import library alone cannot establish that provenance.
& "$PSScriptRoot/build-runtime.ps1"
if (-not (Test-Path "$includes/main/php.h")) {
    throw 'PHP headers missing; run build-runtime.ps1.'
}

$settings = @{
    PHP_INCLUDE_DIRS = (@($includes, "$includes/main", "$includes/Zend", "$includes/TSRM", "$includes/ext") -join ';')
    PHP_LIB_DIR = $php
    PHP_LINK_KIND = 'static'
    PHP_LINK_NAME = 'php8embed'
    # The official NTS binaries are release builds even when Rust uses the dev profile.
    CFLAGS = '/DPHP_WIN32 /DZEND_WIN32 /DZEND_DEBUG=0 /DWIN32 /DENABLE_INTSAFE_SIGNED_FUNCTIONS'
}
# Our own EXEs can opt into UTF-8 at process creation. In particular a
# relocated app has no launcher to prepare the CRT's narrow environment.
$flags = @()
if ($env:CARGO_ENCODED_RUSTFLAGS) {
    $flags += $env:CARGO_ENCODED_RUSTFLAGS
} elseif ($env:RUSTFLAGS) {
    $flags += $env:RUSTFLAGS.Trim() -split '\s+'
}
$flags += '-Clink-arg=/MANIFEST:EMBED', "-Clink-arg=/MANIFESTINPUT:$PSScriptRoot/utf8.manifest"
$settings.CARGO_ENCODED_RUSTFLAGS = $flags -join [char]31
$previous = @{}
Push-Location $root
try {
    foreach ($key in $settings.Keys) {
        $previous[$key] = [Environment]::GetEnvironmentVariable($key)
        [Environment]::SetEnvironmentVariable($key, $settings[$key])
    }
    cargo build --locked --target $target --profile $Profile --bin surface --bin surface-app
    if ($LASTEXITCODE -ne 0) { throw 'SurfacePHP build failed.' }
    Copy-Item "$root/target/$target/$buildProfile/surface-app.exe" "$root/target/$target/$buildProfile/surface-full.exe" -Force
    php scripts/build-desktop-core.php "$root/target/$target/$buildProfile/surface-core.exe" --target $target --profile $Profile
    if ($LASTEXITCODE -ne 0) { throw 'SurfacePHP Core build failed.' }
} finally {
    foreach ($key in $settings.Keys) {
        [Environment]::SetEnvironmentVariable($key, $previous[$key])
    }
    Pop-Location
}

Push-Location "$PSScriptRoot/installer"
try {
    # Build from the crate directory to pick up the static CRT setting.
    cargo build --locked --target $target --profile $Profile --target-dir "$root/target/windows-installer"
    if ($LASTEXITCODE -ne 0) { throw 'Windows installer build failed.' }
    foreach ($tool in 'surface-setup.exe', 'surface-pack.exe') {
        Copy-Item "$root/target/windows-installer/$target/$buildProfile/$tool" "$root/target/$target/$buildProfile/$tool"
    }
} finally {
    Pop-Location
}
php "$PSScriptRoot/stage-sdk.php" $php "$root/target/$target/$buildProfile" $destination
if ($LASTEXITCODE -ne 0) { throw 'Could not stage the Windows SDK.' }
Write-Host "Windows SDK installed at $destination"

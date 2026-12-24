param(
    [ValidateSet('release', 'dev')][string]$Profile = 'release'
)
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path "$PSScriptRoot/../..").Path
$work = Join-Path $root '.surface/windows/php-8.5.12'
$target = 'x86_64-pc-windows-msvc'
$php = Join-Path $work 'runtime'
$includes = Join-Path $work 'devel/php-8.5.12-devel-vs17-x64/include'
$destination = Join-Path $root "dist/surface-sdk-windows-x64-$Profile"
$buildProfile = if ($Profile -eq 'dev') { 'debug' } else { $Profile }

if (-not (Test-Path "$php/php8embed.lib")) {
    & "$PSScriptRoot/build-runtime.ps1"
}
if (-not (Test-Path "$includes/main/php.h")) {
    throw 'PHP headers missing; run build-runtime.ps1.'
}

$settings = @{
    PHP_INCLUDE_DIRS = (@($includes, "$includes/main", "$includes/Zend", "$includes/TSRM", "$includes/ext") -join ';')
    PHP_LIB_DIR = $php
    PHP_LINK_KIND = 'static'
    PHP_LINK_NAME = 'php8embed'
    CFLAGS = '/DPHP_WIN32 /DZEND_WIN32 /DWIN32 /DENABLE_INTSAFE_SIGNED_FUNCTIONS'
}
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

# Its .cargo/config.toml applies only when Cargo runs in its folder.
Push-Location "$PSScriptRoot/installer"
try {
    cargo build --locked --target $target --profile $Profile --bins --target-dir "$root/target/installer"
    if ($LASTEXITCODE -ne 0) { throw 'Installer build failed.' }
} finally { Pop-Location }

if (Test-Path -LiteralPath $destination) {
    Remove-Item -LiteralPath $destination -Recurse -Force
}
New-Item -ItemType Directory -Force "$destination/sdk", "$destination/ext" | Out-Null
Copy-Item "$root/target/$target/$buildProfile/surface.exe" "$destination/surface-native.exe" -Force
Copy-Item "$root/target/$target/$buildProfile/surface-full.exe" "$destination/surface-app.exe" -Force
Copy-Item "$root/target/$target/$buildProfile/surface-core.exe" $destination -Force
Copy-Item "$root/target/installer/$target/$buildProfile/surface-pack.exe", "$root/target/installer/$target/$buildProfile/surface-setup.exe" $destination -Force
Copy-Item "$root/scripts/cli.php" $destination -Force
Copy-Item "$php/php.exe", "$php/*.dll" $destination -Force
# Enable extensions matching the Linux runtime feature set.
$extensions = @('pdo_sqlite', 'sqlite3', 'openssl', 'curl', 'mbstring', 'intl', 'zip', 'sodium', 'fileinfo')
foreach ($extension in $extensions) {
    Copy-Item "$php/ext/php_$extension.dll" "$destination/ext" -Force
}
php "$root/scripts/stage-php-sdk.php" "$root" "$destination/sdk"
if ($LASTEXITCODE -ne 0) { throw 'Could not stage PHP SDK dependencies.' }
Copy-Item "$root/templates" $destination -Recurse -Force
Copy-Item "$root/scripts/plugins.php", "$root/scripts/watch-project.php", "$root/scripts/update-sdk.php",
    "$root/scripts/mobile.php", "$root/scripts/studio.php",
    "$root/scripts/preview-server.php", "$root/scripts/preview-worker.php" $destination -Force
$version = php "$root/scripts/build.php"
if ($LASTEXITCODE -ne 0) { throw 'Could not read SDK version.' }
Set-Content "$destination/sdk-version" -Encoding ASCII $version
Copy-Item "$root/LICENSE" $destination -Force
Copy-Item "$root/NSH-LICENSE" $destination -Force
Copy-Item "$php/license.txt" "$destination/PHP-LICENSE" -Force
Copy-Item "$PSScriptRoot/php.ini" $destination -Force
Copy-Item "$PSScriptRoot/surface.ps1", "$PSScriptRoot/surface.cmd", "$PSScriptRoot/windows-build.php" $destination -Force
Write-Host "Windows SDK installed at $destination"

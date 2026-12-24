param(
    [Parameter(Position=0, Mandatory=$true)]
    [ValidateSet('run', 'check', 'new', 'build', 'update', 'upgrade')][string]$Command,
    [Parameter(Position=1)][string]$Project = '.',
    [Parameter(Position=2)][string]$Output,
    [switch]$NoReload,
    [switch]$Release,
    [switch]$Installer,
    [switch]$Check,
    [switch]$Rollback
)
$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
$env:PHPRC = "$root/php.ini"
$env:SURFACE_PHP_EXTENSION_DIR = "$root/ext"

if ($Command -in @('update', 'upgrade')) {
    $options = @('--sdk', $root)
    if ($Project -ne '.') { $options += $Project }
    if ($Output) { $options += $Output }
    if ($Check) { $options += '--check' }
    if ($Rollback) { $options += '--rollback' }
    # Windows locks running executables. Run from a private copy outside the SDK.
    $temp = Join-Path ([IO.Path]::GetTempPath()) ('surface-update-' + [Guid]::NewGuid())
    New-Item -ItemType Directory $temp | Out-Null
    try {
        Copy-Item "$root/php.exe", "$root/*.dll", "$root/ext", "$root/php.ini",
            "$root/cli.php", "$root/update-sdk.php" $temp -Recurse
        $env:PHPRC = "$temp/php.ini"
        $env:SURFACE_PHP_EXTENSION_DIR = "$temp/ext"
        & "$temp/php.exe" "$temp/update-sdk.php" @options
        $code = $LASTEXITCODE
    } finally {
        Remove-Item -LiteralPath $temp -Recurse -Force
    }
    exit $code
}

if ($Command -eq 'new') {
    if (Test-Path $Project) { throw "Project already exists: $Project" }
    New-Item -ItemType Directory $Project | Out-Null
    Copy-Item "$root/templates/app.php", "$root/templates/composer.json" $Project
    Set-Content "$Project/.gitignore" -Encoding ASCII -Value @('/vendor/', '/dist/', '/.surface/')
    exit 0
}

$app = (Resolve-Path "$Project/app.php").Path
$projectDir = Split-Path -Parent $app
if (Test-Path "$root/app-id") {
    $env:SURFACE_APP_ID = (Get-Content "$root/app-id" -Raw).Trim()
} elseif (-not $env:SURFACE_APP_ID) {
    $sha = [Security.Cryptography.SHA256]::Create()
    try {
        $digest = $sha.ComputeHash([Text.Encoding]::UTF8.GetBytes($projectDir))
        $env:SURFACE_APP_ID = 'dev.surfacephp.' + ([BitConverter]::ToString($digest).Replace('-', '').ToLowerInvariant().Substring(0, 32))
    } finally { $sha.Dispose() }
}

function Stage-NativePlugins($destination) {
    New-Item -ItemType Directory -Force $destination | Out-Null
    if (Test-Path "$projectDir/vendor/composer/installed.json") {
        & "$root/php.exe" "$root/plugins.php" stage $projectDir 'windows/x64' $destination "$root/plugins"
        if ($LASTEXITCODE -ne 0) { throw 'Native plugin staging failed.' }
    }
}

# Virus scanners hold files for a moment after they were written.
function Invoke-Patiently([scriptblock]$step) {
    for ($try = 1; ; $try++) {
        try { & $step; return } catch { if ($try -eq 20) { throw } }
        Start-Sleep -Milliseconds 500
    }
}

# Remove-Item cannot delete paths over 260 characters, which deep vendor folders reach here.
function Remove-Path($path) {
    if (Test-Path -LiteralPath $path -PathType Container) {
        cmd.exe /d /c rd /s /q "\\?\$path" 2>$null
        if (Test-Path -LiteralPath $path) { throw "Cannot remove $path" }
    } elseif (Test-Path -LiteralPath $path) {
        Remove-Item -LiteralPath $path -Force
    }
}

function Sign-Program($path, $cert) {
    $sign = @{Certificate=$cert; HashAlgorithm='SHA256'}
    if ($env:SURFACE_WINDOWS_TIMESTAMP_URL) { $sign.TimestampServer = $env:SURFACE_WINDOWS_TIMESTAMP_URL }
    $result = Set-AuthenticodeSignature -LiteralPath $path @sign
    $checked = Get-AuthenticodeSignature -LiteralPath $path
    if ($result.Status -ne 'Valid' -or $checked.Status -ne 'Valid' -or $checked.SignerCertificate.Thumbprint -ne $cert.Thumbprint) {
        throw "Authenticode verification failed: $($checked.StatusMessage)"
    }
}

if ($Command -eq 'build') {
    if ($Release) {
        $thumb = $env:SURFACE_WINDOWS_CERT_THUMBPRINT
        if ($thumb -notmatch '^[0-9a-f]{40}$') { throw 'Set SURFACE_WINDOWS_CERT_THUMBPRINT to a code signing certificate thumbprint.' }
        # -NoProfile sessions do not autoload the Cert: provider on path lookup.
        Import-Module "$PSHOME\Modules\Microsoft.PowerShell.Security\Microsoft.PowerShell.Security.psd1" -ErrorAction Stop
        $cert = Get-Item -LiteralPath "Cert:\CurrentUser\My\$thumb"
        if (-not $cert.HasPrivateKey) { throw 'The signing certificate has no private key.' }
    }
    if (-not $Output) { $Output = if ($Installer) { "$projectDir-setup.exe" } else { "$projectDir.surface" } }
    if ($Installer -and [IO.Path]::GetExtension($Output) -ne '.exe') { throw "Installer output must end in .exe: $Output" }
    $outputDir = $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($Output)
    if ((Test-Path $outputDir) -or
        $outputDir.StartsWith("$projectDir\", [StringComparison]::OrdinalIgnoreCase)) {
        throw "Output must be a new path outside the project: $outputDir"
    }
    $parent = Split-Path -Parent $outputDir
    if (-not (Test-Path $parent -PathType Container)) {
        throw "Output parent does not exist: $parent"
    }
    $staging = Join-Path $parent ('.surface-build-' + [Guid]::NewGuid())
    try {
        New-Item -ItemType Directory "$staging/app" -Force | Out-Null
        $runner = "$root/surface-app.exe"
        if ($env:SURFACE_FULL_RUNTIME -ne '1' -and (Test-Path "$root/surface-core.exe")) {
            $features = & "$root/php.exe" "$root/plugins.php" features $projectDir
            if ($LASTEXITCODE -ne 0) { throw 'Invalid native feature selection.' }
            if (-not $features) { $runner = "$root/surface-core.exe" }
        }
        Copy-Item $runner "$staging/app.exe"
        Copy-Item "$root/php.exe", "$root/*.dll",
            "$root/ext", "$root/sdk", "$root/php.ini",
            "$root/LICENSE", "$root/PHP-LICENSE", "$root/NSH-LICENSE" $staging -Recurse
        Stage-NativePlugins "$staging/app-plugins"
        Set-Content "$staging/app-id" -Encoding ASCII -Value $env:SURFACE_APP_ID
        $name = if ($Installer -and $env:SURFACE_APP_LABEL) { $env:SURFACE_APP_LABEL } else { Split-Path -Leaf $projectDir }
        Set-Content "$staging/app-name" -Encoding UTF8 -Value $name
        # Windows ships bsdtar; keep installed Composer dependencies but
        # exclude local build state and conventional environment secrets.
        # Git Bash puts its own tar, which rejects drive letters, first in PATH.
        $tar = "$env:SystemRoot/System32/tar.exe"
        $archive = "$staging/project.tar"
        & $tar -cf $archive -C $projectDir --exclude=.git --exclude=.surface `
            --exclude=target --exclude=.env --exclude='.env.*' --exclude=auth.json `
            --exclude=.npmrc --exclude='*.pem' --exclude='*.key' --exclude='*.p12' `
            --exclude='*.pfx' --exclude='*.jks' --exclude='*.keystore' --exclude=id_rsa --exclude=id_ed25519 .
        if ($LASTEXITCODE -ne 0) { throw 'Project archive failed.' }
        & $tar -xf $archive -C "$staging/app"
        if ($LASTEXITCODE -ne 0) { throw 'Project extraction failed.' }
        Remove-Item -LiteralPath $archive
        Set-Content "$staging/run.cmd" -Encoding ASCII -Value @(
            '@echo off',
            '"%~dp0app.exe"',
            'exit /b %ERRORLEVEL%'
        )
        if ($Release) { Sign-Program "$staging/app.exe" $cert }
        if ($Installer) {
            $version = if ($env:SURFACE_APP_VERSION) { $env:SURFACE_APP_VERSION } else { '0.1.0' }
            $options = @("$root/surface-setup.exe", $staging, "$staging.exe", $version)
            if ($env:SURFACE_APP_PUBLISHER) { $options += $env:SURFACE_APP_PUBLISHER }
            & "$root/surface-pack.exe" @options
            if ($LASTEXITCODE -ne 0) { throw 'Packing the installer failed.' }
            if ($Release) { Sign-Program "$staging.exe" $cert }
            Invoke-Patiently { Move-Item -LiteralPath "$staging.exe" -Destination $outputDir }
            Write-Host "Installer written to $outputDir"
        } else {
            Invoke-Patiently { Move-Item -LiteralPath $staging -Destination $outputDir }
            Write-Host "Native app installed at $outputDir\app.exe"
        }
    } finally {
        foreach ($path in $staging, "$staging.exe") {
            Invoke-Patiently { Remove-Path $path }
        }
    }
    exit 0
}
$env:SURFACE_AUTOLOAD = "$root/sdk/autoload.php"
if (Test-Path "$root/app-plugins") {
    $env:SURFACE_PLUGIN_DIR = "$root/app-plugins"
    $temporaryPlugins = $null
} else {
    $temporaryPlugins = Join-Path ([IO.Path]::GetTempPath()) ('surface-plugins-' + [Guid]::NewGuid())
    $env:SURFACE_PLUGIN_DIR = $temporaryPlugins
}
Push-Location $projectDir
try {
    if ($temporaryPlugins) {
        Stage-NativePlugins $temporaryPlugins
    }
    if ($Command -eq 'check') {
        & "$root/surface-native.exe" --check $app
    } elseif (!$NoReload) {
        & "$root/php.exe" "$root/watch-project.php" $projectDir -- "$root/surface-native.exe" $app
    } else {
        & "$root/surface-native.exe" $app
    }
    $code = $LASTEXITCODE
} finally {
    Pop-Location
    if ($temporaryPlugins -and (Test-Path $temporaryPlugins)) {
        Remove-Item -LiteralPath $temporaryPlugins -Recurse -Force
    }
}
exit $code

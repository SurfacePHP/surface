param(
    [string]$From,
    [string]$Destination
)

# Local kits are self-contained. Do not install a global launcher, change PATH
# or fall back to the network on an invalid or incomplete local release.
if ($PSBoundParameters.ContainsKey('From') -or $PSBoundParameters.ContainsKey('Destination')) {
    & {
        $ErrorActionPreference = 'Stop'
        if (-not $From -or -not $Destination) {
            throw 'Usage: .\install.ps1 -From <release directory> -Destination <new SDK directory>'
        }
        $release = (Resolve-Path -LiteralPath $From).ProviderPath
        $target = $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($Destination)
        if (Test-Path -LiteralPath $target) { throw "Destination already exists: $target" }
        $parent = [IO.Path]::GetDirectoryName($target)
        if (-not [IO.Directory]::Exists($parent)) { throw "Missing destination parent: $parent" }
        $manifest = [IO.File]::ReadAllText((Join-Path $release 'install-windows-x64.txt'))
        if ($manifest -cnotmatch '^(\d+\.\d+\.\d+(?:-(?:rc|beta)\.[1-9]\d*)?) ([0-9a-f]{64})\s*$') {
            throw 'Invalid Windows release manifest.'
        }
        $version = $Matches[1]
        $hash = $Matches[2]
        $indexPath = Join-Path $release 'release-index.json'
        $index = [IO.File]::ReadAllText($indexPath) | ConvertFrom-Json
        $selected = @($index.releases | Where-Object { $_.version -ceq $version })
        $archive = 'surface-sdk-windows-x64.zip'
        if ($index.schema -ne 1 -or $selected.Count -ne 1 -or
            $selected[0].artifacts.'windows-x64'.url -cne $archive -or
            $selected[0].artifacts.'windows-x64'.sha256 -cne $hash) {
            throw 'The Windows release index and manifest do not match.'
        }
        $stage = Join-Path $parent ('.surface-install-' + [Guid]::NewGuid())
        [IO.Directory]::CreateDirectory($stage) | Out-Null
        try {
            $zip = Join-Path $stage 'sdk.zip'
            [IO.File]::Copy((Join-Path $release $archive), $zip)
            if ((Get-FileHash -LiteralPath $zip -Algorithm SHA256).Hash -ne $hash) {
                throw 'SurfacePHP download failed SHA-256 verification.'
            }
            $files = Join-Path $stage 'files'
            Add-Type -AssemblyName System.IO.Compression.FileSystem
            $reader = [IO.Compression.ZipFile]::OpenRead($zip)
            try {
                $size = [long]0
                if ($reader.Entries.Count -gt 100000) { throw 'Too many SDK files.' }
                foreach ($entry in $reader.Entries) {
                    $size += $entry.Length
                    if ($entry.FullName -match '(^/|\\|:|//|(^|/)\.{1,2}(/|$))' -or $size -gt 4GB) {
                        throw 'Invalid SDK ZIP entry or size.'
                    }
                }
            } finally { $reader.Dispose() }
            [IO.Compression.ZipFile]::ExtractToDirectory($zip, $files)
            foreach ($name in 'surface.cmd', 'surface.ps1', 'surface-native.exe', 'surface-core.exe',
                'surface-app.exe', 'php.exe', 'php8.dll', 'php.ini', 'sdk/autoload.php', 'sdk-version',
                'templates/app.php', 'templates/composer.json', 'plugins.php', 'local-plugins.php',
                'composer.phar', 'studio/start.php', 'studio/studio-version', 'catalog.sha256', 'plugin-assets.json') {
                if (-not [IO.File]::Exists((Join-Path $files $name))) { throw "Missing SurfacePHP file: $name" }
            }
            foreach ($name in 'sdk-version', 'studio/studio-version') {
                if ([IO.File]::ReadAllText((Join-Path $files $name)).Trim() -cne $version) {
                    throw "Wrong version: $name"
                }
            }
            $catalog = Join-Path $release 'catalog/catalog.json'
            if ((Get-FileHash -LiteralPath $catalog -Algorithm SHA256).Hash -ne
                [IO.File]::ReadAllText((Join-Path $files 'catalog.sha256')).Trim()) {
                throw 'Invalid local catalog SHA-256.'
            }
            [IO.File]::WriteAllText((Join-Path $files 'release-index-url'), $indexPath)
            [IO.Directory]::Move($files, $target)
            Write-Host "SurfacePHP $version Windows x64 installed at $target"
        } finally {
            if (Test-Path -LiteralPath $stage) { Remove-Item -LiteralPath $stage -Recurse -Force }
        }
    }
    return
}

# Install the per-user Surface CLI. Download the runtime only on first use.
& {
    $ErrorActionPreference = 'Stop'
    if ($env:OS -ne 'Windows_NT' -or -not [Environment]::Is64BitOperatingSystem) {
        throw 'SurfacePHP requires 64-bit Windows.'
    }
    $bin = Join-Path $HOME '.surfacephp\bin'
    $command = Join-Path $bin 'surface.cmd'
    $bootstrap = Join-Path $bin 'surface-bootstrap.ps1'
    $launcher = (@'
@echo off
setlocal
if not exist "%~dp0..\sdk\surface.cmd" (
    powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0surface-bootstrap.ps1"
    if errorlevel 1 exit /b 1
)
"%~dp0..\sdk\surface.cmd" %*
'@) -replace '\r?\n', "`r`n"
    if ((Test-Path -LiteralPath $command) -and ((Get-Content -Raw -LiteralPath $command).Trim() -ne $launcher.Trim())) {
        throw "Another launcher already exists at $command"
    }
    $firstRun = {
        $ErrorActionPreference = 'Stop'
        $ProgressPreference = 'SilentlyContinue'
        $root = Split-Path -Parent $PSScriptRoot
        $sdk = Join-Path $root 'sdk'
        if (Test-Path -LiteralPath $sdk) {
            throw "Incomplete SurfacePHP installation at $sdk"
        }
        $base = 'https://github.com/SurfacePHP/surface/releases/latest/download'
        $stage = Join-Path $root ([Guid]::NewGuid().ToString())
        New-Item -ItemType Directory -Path $stage | Out-Null
        try {
            [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
            Invoke-WebRequest "$base/install-windows-x64.txt" -UseBasicParsing -OutFile "$stage\manifest.txt"
            $manifest = Get-Content -LiteralPath "$stage\manifest.txt" -Raw
            if ($manifest -notmatch '^(\d+\.\d+\.\d+) ([0-9a-f]{64})\s*$') {
                throw 'Invalid SurfacePHP release manifest.'
            }
            $version = $Matches[1]
            $hash = $Matches[2]
            [Console]::Error.WriteLine("Installing SurfacePHP $version for Windows x64...")
            $zip = Join-Path $stage 'surface.zip'
            Invoke-WebRequest "$base/surface-sdk-windows-x64.zip" -UseBasicParsing -OutFile $zip
            if ((Get-FileHash -LiteralPath $zip -Algorithm SHA256).Hash -ne $hash) {
                throw 'SurfacePHP download failed SHA-256 verification.'
            }
            $files = Join-Path $stage 'files'
            Add-Type -AssemblyName System.IO.Compression.FileSystem
            [IO.Compression.ZipFile]::ExtractToDirectory($zip, $files)
            foreach ($name in 'surface.cmd', 'surface-native.exe', 'php.exe', 'sdk-version') {
                if (!(Test-Path -LiteralPath (Join-Path $files $name) -PathType Leaf)) {
                    throw "Missing SurfacePHP file: $name"
                }
            }
            if ((Get-Content -Raw -LiteralPath "$files\sdk-version").Trim() -ne $version) {
                throw 'SurfacePHP version mismatch.'
            }
            Set-Content -LiteralPath "$files\release-index-url" -Encoding ASCII -Value "$base/release-index.json"
            [IO.Directory]::Move($files, $sdk)
        } finally {
            Remove-Item -LiteralPath $stage -Recurse -Force
        }
    }
    New-Item -ItemType Directory -Path $bin -Force | Out-Null
    Set-Content -LiteralPath $bootstrap -Encoding ASCII -Value $firstRun.ToString()
    Set-Content -LiteralPath $command -Encoding ASCII -Value $launcher
    $userPath = [Environment]::GetEnvironmentVariable('Path', 'User')
    if ($userPath -split ';' -notcontains $bin) {
        [Environment]::SetEnvironmentVariable('Path', "$bin;$userPath", 'User')
    }
    if ($env:Path -split ';' -notcontains $bin) {
        $env:Path = "$bin;$env:Path"
    }
    Write-Host 'Installed Surface CLI.'
}

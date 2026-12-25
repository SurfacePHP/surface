param(
    [Parameter(Mandatory=$true)][string]$Release,
    [Parameter(Mandatory=$true)][string]$Work,
    [switch]$Runtime
)

$ErrorActionPreference = 'Stop'
$releaseDir = (Resolve-Path -LiteralPath $Release).ProviderPath
$testDir = $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($Work)
if (Test-Path -LiteralPath $testDir) { throw "Choose a fresh test directory: $testDir" }
if ($Runtime -and ($env:OS -ne 'Windows_NT' -or -not [Environment]::Is64BitOperatingSystem -or
    [System.Runtime.InteropServices.RuntimeInformation]::OSArchitecture.ToString() -ne 'X64')) {
    throw '-Runtime requires Windows x64'
}
New-Item -ItemType Directory $testDir | Out-Null
$kit = Join-Path $testDir ('Local Kit #' + [char]0x03A9)
$sdk = Join-Path $testDir ('SDK ' + [char]0x0410)
$installer = Join-Path $releaseDir 'install.ps1'
New-Item -ItemType Directory $kit | Out-Null
foreach ($item in 'catalog', 'release-index.json', 'install-windows-x64.txt', 'surface-sdk-windows-x64.zip') {
    Copy-Item -LiteralPath (Join-Path $releaseDir $item) -Destination $kit -Recurse
}
Copy-Item "$releaseDir/windows-x64-*.dll" -Destination $kit
$zip = Join-Path $kit 'surface-sdk-windows-x64.zip'
$length = (Get-Item -LiteralPath $zip).Length
[IO.File]::AppendAllText($zip, 'simulated corruption')
try {
    & $installer -From $kit -Destination $sdk
    throw 'Damaged kit accepted'
} catch {
    if ($_.Exception.Message -notlike '*SHA-256 verification*') { throw }
    if (Test-Path -LiteralPath $sdk) { throw 'Incomplete installation retained' }
}
$stream = [IO.File]::OpenWrite($zip)
try { $stream.SetLength($length) } finally { $stream.Dispose() }
$catalogPath = Join-Path $kit 'catalog/catalog.json'
$old = [IO.File]::ReadAllBytes($catalogPath)
[IO.File]::AppendAllText($catalogPath, ' ')
try {
    & $installer -From $kit -Destination $sdk
    throw 'Modified catalog accepted'
} catch {
    if ($_.Exception.Message -notlike '*catalog SHA-256*') { throw }
    if (Test-Path -LiteralPath $sdk) { throw 'Incomplete installation retained' }
}
[IO.File]::WriteAllBytes($catalogPath, $old)
& $installer -From $kit -Destination $sdk
$manifest = Join-Path $releaseDir 'versions.json'
if (Test-Path -LiteralPath $manifest) {
    $pins = Get-Content -LiteralPath $manifest -Raw | ConvertFrom-Json
    $marker = Join-Path $sdk 'studio/component-version'
    if (-not (Test-Path -LiteralPath $marker)) { $marker = Join-Path $sdk 'studio/studio-version' }
    if ([IO.File]::ReadAllText($marker).Trim() -cne $pins.studio -or
        [IO.File]::ReadAllText((Join-Path $sdk 'studio/studio-revision')).Trim() -cne $pins.studioBase -or
        [IO.File]::ReadAllText((Join-Path $sdk 'sdk-version')).Trim() -cne $pins.sdk -or
        (Get-FileHash -LiteralPath $zip -Algorithm SHA256).Hash -ne $pins.platforms.'windows-x64'.sha256 -or
        (Get-FileHash -LiteralPath $catalogPath -Algorithm SHA256).Hash -ne $pins.catalogSha256) {
        throw 'Installed Studio, SDK or catalog differs from versions.json'
    }
}
$index = [IO.File]::ReadAllText((Join-Path $sdk 'release-index-url'))
if ($index -cne (Join-Path $kit 'release-index.json')) { throw 'Wrong release path' }
try {
    & $installer -From $kit -Destination $sdk
    throw 'Existing SDK overwritten'
} catch {
    if ($_.Exception.Message -notlike '*Destination already exists*') { throw }
}
if (Get-ChildItem -LiteralPath $testDir -Filter '.surface-install-*' -Force) { throw 'Temporary files retained' }
$assets = Get-Content -LiteralPath (Join-Path $sdk 'plugin-assets.json') -Raw | ConvertFrom-Json
$checked = 0
foreach ($entry in $assets.PSObject.Properties) {
    if ($entry.Name -cnotmatch '^windows/x64/surface_plugin_[a-z0-9_]+\.dll$') { throw 'Invalid asset name' }
    $asset = Join-Path $kit ($entry.Name.Replace('/', '-'))
    if ((Get-FileHash -LiteralPath $asset -Algorithm SHA256).Hash -ne $entry.Value) { throw "Wrong DLL: $asset" }
    $checked++
}
if ($checked -ne 22) { throw "Expected 22 public libraries, found $checked" }
Write-Host 'Windows archive, installer, membership, hashes, recovery and reinstall protection passed'
if (-not $Runtime) { return }

function Invoke-Surface([string[]]$Options, [string]$Expected) {
    $text = & "$sdk/surface.cmd" @Options | Out-String
    if ($LASTEXITCODE -ne 0 -or -not $text.Contains($Expected)) {
        throw "Failed: $Options (exit $LASTEXITCODE); expected $Expected"
    }
}

function Test-Portable([string]$Unit, [string]$Case, [string]$Expected) {
    $output = Join-Path $Unit "$Case.log"
    $p = Start-Process -FilePath "$Unit/app.exe" -ArgumentList '--check' -PassThru `
        -RedirectStandardOutput $output -RedirectStandardError "$Unit/$Case-error.log"
    try {
        if (-not $p.WaitForExit(45000)) {
            $p.Kill()
            throw "Standalone timeout: $Case"
        }
        $p.WaitForExit()
        if ($p.ExitCode -ne 0 -or -not ([IO.File]::ReadAllText($output)).Contains($Expected)) {
            throw "Standalone failed: $Case"
        }
        $observations.Add([ordered]@{
            case = $Case
            executable = (Get-FileHash -LiteralPath "$Unit/app.exe" -Algorithm SHA256).Hash
            log = (Get-FileHash -LiteralPath $output -Algorithm SHA256).Hash
            expected = $Expected
            status = 'PASS'
        })
    } finally { $p.Dispose() }
}

$saved = @{}
foreach ($key in 'SURFACE_PLUGIN_CACHE', 'SURFACE_PLUGIN_ASSETS', 'SURFACE_PLUGIN_CATALOG',
        'SURFACE_LOCAL_RELEASE', 'SURFACE_PLUGIN_DOWNLOAD_CACHE', 'COMPOSER_DISABLE_NETWORK',
        'COMPOSER_HOME', 'SURFACE_DATA_DIR', 'SURFACE_APP_ID', 'SURFACE_STORAGE_PROBE', 'LOCALAPPDATA') {
    $saved[$key] = [Environment]::GetEnvironmentVariable($key, 'Process')
}
$observations = [Collections.Generic.List[object]]::new()
$result = [ordered]@{
    host = [Environment]::OSVersion.VersionString
    level = 'runtime'
    status = 'FAIL'
    cases = $observations
    sdk = (Get-FileHash -LiteralPath $zip -Algorithm SHA256).Hash
    script = (Get-FileHash -LiteralPath $PSCommandPath -Algorithm SHA256).Hash
}
try {
$env:SURFACE_PLUGIN_CACHE = $null
$env:SURFACE_PLUGIN_ASSETS = $null
$env:SURFACE_PLUGIN_CATALOG = $null
$env:SURFACE_LOCAL_RELEASE = $null
$env:SURFACE_PLUGIN_DOWNLOAD_CACHE = Join-Path $testDir 'cache'
$env:COMPOSER_DISABLE_NETWORK = '1'
$env:COMPOSER_HOME = Join-Path $testDir 'composer'
$env:SURFACE_DATA_DIR = Join-Path $testDir 'data'
$env:SURFACE_APP_ID = $null
$env:SURFACE_STORAGE_PROBE = $null
$project = Join-Path $testDir ('App ' + [char]0x041F)
$bundle = Join-Path $testDir ('Portable ' + [char]0x03A9)
$version = [IO.File]::ReadAllText((Join-Path $sdk 'sdk-version')).Trim()
Invoke-Surface @('--version') "SurfacePHP $version"
Invoke-Surface @('--help') 'plugin list'
Invoke-Surface @('--nsh-api') 'NavStack'
Invoke-Surface @('new', $project) ''
Invoke-Surface @('check', $project) 'Count: 2'
Invoke-Surface @('build', $project, $bundle) 'Native app installed'
$extensions = @'
<?php
require getenv('SURFACE_AUTOLOAD');
foreach (['mbstring', 'pdo_sqlite', 'openssl', 'zip', 'intl', 'fileinfo'] as $module) {
    if (!extension_loaded($module)) { throw new RuntimeException("Missing embedded PHP extension: $module"); }
}
$db = new PDO('sqlite::memory:');
Surface\App::run(new Surface\Text('system', 'SQLite result: ' . $db->query('SELECT 42')->fetchColumn()));
'@
[IO.File]::WriteAllText((Join-Path $project 'app.php'), $extensions)
Invoke-Surface @('check', $project) 'SQLite result: 42'
Push-Location -LiteralPath $project
try {
    Invoke-Surface @('plugin', 'add', 'device') 'Local packages installed: 1'
    $beforePlan = (Get-FileHash -LiteralPath 'composer.lock' -Algorithm SHA256).Hash
    Invoke-Surface @('plugin', 'update', '--dry-run') 'No changes made.'
    if ((Get-FileHash -LiteralPath 'composer.lock' -Algorithm SHA256).Hash -ne $beforePlan) {
        throw 'Package plan modified the lock file'
    }
    Invoke-Surface @('plugin', 'update') 'Local packages installed: 1'
    $code = @'
<?php
require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';
$answer = Surface\Device\Device::info();
Surface\App::run(new Surface\Text('system', 'Device: ' . $answer['platform']));
'@
    [IO.File]::WriteAllText((Join-Path $project 'app.php'), $code)
    Invoke-Surface @('check', $project) 'Device: windows'
    Invoke-Surface @('build', $project, "$bundle-Device") 'Native app installed'
    Invoke-Surface @('plugin', 'remove', 'device') 'Local packages installed: 0'
    Invoke-Surface @('plugin', 'add', 'secure-storage') 'Local packages installed: 1'
    $fixture = Join-Path $PSScriptRoot 'runtime/secure-storage/app.php'
    Copy-Item -LiteralPath $fixture -Destination (Join-Path $project 'app.php') -Force
    $result.fixture = (Get-FileHash -LiteralPath $fixture -Algorithm SHA256).Hash
    $env:SURFACE_APP_ID = 'dev.surfacephp.teststorage.' + [Guid]::NewGuid().ToString('N')
    $storage = "$bundle-Storage"
    Invoke-Surface @('build', $project, $storage) 'Native app installed'
    $dll = Join-Path $storage 'app-plugins/surface_plugin_secure_storage.dll'
    $result.storage = (Get-FileHash -LiteralPath $dll -Algorithm SHA256).Hash
    if ($result.storage -ne $assets.'windows/x64/surface_plugin_secure_storage.dll') {
        throw 'Unexpected packaged storage library'
    }
} finally { Pop-Location }
Move-Item -LiteralPath $project -Destination "$project-moved"
Move-Item -LiteralPath $sdk -Destination "$sdk-moved"
Move-Item -LiteralPath $kit -Destination "$kit-moved"
Test-Portable $bundle 'counter' 'Count: 2'
[IO.File]::WriteAllText((Join-Path $bundle 'app/app.php'), $extensions)
Test-Portable $bundle 'extensions' 'SQLite result: 42'
Test-Portable "$bundle-Device" 'device' 'Device: windows'
$env:LOCALAPPDATA = Join-Path $testDir 'temporary-profile'
New-Item -ItemType Directory -Path $env:LOCALAPPDATA | Out-Null
$id = Join-Path $storage 'app-id'
$appId = [IO.File]::ReadAllText($id).Trim()
if ($appId -cne $env:SURFACE_APP_ID) { throw 'Unexpected app identifier' }
$env:SURFACE_APP_ID = $null
$env:SURFACE_STORAGE_PROBE = 'create'
Test-Portable $storage 'create' 'Storage result: Created'
$entries = @(Get-ChildItem -LiteralPath $env:LOCALAPPDATA -Filter '*.dpapi' -File -Recurse)
if ($entries.Count -ne 1 -or $entries[0].Length -eq 0) { throw 'Expected a single test record' }
try {
    [IO.File]::WriteAllText($id, "$appId.other")
    $env:SURFACE_STORAGE_PROBE = 'absent'
    Test-Portable $storage 'isolated' 'Storage result: Isolated'
} finally {
    [IO.File]::WriteAllText($id, $appId)
}
$env:SURFACE_STORAGE_PROBE = 'remove'
Test-Portable $storage 'restart-and-remove' 'Storage result: Removed'
if (Test-Path -LiteralPath $entries[0].FullName) { throw 'Test entry was not removed' }
$env:SURFACE_STORAGE_PROBE = 'absent'
Test-Portable $storage 'absent' 'Storage result: Isolated'
$result.status = 'PASS'
Write-Host 'Windows Native CLI, Device, portable startup and DPAPI restart/isolation passed'
} finally {
    foreach ($key in $saved.Keys) { [Environment]::SetEnvironmentVariable($key, $saved[$key], 'Process') }
    $result | ConvertTo-Json -Depth 6 | Set-Content -LiteralPath (Join-Path $testDir 'runtime.json') -Encoding UTF8
}

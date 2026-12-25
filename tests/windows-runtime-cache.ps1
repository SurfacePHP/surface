param([Parameter(Mandatory=$true)][string]$Archives)
# Exercise the SDK preparation step before spending time on MSVC. Use
# local, authenticated PHP distributions even for the simulated cache miss.
$ErrorActionPreference = 'Stop'
$source = (Resolve-Path -LiteralPath $Archives).ProviderPath
$windows = (Resolve-Path -LiteralPath "$PSScriptRoot/../platform/windows").ProviderPath
$temp = Join-Path ([IO.Path]::GetTempPath()) ("surface cache " + [guid]::NewGuid().ToString('N'))
$cache = Join-Path $temp '.surface/windows/php-8.5.12'
$zip = 'php-8.5.12-nts-Win32-vs17-x64.zip'
$headers = 'php-devel-pack-8.5.12-nts-Win32-vs17-x64.zip'
$build = Join-Path $temp 'platform/windows'
$requests = [Collections.Generic.List[string]]::new()
function Invoke-WebRequest([string]$Uri, [string]$OutFile) {
    $name = [IO.Path]::GetFileName($Uri)
    if ($Uri -cne "https://windows.php.net/downloads/releases/archives/$name" -or
        $name -cnotin @($zip, $headers)) { throw 'Unexpected download' }
    $requests.Add($name)
    Copy-Item -LiteralPath "$source/$name" -Destination $OutFile
}
function cargo {
    foreach ($path in $zip, $headers, 'runtime/php8embed.lib', 'devel/php-8.5.12-devel-vs17-x64/include/main/php.h') {
        if (-not (Test-Path -LiteralPath "$cache/$path" -PathType Leaf)) { throw "Missing before Cargo: $path" }
    }
    if ($env:CARGO_ENCODED_RUSTFLAGS -notlike '*/MANIFEST:EMBED*/MANIFESTINPUT:*utf8.manifest') {
        throw 'Missing UTF-8 host manifest'
    }
    throw 'Verified inputs at Cargo boundary'
}
function Test-Build([string]$Expected) {
    try {
        & "$build/build-sdk.ps1"
        throw 'Unexpected build completion'
    } catch {
        if ($_.Exception.Message -notlike $Expected) { throw }
    }
}
try {
    New-Item -ItemType Directory -Path $cache,$build | Out-Null
    foreach ($file in 'build-sdk.ps1', 'build-runtime.ps1', 'utf8.manifest') {
        Copy-Item -LiteralPath "$windows/$file" -Destination $build
    }
    & "$build/build-runtime.ps1" -ArchivesOnly
    if ($requests.Count -ne 2 -or (Test-Path -LiteralPath "$cache/runtime")) { throw 'Wrong cache contents' }
    $requests.Clear()
    Test-Build 'Verified inputs at Cargo boundary'
    if ($requests.Count) { throw 'Warm cache downloaded PHP again' }
    if ($env:OS -eq 'Windows_NT') {
        & "$PSScriptRoot/windows-php.ps1" -Runtime "$cache/runtime" -Work $temp
    }
    # The original cache had only expanded runtime and headers. Restore
    # just that state and check that the SDK can still authenticate its DLLs.
    Remove-Item -LiteralPath "$cache/$zip","$cache/$headers"
    Test-Build 'Verified inputs at Cargo boundary'
    if ($requests.Count -ne 2) { throw 'Incomplete cache was reused' }
    $requests.Clear()
    [IO.File]::AppendAllText("$cache/$zip", 'broken runtime')
    Test-Build 'SHA256 mismatch:*'
    Copy-Item -LiteralPath "$source/$zip" -Destination "$cache/$zip" -Force
    [IO.File]::AppendAllText("$cache/$headers", 'broken headers')
    Test-Build 'SHA256 mismatch:*'
    if ($requests.Count) { throw 'Replaced an untrusted cache without reporting it' }
    Write-Host 'Windows PHP: archive-only cache, warm hit, missing ZIPs and two checksum failures passed'
} finally {
    if (Test-Path -LiteralPath $temp) { Remove-Item -LiteralPath $temp -Recurse -Force }
}

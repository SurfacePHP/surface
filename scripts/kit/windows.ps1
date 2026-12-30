$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $true
if ($env:RUNNER_ENVIRONMENT -cne 'github-hosted' -or $env:GITHUB_REPOSITORY -cne 'SurfacePHP/surface' -or
    $env:GH_TOKEN -or $env:GITHUB_TOKEN -or !$IsWindows -or $env:KIT_NAME -cnotlike 'SurfacePHP-*-windows-x64') {
    throw 'Disposable Windows runner required'
}
$out = Join-Path $env:RUNNER_TEMP 'rehearsal'
Set-Location -LiteralPath (Join-Path $out "clean/$env:KIT_NAME")
function Confirm-Checksums {
    Get-Content -LiteralPath .\SHA256SUMS | ForEach-Object {
        $hash, $name = $_ -split '  ', 2
        if ((Get-FileHash -Algorithm SHA256 -LiteralPath $name).Hash -ne $hash) {
            throw "Different file: $name"
        }
    }
}
Confirm-Checksums
$sdk = Join-Path $out 'shortcut-sdk'
.\install.ps1 -From $PWD.Path -Destination $sdk
$version = & "$sdk/surface.cmd" --version
if ($version -cne "SurfacePHP $env:KIT_VERSION") { throw 'Wrong installed SDK' }
$check = & "$sdk/surface.cmd" check .\examples\nsh-shortcut | Out-String
if ($LASTEXITCODE -ne 0 -or -not $check.Contains('Unassigned')) { throw 'Shortcut project failed' }
Write-Host 'PASS ShortcutInput: Unassigned'
$work = Join-Path $out 'portable'
.\checks\windows-kit.ps1 -Release $PWD.Path -Work $work -Runtime
$result = Get-Content (Join-Path $work 'runtime.json') -Raw | ConvertFrom-Json
if ($result.status -cne 'PASS' -or $result.cases.Count -ne 7 -or
    ($result.cases.case -join ',') -cne 'counter,extensions,device,create,isolated,restart-and-remove,absent' -or
    @($result.cases | Where-Object status -cne 'PASS').Count -ne 0) { throw 'Incomplete Windows runtime observations' }
Confirm-Checksums
Write-Host 'PASS Windows clean kit, seven portable launches'

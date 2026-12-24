param([Parameter(Mandatory=$true)][string]$Sdk)
$ErrorActionPreference = 'Stop'
$cli = Join-Path (Resolve-Path $Sdk).Path 'surface.cmd'
$templates = (Resolve-Path "$PSScriptRoot/../templates").Path
$work = Join-Path ([IO.Path]::GetTempPath()) ('surface-installer-' + [Guid]::NewGuid())
$settings = @{
    SURFACE_APP_ID = 'dev.surfacephp.installer-test-' + [Guid]::NewGuid().ToString('N')
    SURFACE_APP_LABEL = 'Installer test ' + [Guid]::NewGuid().ToString('N')
    SURFACE_APP_VERSION = '1.2.3'
    SURFACE_APP_PUBLISHER = 'Surface Test'
}
$installed = Join-Path $env:LOCALAPPDATA "Programs/$($settings.SURFACE_APP_ID)"
$entry = "HKCU:\Software\Microsoft\Windows\CurrentVersion\Uninstall\$($settings.SURFACE_APP_ID)"
$previous = @{}
function Assert($condition, $message) { if (-not $condition) { throw $message } }
# Setup is a window program, so PowerShell only waits for it when asked to.
function Invoke-Setup($path) {
    $process = Start-Process $path -ArgumentList '--silent' -PassThru -Wait
    Assert ($process.ExitCode -eq 0) "$path failed with $($process.ExitCode)"
}
New-Item -ItemType Directory $work | Out-Null
try {
    foreach ($key in $settings.Keys) {
        $previous[$key] = [Environment]::GetEnvironmentVariable($key)
        [Environment]::SetEnvironmentVariable($key, $settings[$key])
    }
    & $cli build $templates "$work/Setup" --platform windows --installer
    Assert ($LASTEXITCODE -ne 0 -and -not (Test-Path "$work/Setup*")) 'Accepted a setup name without .exe'

    & $cli build $templates "$work/Setup.exe" --platform windows --installer
    Assert ($LASTEXITCODE -eq 0) 'Installer build failed'
    Assert (Test-Path "$work/Setup.exe" -PathType Leaf) 'No setup program'
    Assert (@(Get-ChildItem $work -Force).Count -eq 1) 'The build left other files behind'

    & $cli build $templates "$work/Setup.exe" --platform windows --installer
    Assert ($LASTEXITCODE -ne 0) 'Replaced an existing setup program'

    Copy-Item $templates "$work/hello" -Recurse
    & $cli build "$work/hello" --installer
    Assert ($LASTEXITCODE -eq 0 -and (Test-Path "$work/hello-setup.exe")) 'No setup program beside the project'

    Invoke-Setup "$work/Setup.exe"
    foreach ($file in 'app.exe', 'php8.dll', 'app/app.php', 'uninstall.exe') {
        Assert (Test-Path "$installed/$file") "Not installed: $file"
    }
    $details = Get-ItemProperty $entry
    Assert ($details.DisplayName -eq $settings.SURFACE_APP_LABEL) 'Wrong name'
    Assert ($details.DisplayVersion -eq '1.2.3') 'Wrong version'
    Assert ($details.Publisher -eq 'Surface Test') 'Wrong publisher'

    Invoke-Setup "$installed/uninstall.exe"
    Assert (-not (Test-Path $installed)) 'Files remain after uninstalling'
    Assert (-not (Test-Path $entry)) 'The application is still listed after uninstalling'
    Write-Host 'Windows installer passed'
} finally {
    if (Test-Path "$installed/uninstall.exe") { Start-Process "$installed/uninstall.exe" '--silent' -Wait }
    foreach ($key in $previous.Keys) { [Environment]::SetEnvironmentVariable($key, $previous[$key]) }
    Remove-Item -LiteralPath $work -Recurse -Force
}

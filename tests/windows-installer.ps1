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

    # Virus scanners hold files that were just written, also after the setup program is finished.
    $scanner = Start-Job -ArgumentList $work {
        param($work)
        while (-not ($file = Get-Item "$work/.surface-build-*/app/app.php" -Force -ErrorAction SilentlyContinue)) { Start-Sleep -Milliseconds 20 }
        $held = [IO.File]::Open($file.FullName, 'Open', 'Read', 'Read')
        while (-not (Test-Path "$work/Scanned.exe")) { Start-Sleep -Milliseconds 20 }
        Start-Sleep -Seconds 2
        $held.Dispose()
    }
    # The job must be waiting before the build makes the folder.
    while ($scanner.State -eq 'NotStarted') { Start-Sleep -Milliseconds 50 }
    & $cli build $templates "$work/Scanned.exe" --platform windows --format exe
    Assert ($LASTEXITCODE -eq 0) 'The build failed because a scanner held a file'
    if (!($scanner | Wait-Job -Timeout 30)) { throw 'Scanner did not observe the staged project.' }
    $scanner | Receive-Job
    Assert (-not (Get-ChildItem $work -Force -Filter '.surface-build-*')) 'The build left its working folder behind'

    Copy-Item $templates "$work/hello" -Recurse
    # Fits in the project, but passes Windows' limit of 260 characters in the longer working folder.
    $deep = "$work/hello/" + 'd' * 60
    New-Item -ItemType Directory $deep | Out-Null
    Set-Content ("$deep/" + 'f' * (240 - $deep.Length) + '.txt') 'deep'
    & $cli build "$work/hello" --installer
    Assert ($LASTEXITCODE -eq 0 -and (Test-Path "$work/hello-setup.exe")) 'No setup program for a project with long paths'
    Assert (-not (Get-ChildItem $work -Force -Filter '.surface-build-*')) 'The build left long paths behind'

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
    if ($scanner) { Remove-Job -Job $scanner -Force }
    if (Test-Path "$installed/uninstall.exe") { Start-Process "$installed/uninstall.exe" '--silent' -Wait }
    foreach ($key in $previous.Keys) { [Environment]::SetEnvironmentVariable($key, $previous[$key]) }
    Remove-Item -LiteralPath $work -Recurse -Force
}

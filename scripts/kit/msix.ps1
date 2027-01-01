$ErrorActionPreference = 'Stop'
if ($env:RUNNER_ENVIRONMENT -ne 'github-hosted' -or $env:GITHUB_REPOSITORY -ne 'SurfacePHP/surface' -or
    $env:GITHUB_EVENT_NAME -ne 'workflow_dispatch' -or $env:RUNNER_OS -ne 'Windows' -or
    ($env:GITHUB_REF -cne 'refs/heads/ci/v1-integration' -and
        $env:GITHUB_REF -cne "refs/heads/ci/rc/$env:KIT_VERSION" -and
        !($env:GITHUB_REF -ceq 'refs/heads/release/1.0.0' -and $env:KIT_VERSION -ceq '1.0.0')) -or
    $env:KIT_NAME -cnotlike 'SurfacePHP-*-windows-x64' -or
    $env:GH_TOKEN -or $env:GITHUB_TOKEN) { throw 'Requires the disposable verifier runner' }
$out = Join-Path $env:RUNNER_TEMP 'rehearsal'
$kit = Join-Path $out "clean\$env:KIT_NAME"
$sdk = Join-Path $out 'sdk'
$project = Join-Path $out 'Counter'
$id = 'dev.probe.' + [Guid]::NewGuid().ToString('N')
$env:SURFACE_APP_ID = $id
$env:SURFACE_APP_LABEL = "Probe $id"
$env:COMPOSER_HOME = Join-Path $out 'composer'
$env:SURFACE_DATA_DIR = Join-Path $out 'data'
$cli = "$sdk\surface.cmd"
if (Get-AppxPackage -Name $id) { throw 'Existing package' }
& "$kit\install.ps1" -From $kit -Destination $sdk
& $cli new $project
if ($LASTEXITCODE) { throw 'Project creation failed' }
$source = [IO.File]::ReadAllText("$project\app.php")
$increment = 'fn () => $count->value++'
if (!$source.Contains('Hello, SurfacePHP!') -or !$source.Contains($increment)) { throw 'Unexpected template' }
# WindowsApps executables must be activated by their registered app ID. Use
# the shell API to pass --check and get the PID, without changing any ACL.
Add-Type -TypeDefinition @'
using System;
using System.Runtime.InteropServices;
[ComImport, Guid("45BA127D-10A8-46EA-8AB7-56EA9078943C")]
class ActivationManager {}
[ComImport, Guid("2E941141-7F97-4756-BA1D-9DECDE894A3D"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
interface IApplicationActivationManager {
    void ActivateApplication([MarshalAs(UnmanagedType.LPWStr)] string app,
        [MarshalAs(UnmanagedType.LPWStr)] string args, uint options, out uint process);
}
public static class ProbeLauncher {
    public static uint Launch(string id) {
        var manager = (IApplicationActivationManager)new ActivationManager();
        uint process;
        manager.ActivateApplication(id, "--check", 0, out process);
        return process;
    }
}
'@
# Shell activation has no redirected standard handles. Record each actual
# runtime click in the disposable workspace and bind it to the returned PID.
$probe = @'
static function () use ($count) {
        ++$count->value;
        $dir = '__OUT__';
        if (is_file("$dir/armed")) {
            // Keep a fast first click alive until the harness has a process handle.
            $deadline = microtime(true) + 10;
            while (!is_file("$dir/__VERSION__.attached") && microtime(true) < $deadline) {
                usleep(20000);
            }
            $record = ['pid'=>getmypid(), 'entry'=>__FILE__, 'app'=>getenv('SURFACE_APP_ID'),
                'version'=>'__VERSION__', 'text'=>"Count: {$count->value}"];
            file_put_contents("$dir/__VERSION__.log", json_encode($record, JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
        }
    }
'@
$probe = $probe.Replace('__OUT__', $out.Replace('\','/').Replace("'", "\'"))
$events = @()
$cert = New-SelfSignedCertificate -Type CodeSigningCert -Subject "CN=$id" -CertStoreLocation 'Cert:\CurrentUser\My' `
    -NotAfter (Get-Date).AddDays(1) -KeyExportPolicy NonExportable
$thumb = $cert.Thumbprint
try {
    Export-Certificate -Cert $cert -FilePath "$out\test.cer" | Out-Null
    Import-Certificate -FilePath "$out\test.cer" -CertStoreLocation 'Cert:\LocalMachine\Root' | Out-Null
    $env:SURFACE_WINDOWS_CERT_THUMBPRINT = $thumb
    $env:SURFACE_MSIX_PUBLISHER = $cert.Subject
    foreach ($version in '1.2.3','1.2.4') {
        $env:SURFACE_APP_VERSION = $version
        $code = $source.Replace('Hello, SurfacePHP!', "Installed $version").Replace($increment, $probe.Replace('__VERSION__', $version))
        [IO.File]::WriteAllText("$project\app.php", $code)
        & $cli build $project "$out\$version.msix" --platform windows --format msix --release
        if ($LASTEXITCODE) { throw "Build failed: $version" }
    }
    Move-Item $project "$project-moved"
    Move-Item $sdk "$sdk-moved"
    Move-Item $kit "$kit-moved"
    New-Item -ItemType File "$out\armed" | Out-Null
    foreach ($version in '1.2.3','1.2.4') {
        $file = "$out\$version.msix"
        $hash = (Get-FileHash -LiteralPath $file).Hash
        Add-AppxPackage -Path $file -ErrorAction Stop
        $installed = @(Get-AppxPackage -Name $id)
        if ($installed.Count -ne 1 -or $installed[0].Publisher -ne $cert.Subject -or
            $installed[0].Version.ToString() -ne "$version.0" -or $installed[0].Status -ne 'Ok') {
            throw "Unexpected installed identity: $version"
        }
        $app = $installed[0].InstallLocation
        $info = Get-Content -Raw -LiteralPath "$app\app-info.json" -Encoding UTF8 | ConvertFrom-Json
        if ($info.id -cne $id -or $info.version -cne $version -or $info.build -ne 1 -or
            $info.name -cne $env:SURFACE_APP_LABEL -or $info.development -ne $false) {
            throw "Mismatched installed MSIX metadata: $version"
        }
        $signature = Get-AuthenticodeSignature -LiteralPath "$app\app.exe"
        if ($signature.Status -ne 'Valid' -or $signature.SignerCertificate.Thumbprint -ne $thumb) {
            throw 'Wrong installed signature'
        }
        if (Test-Path "$out\$version.log") { throw 'Unexpected prior click log' }
        $appId = $installed[0].PackageFamilyName + '!App'
        $activated = [ProbeLauncher]::Launch($appId)
        Write-Host "Activated $appId PID $activated"
        if (!$activated) { throw 'No activated process' }
        $process = [Diagnostics.Process]::GetProcessById($activated)
        try {
            $null = $process.Handle
            New-Item -ItemType File "$out\$version.attached" | Out-Null
            if (!$process.WaitForExit(45000)) { $process.Kill(); throw 'MSIX launch timed out' }
            if ($process.ExitCode -ne 0) { throw "Installed app failed: $version exit $($process.ExitCode)" }
            $rows = @(Get-Content -LiteralPath "$out\$version.log" | ForEach-Object { $_ | ConvertFrom-Json })
            if ($rows.Count -ne 2 -or ($rows.text -join ',') -cne 'Count: 1,Count: 2') { throw 'Wrong click sequence' }
            foreach ($row in $rows) {
                if ($row.pid -ne $activated -or $row.version -cne $version -or $row.app -cne $id -or
                    $row.entry -ne "$app\app\app.php") { throw 'Mismatched MSIX launch' }
            }
        } finally { $process.Dispose() }
        $events += [ordered]@{version=$version; sha256=$hash; installed=$installed[0].PackageFullName; pid=$activated; count=2}
        Write-Host "PASS installed MSIX $version.0, Count: 2, SHA-256 $hash"
    }
    $rejected = $false
    try { Add-AppxPackage -Path "$out\1.2.3.msix" -ErrorAction Stop }
    catch { if ("$_" -notmatch '80073D06') { throw }; $rejected = $true }
    if (!$rejected -or (Get-AppxPackage -Name $id).Version.ToString() -ne '1.2.4.0') { throw 'Downgrade check failed' }
} finally {
    try {
        Get-AppxPackage -Name $id | Where-Object { $_.Publisher -eq $cert.Subject } | Remove-AppxPackage
    } finally {
        try {
            if (Test-Path "Cert:\LocalMachine\Root\$thumb") { Remove-Item -LiteralPath "Cert:\LocalMachine\Root\$thumb" }
        } finally {
            Remove-Item -LiteralPath "Cert:\CurrentUser\My\$thumb" -DeleteKey
            Remove-Item -LiteralPath "$out\test.cer" -ErrorAction SilentlyContinue
        }
    }
}
if ((Get-AppxPackage -Name $id) -or (Test-Path "Cert:\LocalMachine\Root\$thumb") -or
    (Test-Path "Cert:\CurrentUser\My\$thumb")) { throw 'Incomplete MSIX cleanup' }
[ordered]@{format='msix'; id=$id; builds=$events; downgrade='rejected'; cleanup=$true; signing='temporary'} |
    ConvertTo-Json -Depth 5 | Set-Content -LiteralPath "$out\deployment.json" -Encoding UTF8
Write-Host 'PASS MSIX: install, upgrade, runtime, downgrade rejection and removal'

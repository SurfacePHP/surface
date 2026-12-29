$ErrorActionPreference = 'Stop'
if ($env:RUNNER_ENVIRONMENT -ne 'github-hosted' -or $env:GITHUB_REPOSITORY -ne 'SurfacePHP/surface' -or
    $env:GITHUB_REF -ne 'refs/heads/ci/verify-rc6' -or $env:RUNNER_OS -ne 'Windows' -or
    $env:GH_TOKEN -or $env:GITHUB_TOKEN) { throw 'Requires the disposable verifier runner' }
$out = Join-Path $env:RUNNER_TEMP 'rehearsal'
$kit = Join-Path $out 'clean\SurfacePHP-1.0.0-rc.6-windows-x64'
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
if (!$source.Contains('Hello, SurfacePHP!')) { throw 'Unexpected template' }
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
        [IO.File]::WriteAllText("$project\app.php", $source.Replace('Hello, SurfacePHP!', "Installed $version"))
        & $cli build $project "$out\$version.msix" --platform windows --format msix --release
        if ($LASTEXITCODE) { throw "Build failed: $version" }
    }
    Move-Item $project "$project-moved"
    Move-Item $sdk "$sdk-moved"
    Move-Item $kit "$kit-moved"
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
        $signature = Get-AuthenticodeSignature -LiteralPath "$app\app.exe"
        if ($signature.Status -ne 'Valid' -or $signature.SignerCertificate.Thumbprint -ne $thumb) {
            throw 'Wrong installed signature'
        }
        $process = Start-Process -FilePath "$app\app.exe" -ArgumentList '--check' -PassThru `
            -RedirectStandardOutput "$out\$version.log" -RedirectStandardError "$out\$version.err"
        try {
            if (!$process.WaitForExit(45000)) { $process.Kill(); throw 'MSIX launch timed out' }
            $process.WaitForExit()
            $snapshot = [IO.File]::ReadAllText("$out\$version.log")
            if ($process.ExitCode -ne 0 -or !$snapshot.Contains("Installed $version") -or !$snapshot.Contains('Count: 2')) {
                throw "Installed app failed: $version"
            }
        } finally { $process.Dispose() }
        $events += [ordered]@{version=$version; sha256=$hash; installed=$installed[0].PackageFullName; count=2}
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

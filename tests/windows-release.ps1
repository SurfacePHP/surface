param([Parameter(Mandatory=$true)][string]$Sdk)
$ErrorActionPreference = 'Stop'
$cli = Join-Path (Resolve-Path $Sdk).Path 'surface.cmd'
$work = Join-Path ([IO.Path]::GetTempPath()) ('surface-sign-' + [Guid]::NewGuid())
$output = Join-Path $work 'Signed app'
$previous = $env:SURFACE_WINDOWS_CERT_THUMBPRINT
$previousSubject = $env:SURFACE_MSIX_PUBLISHER
$previousID = $env:SURFACE_APP_ID
$previousLabel = $env:SURFACE_APP_LABEL
$previousVersion = $env:SURFACE_APP_VERSION
$previousBuild = $env:SURFACE_APP_BUILD
$cert = $null
New-Item -ItemType Directory $work | Out-Null
try {
    $env:SURFACE_WINDOWS_CERT_THUMBPRINT = 'invalid'
    & $cli build templates $output --platform windows --release
    if ($LASTEXITCODE -eq 0 -or (Test-Path $output)) { throw 'Accepted invalid thumbprint' }
    if ($env:GITHUB_ACTIONS -eq 'true' -and $env:RUNNER_ENVIRONMENT -eq 'github-hosted') {
        # Only trust a test certificate on disposable hosted VMs.
        $cert = New-SelfSignedCertificate -Type CodeSigningCert -Subject "CN=Surface Test $([Guid]::NewGuid())" `
            -CertStoreLocation 'Cert:\CurrentUser\My' -NotAfter (Get-Date).AddDays(1) -KeyExportPolicy NonExportable
        Export-Certificate -Cert $cert -FilePath "$work/test.cer" | Out-Null
        Import-Certificate -FilePath "$work/test.cer" -CertStoreLocation 'Cert:\LocalMachine\Root' | Out-Null
        $env:SURFACE_WINDOWS_CERT_THUMBPRINT = $cert.Thumbprint
    } else {
        if (-not $previous) { throw 'Supply a test signing identity outside hosted CI.' }
        $env:SURFACE_WINDOWS_CERT_THUMBPRINT = $previous
    }
    $env:SURFACE_APP_BUILD = '42'
    $env:SURFACE_APP_VERSION = '1.2.3'
    & $cli build templates $output --platform windows --release
    if ($LASTEXITCODE -ne 0) { throw 'Windows release failed' }
    $metadata = Get-Content -Raw -LiteralPath "$output/app-info.json" | ConvertFrom-Json
    if ($metadata.id -cne (Get-Content -Raw -LiteralPath "$output/app-id").Trim() -or
        $metadata.name -cne (Get-Content -Raw -LiteralPath "$output/app-name").Trim() -or
        $metadata.version -cne '1.2.3' -or $metadata.build -ne 42 -or $metadata.development -ne $false) {
        throw 'Wrong Windows release metadata'
    }
    $signature = Get-AuthenticodeSignature -LiteralPath "$output/app.exe"
    if ($signature.Status -ne 'Valid' -or $signature.SignerCertificate.Thumbprint -ne $env:SURFACE_WINDOWS_CERT_THUMBPRINT) {
        throw 'Unexpected Authenticode signature'
    }
    & $cli build templates "$work/Setup.exe" --platform windows --release --installer
    if ($LASTEXITCODE -ne 0) { throw 'Windows installer release failed' }
    $signature = Get-AuthenticodeSignature -LiteralPath "$work/Setup.exe"
    if ($signature.Status -ne 'Valid' -or $signature.SignerCertificate.Thumbprint -ne $env:SURFACE_WINDOWS_CERT_THUMBPRINT) {
        throw 'Unexpected installer signature'
    }
    if (Test-Path "$output/test.cer") { throw 'Test certificate copied to package' }
    if ($cert) {
        $env:SURFACE_MSIX_PUBLISHER = $cert.Subject
        $env:SURFACE_APP_ID = 'dev.probe.' + [Guid]::NewGuid().ToString('N')
        $env:SURFACE_APP_LABEL = 'Package test ' + [Guid]::NewGuid().ToString('N')
        $env:SURFACE_APP_VERSION = '1.2.3'
        $dir = "$env:LOCALAPPDATA\Programs\$env:SURFACE_APP_ID.msi"
        function Package($format, $name) {
            & $cli build templates "$work\$name.$format" --platform windows --format $format --release
            if ($LASTEXITCODE) { throw "Could not create signed $format" }
        }
        function Msi($action, $name) {
            $process = Start-Process msiexec.exe -ArgumentList "$action `"$work\$name.msi`" /qn /norestart /l*v `"$work\$name.log`"" -PassThru -Wait
            if ($process.ExitCode) {
                Get-Content "$work\$name.log" -Tail 30
                throw "Windows Installer: $($process.ExitCode)"
            }
        }
        Package msix Setup
        $make = Get-ChildItem "${env:ProgramFiles(x86)}\Windows Kits\10\bin\10.*\x64\makeappx.exe" |
            Sort-Object FullName -Descending | Select-Object -First 1
        & $make.FullName unpack /p "$work\Setup.msix" /d "$work\unpacked"
        if ($LASTEXITCODE -or !(Test-Path "$work\unpacked\app\app.php")) { throw 'Missing MSIX project' }
        [xml]$manifest = Get-Content "$work\unpacked\AppxManifest.xml" -Raw
        if ($manifest.Package.Identity.Name -ne $env:SURFACE_APP_ID -or $manifest.Package.Identity.Version -ne '1.2.3.0') {
            throw 'Unexpected MSIX identity'
        }
        Package msi First
        Msi /i First
        $current = 'First'
        try {
            if (!(Test-Path "$dir\app\app.php")) { throw 'Missing installed MSI project' }
            Set-Content "$dir\notes.txt" 'mine'
            $env:SURFACE_APP_VERSION = '1.2.4'
            Package msi Next
            Msi /i Next
            $current = 'Next'
            if (!(Test-Path "$dir\app.exe") -or (Get-Content "$dir\notes.txt") -ne 'mine') { throw 'MSI upgrade failed' }
        } finally {
            Msi /x $current
        }
        if ((Test-Path "$dir\app.exe") -or (Get-Content "$dir\notes.txt") -ne 'mine') { throw 'MSI removal failed' }
        Remove-Item -LiteralPath "$dir\notes.txt"
    }
} finally {
    $env:SURFACE_MSIX_PUBLISHER = $previousSubject
    $env:SURFACE_APP_ID = $previousID
    $env:SURFACE_APP_LABEL = $previousLabel
    $env:SURFACE_APP_VERSION = $previousVersion
    $env:SURFACE_APP_BUILD = $previousBuild
    $env:SURFACE_WINDOWS_CERT_THUMBPRINT = $previous
    if ($cert) {
        Remove-Item -LiteralPath "Cert:\LocalMachine\Root\$($cert.Thumbprint)" -ErrorAction SilentlyContinue
        Remove-Item -LiteralPath "Cert:\CurrentUser\My\$($cert.Thumbprint)" -DeleteKey
    }
    Remove-Item -LiteralPath $work -Recurse -Force
}

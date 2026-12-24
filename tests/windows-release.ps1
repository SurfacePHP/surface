param([Parameter(Mandatory=$true)][string]$Sdk)
$ErrorActionPreference = 'Stop'
$cli = Join-Path (Resolve-Path $Sdk).Path 'surface.cmd'
$work = Join-Path ([IO.Path]::GetTempPath()) ('surface-sign-' + [Guid]::NewGuid())
$output = Join-Path $work 'Signed app'
$previous = $env:SURFACE_WINDOWS_CERT_THUMBPRINT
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
    & $cli build templates $output --platform windows --release
    if ($LASTEXITCODE -ne 0) { throw 'Windows release failed' }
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
} finally {
    $env:SURFACE_WINDOWS_CERT_THUMBPRINT = $previous
    if ($cert) {
        Remove-Item -LiteralPath "Cert:\LocalMachine\Root\$($cert.Thumbprint)" -ErrorAction SilentlyContinue
        Remove-Item -LiteralPath "Cert:\CurrentUser\My\$($cert.Thumbprint)" -DeleteKey
    }
    Remove-Item -LiteralPath $work -Recurse -Force
}

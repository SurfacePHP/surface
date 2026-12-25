param([Parameter(Mandatory=$true)][string]$Executable)
$ErrorActionPreference = 'Stop'
$thumb = $env:SURFACE_WINDOWS_CERT_THUMBPRINT
if ($thumb -notmatch '^[0-9a-f]{40}$') { throw 'Set SURFACE_WINDOWS_CERT_THUMBPRINT to a code signing certificate thumbprint.' }
# -NoProfile sessions do not autoload the Cert: provider on path lookup.
Import-Module "$PSHOME\Modules\Microsoft.PowerShell.Security\Microsoft.PowerShell.Security.psd1" -ErrorAction Stop
$cert = Get-Item -LiteralPath "Cert:\CurrentUser\My\$thumb"
if (-not $cert.HasPrivateKey) { throw 'The signing certificate has no private key.' }
$sign = @{Certificate=$cert; HashAlgorithm='SHA256'}
if ($env:SURFACE_WINDOWS_TIMESTAMP_URL) { $sign.TimestampServer = $env:SURFACE_WINDOWS_TIMESTAMP_URL }
$result = Set-AuthenticodeSignature -LiteralPath $Executable @sign
$checked = Get-AuthenticodeSignature -LiteralPath $Executable
if ($result.Status -ne 'Valid' -or $checked.Status -ne 'Valid' -or $checked.SignerCertificate.Thumbprint -ne $thumb) {
    throw "Authenticode verification failed: $($checked.StatusMessage)"
}

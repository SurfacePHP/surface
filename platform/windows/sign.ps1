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
if ($Executable -like '*.msix' -or $Executable -like '*.msi') {
    $tool = Get-ChildItem "${env:ProgramFiles(x86)}\Windows Kits\10\bin\10.*\x64\signtool.exe" |
        Sort-Object FullName -Descending | Select-Object -First 1
    if (!$tool) { throw 'Package signing requires SignTool in the Windows SDK.' }
    $options = @('sign','/sha1',$thumb,'/fd','SHA256')
    if ($env:SURFACE_WINDOWS_TIMESTAMP_URL) { $options += '/tr',$env:SURFACE_WINDOWS_TIMESTAMP_URL,'/td','SHA256' }
    & $tool.FullName @options $Executable
    if ($LASTEXITCODE) { throw 'Package signing failed; for MSIX check SURFACE_MSIX_PUBLISHER against the certificate subject.' }
    & $tool.FullName verify /pa $Executable
    if ($LASTEXITCODE) { throw 'Package verification failed.' }
    exit 0
}
$result = Set-AuthenticodeSignature -LiteralPath $Executable @sign
$checked = Get-AuthenticodeSignature -LiteralPath $Executable
if ($result.Status -ne 'Valid' -or $checked.Status -ne 'Valid' -or $checked.SignerCertificate.Thumbprint -ne $thumb) {
    throw "Authenticode verification failed: $($checked.StatusMessage)"
}

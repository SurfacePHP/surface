# Exercise real Windows sharing violations without touching a user installation.
$ErrorActionPreference = 'Stop'
$work = Join-Path ([IO.Path]::GetTempPath()) ("surface rollback " + [Guid]::NewGuid())
$sdk = Join-Path $work 'test sdk'
$backup = Join-Path $work '.test sdk.previous'
$entry = (Resolve-Path "$PSScriptRoot/../scripts/update-sdk.php").Path
$php = (Get-Command php.exe).Source
Add-Type -TypeDefinition @'
using System.Runtime.InteropServices;
using Microsoft.Win32.SafeHandles;
public static class SdkFolder {
    [DllImport("kernel32.dll", CharSet=CharSet.Unicode, ExactSpelling=true, SetLastError=true)]
    public static extern SafeFileHandle CreateFileW(string name, uint access, uint share,
        System.IntPtr security, uint creation, uint flags, System.IntPtr template);
}
'@
function Layout($path, $version) {
    New-Item -ItemType Directory -Path "$path/templates" -Force | Out-Null
    foreach ($name in 'surface.cmd','surface-native.exe','php.exe','cli.php','update-sdk.php',
                      'plugins.php','templates/app.php','templates/composer.json','sdk-version') {
        [IO.File]::WriteAllText("$path/$name", $version)
    }
}
try {
    Layout $sdk '1.0.0-rc.3'
    Layout $backup '1.0.0-rc.2'
    foreach ($release in $false, $true) {
        # A metadata-only handle (access 0) does not participate in share checks.
        # Request FILE_LIST_DIRECTORY and share read/write but not delete.
        $held = [SdkFolder]::CreateFileW($sdk, 1, 3, [IntPtr]::Zero, 3, 0x02000000, [IntPtr]::Zero)
        if ($held.IsInvalid) { throw 'Cannot open the SDK directory' }
        try {
            # Confirm DELETE access is blocked before asking PHP to swap the SDKs.
            $probe = [SdkFolder]::CreateFileW($sdk, 0x10000, 7, [IntPtr]::Zero, 3, 0x02000000, [IntPtr]::Zero)
            if (!$probe.IsInvalid) {
                $probe.Dispose()
                throw 'The fixture allowed DELETE access while the SDK directory was held.'
            }
            $probe.Dispose()
            $start = [Diagnostics.ProcessStartInfo]::new($php, "`"$entry`" --sdk `"$sdk`" --rollback")
            $start.UseShellExecute = $false
            $start.RedirectStandardError = $true
            $proc = [Diagnostics.Process]::Start($start)
            $first = $proc.StandardError.ReadLineAsync()
            if (!$first.Wait(12000)) { $proc.Kill(); throw 'No rollback diagnostics.' }
            if ($release) { $held.Dispose() }
            if (!$proc.WaitForExit(20000)) { $proc.Kill(); throw 'Rollback did not finish.' }
            $message = $first.Result + $proc.StandardError.ReadToEnd()
            if ($message -notlike "*Waiting for Windows to release the SDK directory: $sdk*" -or
                ($proc.ExitCode -eq 0) -ne $release -or
                (!$release -and $message -notmatch '\(code: (5|32|33)\)')) {
                throw "Unexpected rollback result (release=$release): $($proc.ExitCode) $message"
            }
        } finally { $held.Dispose() }
        $expected = if ($release) { '1.0.0-rc.2' } else { '1.0.0-rc.3' }
        $prior = if ($release) { '1.0.0-rc.3' } else { '1.0.0-rc.2' }
        if ((Get-Content "$sdk/sdk-version") -ne $expected -or (Get-Content "$backup/sdk-version") -ne $prior -or
            (Test-Path "$work/.test sdk.update-lock") -or (Get-ChildItem $work -Force -Filter '.surface-update-*')) {
            throw 'Rollback damaged a generation or left a lock.'
        }
    }
    Write-Host 'Locked rollback preserved both SDKs; transient lock recovered.'
} finally {
    if (Test-Path -LiteralPath $work) { Remove-Item -LiteralPath $work -Recurse -Force }
}

param(
    [Parameter(Position=0, Mandatory=$true)]
    [ValidateSet('run', 'check', 'new', 'build', 'update', 'upgrade')][string]$Command,
    [Parameter(Position=1)][string]$Project = '.',
    [Parameter(Position=2)][string]$Output,
    [switch]$NoReload,
    [switch]$Release,
    [switch]$Installer,
    [ValidateSet('bundle','exe','msi','msix')][string]$Format,
    [switch]$Check,
    [switch]$Rollback
)
$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
if (($Installer -or $Format) -and $Command -ne 'build') { throw 'Package options require build.' }

if ($Command -in @('update', 'upgrade')) {
    $options = @('--sdk', $root)
    if ($Project -ne '.') { $options += $Project }
    if ($Output) { $options += $Output }
    if ($Check) { $options += '--check' }
    if ($Rollback) { $options += '--rollback' }
    # Windows locks running executables. Run from a private copy outside the SDK.
    $temp = Join-Path ([IO.Path]::GetTempPath()) ('surface-update-' + [Guid]::NewGuid())
    New-Item -ItemType Directory $temp | Out-Null
    try {
        Copy-Item "$root/php.exe", "$root/*.dll", "$root/ext", "$root/php.ini",
            "$root/cli.php", "$root/update-sdk.php" $temp -Recurse
        & "$root/windows-php.ps1" "$temp/update-sdk.php" @options
        $code = $LASTEXITCODE
    } finally {
        Remove-Item -LiteralPath $temp -Recurse -Force
    }
    exit $code
}

# Keep the PowerShell entry point for scripts using named parameters.
$options = @($Command, $Project)
if ($Output) { $options += $Output }
if ($NoReload) { $options += '--no-reload' }
if ($Release) { $options += '--release' }
if ($Installer) { $options += '--installer' }
if ($Format) { $options += '--format', $Format }
& "$root/windows-php.ps1" "$root/windows-build.php" @options
exit $LASTEXITCODE

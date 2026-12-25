param([string]$EntryPoint)

# PHP initializes its INI search path and PHP_BINARY using narrow Win32
# strings. Keep that path ASCII, including for Composer and Studio children.
# Project paths, the script name, arguments and working directory stay intact.
$ErrorActionPreference = 'Stop'
$runtime = [IO.Path]::GetDirectoryName([IO.Path]::GetFullPath($EntryPoint))
$link = $null
$previous = @($env:PHPRC, $env:SURFACE_PHP_EXTENSION_DIR, $env:PHP_INI_SCAN_DIR)
try {
    if ($runtime -match '[^\x20-\x7e]') {
        $temp = [IO.Path]::GetTempPath()
        if ($temp -match '[^\x20-\x7e]') {
            $fs = New-Object -ComObject Scripting.FileSystemObject
            $temp = $fs.GetFolder($temp).ShortPath
        }
        if (-not $temp -or $temp -match '[^\x20-\x7e]' -or $temp -notmatch '^[A-Za-z]:[\\/]') {
            throw 'Set TEMP to a private local directory with an ASCII path for Windows PHP.'
        }
        $alias = Join-Path $temp ('surface-php-' + [guid]::NewGuid().ToString('N'))
        $link = New-Item -ItemType Junction -Path $alias -Target $runtime
        $runtime = $alias
    }
    $env:PHP_INI_SCAN_DIR = $null
    $env:PHPRC = Join-Path $runtime 'php.ini'
    $env:SURFACE_PHP_EXTENSION_DIR = Join-Path $runtime 'ext'
    & "$runtime/php.exe" $EntryPoint @args
    $code = $LASTEXITCODE
} finally {
    $env:PHPRC, $env:SURFACE_PHP_EXTENSION_DIR, $env:PHP_INI_SCAN_DIR = $previous
    # Never traverse or recursively remove the target.
    if ($link) { [IO.Directory]::Delete($alias) }
}
exit $code

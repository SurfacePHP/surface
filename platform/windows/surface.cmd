@echo off
setlocal DisableDelayedExpansion
set "ps=%SystemRoot%\System32\WindowsPowerShell\v1.0\powershell.exe"
if /I "%~1"=="update" goto update
if /I "%~1"=="upgrade" goto update
if /I "%~1"=="--version" goto version
if /I "%~1"=="--help" goto help
if /I "%~1"=="help" goto help
if "%~1"=="" goto help
if /I "%~1"=="--nsh-api" goto catalog
if /I "%~1"=="--nsh-components" goto catalog
rem Windows PHP reads PHPRC and extension_dir before switching to UTF-8.
rem Prefer the short path; on volumes without 8.3 names use a temporary alias.
set "PHPRC=%~sdp0php.ini"
set "SURFACE_PHP_EXTENSION_DIR=%~sdp0ext"
set "PHP_INI_SCAN_DIR="
set _surface_php="%~sdp0php.exe"
%_surface_php% -n -r "exit((int)preg_match('/[^\x20-\x7e]/',getenv('PHPRC')));"
if errorlevel 1 set _surface_php="%ps%" -NoProfile -ExecutionPolicy Bypass -File "%~dp0windows-php.ps1"
if /I "%~1"=="go" goto go
if /I "%~1"=="studio" goto studio
if /I "%~1"=="plugin" goto plugin
if /I "%~1"=="dev" goto go
if /I "%~1"=="check" if /I "%~2"=="--platform" goto mobile
if /I "%~1"=="check" if /I "%~3"=="--platform" goto mobile
%_surface_php% "%~dp0windows-build.php" %*
exit /b %ERRORLEVEL%

:help
echo SurfacePHP for Windows x64
echo   surface new ^<directory^>
echo   surface check [project] [--platform android^|ios]
echo   surface run [project] [-NoReload]
echo   surface build [project] [output] [--platform windows] [--format bundle^|exe^|msi^|msix] [--release]
echo   --installer is an alias for --format exe
echo   surface plugin list ^| sync ^| update [--dry-run] ^| add ^<name^>... ^| remove ^<name^>...
echo   surface plugin new ^<name^> --android ^| --feature ^<name^>
echo   surface dev [project] [--port ^<port^>]
echo   surface studio [--no-open]
echo   surface update [--check] [version] ^| --rollback
exit /b 0

:studio
%_surface_php% "%~dp0studio.php" %2 %3
exit /b %ERRORLEVEL%

:plugin
%_surface_php% "%~dp0local-plugins.php" %*
exit /b %ERRORLEVEL%

:mobile
%_surface_php% "%~dp0mobile.php" %*
exit /b %ERRORLEVEL%

:catalog
"%~dp0surface-native.exe" %*
exit /b %ERRORLEVEL%

:update
if /I "%~2"=="--check" (
    "%ps%" -NoProfile -ExecutionPolicy Bypass -File "%~dp0surface.ps1" update -Check %3 %4
) else if /I "%~2"=="--rollback" (
    "%ps%" -NoProfile -ExecutionPolicy Bypass -File "%~dp0surface.ps1" update -Rollback %3 %4
) else (
    "%ps%" -NoProfile -ExecutionPolicy Bypass -File "%~dp0surface.ps1" update %2 %3 %4
)
exit /b %ERRORLEVEL%

:version
if not exist "%~dp0sdk-version" (
    echo SurfacePHP 0.1.0
) else (
    for /f "usebackq delims=" %%V in ("%~dp0sdk-version") do echo SurfacePHP %%V
)
exit /b 0

:go
%_surface_php% "%~dp0preview-server.php" %2 %3 %4 %5 %6 %7 %8 %9
exit /b %ERRORLEVEL%

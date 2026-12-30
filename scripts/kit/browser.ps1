$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $true
if ($env:RUNNER_ENVIRONMENT -cne 'github-hosted' -or $env:GITHUB_REPOSITORY -cne 'SurfacePHP/surface' -or
    $env:GH_TOKEN -or $env:GITHUB_TOKEN -or (!$IsWindows -and !$IsMacOS)) { throw 'Disposable desktop required' }
$out = Join-Path $env:RUNNER_TEMP 'rehearsal'
$kit = Join-Path $out "clean/$env:KIT_NAME"
$root = Join-Path $out 'browser'
$sdk = Join-Path $root 'sdk'
$project = Join-Path $root 'Project'
New-Item -ItemType Directory -Path $root | Out-Null
$env:COMPOSER_HOME = Join-Path $root 'composer'
if ($IsWindows) {
    & "$kit/install.ps1" -From $kit -Destination $sdk
    $cli = "$sdk/surface.cmd"
    $export = "$root/Export"
} else {
    $env:SURFACE_INSTALL_DIR = $sdk
    sh "$kit/install.sh" --from $kit
    $cli = "$sdk/surface"
    $export = "$root/Export.app"
}
& $cli new $project
Push-Location $project
try { & $cli plugin add app-info url-launcher } finally { Pop-Location }
$fixture = Join-Path $PSScriptRoot 'browser-app.php'
Copy-Item $fixture "$project/app.php" -Force
$env:SURFACE_APP_ID = 'dev.surfacephp.test.browser'
$env:SURFACE_MACOS_APP_ID = $env:SURFACE_APP_ID
$env:SURFACE_APP_LABEL = 'Browser'
$env:SURFACE_APP_VERSION = '1.2.3'
$env:SURFACE_APP_BUILD = '42'
& $cli build $project $export
$files = @(Get-ChildItem -Path $export -Filter app.php -File -Recurse |
    Where-Object { (Get-FileHash $_.FullName).Hash -eq (Get-FileHash $fixture).Hash })
if ($files.Count -ne 1) { throw 'Wrong application entry' }
if ($IsMacOS) { codesign --verify --deep --strict $export }
Move-Item $sdk "$sdk-moved"
Move-Item $project "$project-moved"
Move-Item $kit "$kit-moved"
try {
    foreach ($name in 'SURFACE_INSTALL_DIR','SURFACE_APP_ID','SURFACE_MACOS_APP_ID','SURFACE_APP_LABEL','SURFACE_APP_VERSION','SURFACE_APP_BUILD') {
        [Environment]::SetEnvironmentVariable($name, $null, 'Process')
    }
    php "$PSScriptRoot/browser.php"
} finally {
    Move-Item "$kit-moved" $kit
}

# Test the SDK just packaged on this disposable runner. Use fresh locations so
# neither a source checkout nor the original installation can mask a missing file.
$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $true
if ($env:RUNNER_ENVIRONMENT -ne 'github-hosted' -or $env:GITHUB_REPOSITORY -cne 'SurfacePHP/surface' -or
    $env:GH_TOKEN -or $env:GITHUB_TOKEN -or !$env:RUNNER_TEMP) { throw 'Isolated public runner required' }
$root = Join-Path $env:RUNNER_TEMP 'standalone'
$kit = Join-Path $root 'kit'
$sdk = Join-Path $root 'sdk'
New-Item -ItemType Directory -Path $root | Out-Null
Copy-Item -LiteralPath 'artifacts/release' -Destination $kit -Recurse
foreach ($name in 'SURFACE_LOCAL_CATALOG', 'SURFACE_PLUGIN_ASSETS', 'SURFACE_PLUGIN_CACHE', 'SURFACE_LOCAL_RELEASE',
        'SURFACE_COMPOSER_PHAR', 'SURFACE_SOURCE_ROOT', 'SURFACE_STUDIO_SOURCE', 'SURFACE_FULL_RUNTIME') {
    [Environment]::SetEnvironmentVariable($name, $null, 'Process')
}
$env:COMPOSER_DISABLE_NETWORK = '1'
$env:COMPOSER_HOME = Join-Path $root 'composer'
if ($IsWindows) {
    & "$kit/install.ps1" -From $kit -Destination $sdk
    $cli = "$sdk/surface.cmd"
} else {
    $env:SURFACE_INSTALL_DIR = $sdk
    sh "$kit/install.sh" --from $kit
    $cli = "$sdk/surface"
}
$env:SURFACE_APP_BUILD = '42'
$env:SURFACE_APP_VERSION = '1.2.3'
$env:SURFACE_APP_LABEL = 'Exported Probe'
$env:SURFACE_MACOS_LABEL = $env:SURFACE_APP_LABEL
$projects = @('info', 'components')
if (!$IsLinux) { $projects += 'operations' }
foreach ($name in $projects) {
    $env:SURFACE_APP_ID = "dev.surfacephp.test.$name"
    $env:SURFACE_MACOS_APP_ID = $env:SURFACE_APP_ID
    $project = Join-Path $root "project-$name"
    $export = Join-Path $root "export-$name"
    if ($IsMacOS) { $export += '.app' }
    $packages = @(php scripts/desktop-operations.php --packages $name)
    $counts = @{info=1; operations=16; components=7}
    if ($packages.Count -ne $counts[$name]) { throw 'Unexpected package selection' }
    & $cli new $project
    Push-Location $project
    try { & $cli plugin add @packages } finally { Pop-Location }
    Copy-Item -LiteralPath "tests/runtime/desktop-$name/app.php" -Destination "$project/app.php" -Force
    # An unrelated file in the project cannot provide the runtime's metadata.
    Set-Content -LiteralPath "$project/app-info.json" -Value '{"name":"Wrong project metadata"}'
    & $cli build $project $export
    Move-Item -LiteralPath $project -Destination "$project-moved"
}
Move-Item -LiteralPath $sdk -Destination "$sdk-moved"
Move-Item -LiteralPath $kit -Destination "$kit-moved"
if ($IsMacOS) {
    foreach ($name in $projects) {
        codesign --verify --deep --strict "$root/export-$name.app"
    }
}
# The executable must use its own metadata and settings, never the build shell's.
$env:SURFACE_APP_BUILD = '999'
$env:SURFACE_APP_VERSION = '9.9.9'
$env:SURFACE_APP_ID = 'dev.surfacephp.wrong'
$env:SURFACE_MACOS_PLUGIN_LIBRARIES = Join-Path $root 'missing'
php scripts/desktop-operations.php --launch
php scripts/rc-desktop.php artifacts

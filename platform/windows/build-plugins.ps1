$ErrorActionPreference = 'Stop'
$root = (Resolve-Path "$PSScriptRoot/../..").Path
$cache = if ($env:SURFACE_PLUGIN_CACHE) { $env:SURFACE_PLUGIN_CACHE } else { "$root/.surface/plugins" }
$destination = Join-Path $cache 'windows/x64'
New-Item -ItemType Directory -Force $destination | Out-Null
$target = 'x86_64-pc-windows-msvc'
foreach ($plugin in Get-ChildItem -Path "$root/plugins","$root/packages" -Directory) {
    $slug = $plugin.Name
    $manifest = if ($slug -eq 'device') { "$($plugin.FullName)/Cargo.toml" } else { "$($plugin.FullName)/native/windows/Cargo.toml" }
    if (-not (Test-Path $manifest)) { continue }
    $targetDir = "$root/.surface/plugin-target/windows"
    cargo build --locked --manifest-path $manifest --target-dir $targetDir --target $target --release
    if ($LASTEXITCODE -ne 0) { throw "Plugin build failed: $slug" }
    $id = $slug.Replace('-', '_')
    Copy-Item "$targetDir/$target/release/surface_plugin_$id.dll" $destination -Force
    Write-Host "Built $destination/surface_plugin_$id.dll"
}

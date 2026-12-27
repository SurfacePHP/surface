# SurfacePHP for Windows x64 · release candidate

Extract the whole ZIP first. Keep this directory in its permanent location:
the installation records its path for local packages and updates. The SDK,
PHP runtime, Studio, 34 plugin packages, Dev Client and 22 companion DLLs are
included. `versions.json` records the source revision and version pins.
This development build has no production Authenticode signature.

[Release notes](docs/release-1.0.0.md) · [Migration](docs/migration-1.0.md) · [Compatibility](docs/compatibility.md)

From the extracted directory in PowerShell, first check every file:

```powershell
$ErrorActionPreference = 'Stop'
Get-Content -LiteralPath .\SHA256SUMS | ForEach-Object {
    $hash, $name = $_ -split '  ', 2
    if ((Get-FileHash -Algorithm SHA256 -LiteralPath $name).Hash -ne $hash) {
        throw "Different file: $name"
    }
}
```

Use a new destination. The installer refuses to overwrite it:

```powershell
$version = (Get-Content .\versions.json -Raw | ConvertFrom-Json).sdk
$base = Join-Path $HOME "SurfacePHP-$version"
$sdk = Join-Path $base 'sdk'
.\install.ps1 -From $PWD.Path -Destination $sdk
$cli = Join-Path $sdk 'surface.cmd'
& $cli --version
& $cli plugin list
$env:SURFACE_STUDIO_DATA = Join-Path $base 'studio'
& $cli studio --no-open
```

Open <http://127.0.0.1:8731/>. Use **New project** and **Run locally**.
Stop Studio with Ctrl+C. Use local builds; the remote build template
requires a separately signed release channel.

To test the [shortcut recorder](examples/nsh-shortcut.php) after stopping
Studio, run `& $cli run .\examples\nsh-shortcut.php` from the extracted
kit. Focus the input, press Ctrl+K and use Backspace to clear it.

## Test portable applications

From the same kit directory, run the following in a disposable Windows
x64 profile. The test needs permission to run local PowerShell scripts.
It checks rejection of damaged archives and catalogs, installation into a
Unicode path, the CLI, Device, SQLite, and DPAPI isolation across restarts.
All values are synthetic. It moves the test SDK before launching the exports.

```powershell
$work = Join-Path $env:TEMP ("Surface-" + [guid]::NewGuid().ToString('N'))
.\checks\windows-kit.ps1 -Release $PWD.Path -Work $work -Runtime
Get-Content (Join-Path $work 'runtime.json')
```

Expect `PASS` and seven successful portable launches. The test leaves
its working directory for inspection. Keep your own SDK and projects
outside this directory.

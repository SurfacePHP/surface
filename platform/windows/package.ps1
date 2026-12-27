param(
    [Parameter(Mandatory)][ValidateSet('msi','msix')][string]$Format,
    [Parameter(Mandatory)][string]$Stage,
    [Parameter(Mandatory)][string]$Output,
    [Parameter(Mandatory)][string]$Version
)
$ErrorActionPreference = 'Stop'
$Stage = (Resolve-Path -LiteralPath $Stage).Path
$id = [IO.File]::ReadAllText("$Stage\app-id").Trim()
$label = [IO.File]::ReadAllText("$Stage\app-name").Trim()
$publisher = $env:SURFACE_APP_PUBLISHER
if (!$publisher) { $publisher = $label }
if ($Version -notmatch '^(0|[1-9]\d{0,4})\.(0|[1-9]\d{0,4})\.(0|[1-9]\d{0,4})$' -or
    [version]$Version -gt [version]'65535.65535.65535' -or
    ([version]$Version).Minor -gt 65535 -or ([version]$Version).Build -gt 65535) {
    throw 'Expected numeric SURFACE_APP_VERSION (X.Y.Z, each part <= 65535).'
}
function XmlText([string]$value) {
    if ($Format -eq 'msi' -and $value -match '[$!]\(|[\[\]]') {
        throw 'WiX expressions or MSI substitutions in paths or metadata are unsupported.'
    }
    return [Security.SecurityElement]::Escape($value)
}
$title = XmlText $label
$vendor = XmlText $publisher
if ($Format -eq 'msix') {
    $kit = "${env:ProgramFiles(x86)}\Windows Kits\10\bin"
    $make = Get-ChildItem "$kit\10.*\x64\makeappx.exe" | Sort-Object FullName -Descending | Select-Object -First 1
    if (!$make) { throw 'Install MakeAppx from the Windows 10 or 11 SDK.' }
    $subject = $env:SURFACE_MSIX_PUBLISHER
    if (!$subject) { $subject = "CN=$publisher" }
    Add-Type -AssemblyName System.Drawing
    $icon = [Drawing.SystemIcons]::Application
    if (Test-Path -LiteralPath "$Stage\app.ico") { $icon = [Drawing.Icon]::new("$Stage\app.ico", 256, 256) }
    New-Item -ItemType Directory "$Stage\Assets" | Out-Null
    foreach ($size in 44,50,150) {
        $bitmap = [Drawing.Bitmap]::new($size, $size)
        $graphics = [Drawing.Graphics]::FromImage($bitmap)
        try {
            $graphics.DrawIcon($icon, [Drawing.Rectangle]::new(0,0,$size,$size))
            $bitmap.Save("$Stage\Assets\Logo$size.png", [Drawing.Imaging.ImageFormat]::Png)
        } finally {
            $graphics.Dispose()
            $bitmap.Dispose()
        }
    }
    $icon.Dispose()
    $manifest = @"
<Package xmlns="http://schemas.microsoft.com/appx/manifest/foundation/windows10"
 xmlns:uap="http://schemas.microsoft.com/appx/manifest/uap/windows10"
 xmlns:rescap="http://schemas.microsoft.com/appx/manifest/foundation/windows10/restrictedcapabilities"
 IgnorableNamespaces="uap rescap">
 <Identity Name="$id" Publisher="$(XmlText $subject)" Version="$Version.0" ProcessorArchitecture="x64"/>
 <Properties><DisplayName>$title</DisplayName><PublisherDisplayName>$vendor</PublisherDisplayName><Logo>Assets\Logo50.png</Logo></Properties>
 <Dependencies><TargetDeviceFamily Name="Windows.Desktop" MinVersion="10.0.17763.0" MaxVersionTested="10.0.22621.0"/></Dependencies>
 <Resources><Resource Language="en-us"/></Resources>
 <Applications><Application Id="App" Executable="app.exe" EntryPoint="Windows.FullTrustApplication">
  <uap:VisualElements DisplayName="$title" Description="$title" BackgroundColor="transparent"
   Square150x150Logo="Assets\Logo150.png" Square44x44Logo="Assets\Logo44.png"/>
 </Application></Applications>
 <Capabilities><rescap:Capability Name="runFullTrust"/></Capabilities>
</Package>
"@
    [IO.File]::WriteAllText("$Stage\AppxManifest.xml", $manifest)
    & $make.FullName pack /d $Stage /p $Output /h SHA256
    if ($LASTEXITCODE) { throw 'MakeAppx failed.' }
    exit 0
}

if (([version]$Version).Major -gt 255 -or ([version]$Version).Minor -gt 255) {
    throw 'MSI requires major and minor versions <= 255.'
}
$wix = if ($env:WIX) { Join-Path $env:WIX 'bin' } else { "${env:ProgramFiles(x86)}\WiX Toolset v3.14\bin" }
if (!(Test-Path -LiteralPath "$wix\candle.exe")) { throw 'Install WiX Toolset 3.14 and set WIX to its installation directory.' }
# Component identities are independent of the machine, output path, and version.
function StableId([string]$key) {
    $hash = [Security.Cryptography.SHA256]::Create()
    try {
        $bytes = $hash.ComputeHash([Text.Encoding]::UTF8.GetBytes("SurfacePHP:$id/$key".ToLowerInvariant()))
        return [Guid]::new([byte[]]$bytes[0..15]).ToString('D')
    } finally { $hash.Dispose() }
}
function DirectoryContent([string]$folder) {
    $parts = foreach ($entry in Get-ChildItem -LiteralPath $folder -Force) {
        $relative = $entry.FullName.Substring($Stage.Length + 1)
        $guid = StableId "file/$relative"
        $key = $guid.Replace('-', '')
        $name = XmlText $entry.Name
        if ($entry.PSIsContainer) {
            $children = DirectoryContent $entry.FullName
            if (!$children) {
                $children = @"
<Component Id="C$key" Guid="$guid" Win64="yes">
 <CreateFolder/>
 <RegistryValue Root="HKCU" Key="Software\SurfacePHP\Installed\$id" Name="$key" Type="integer" Value="1" KeyPath="yes"/>
</Component>
"@
            }
            "<Directory Id=`"D$key`" Name=`"$name`">$children</Directory>"
        } else {
            $shortcut = ''
            if ($relative -eq 'app.exe') {
                $shortcut = "<Shortcut Id=`"StartMenu`" Directory=`"ProgramMenuFolder`" Name=`"$title`" WorkingDirectory=`"INSTALLDIR`" Target=`"[INSTALLDIR]app.exe`" />"
            }
            @"
<Component Id="C$key" Guid="$guid" Win64="yes">
 <File Id="F$key" Source="$(XmlText $entry.FullName)" Name="$name"/>
 <RegistryValue Root="HKCU" Key="Software\SurfacePHP\Installed\$id" Name="$key" Type="integer" Value="1" KeyPath="yes"/>
 $shortcut
</Component>
"@
        }
    }
    return ($parts -join "`n")
}
$xml = @"
<Wix xmlns="http://schemas.microsoft.com/wix/2006/wi">
 <Product Id="*" UpgradeCode="$(StableId 'upgrade')" Name="$title" Language="1033" Codepage="65001" Version="$Version" Manufacturer="$vendor">
  <Package InstallerVersion="500" Compressed="yes" InstallScope="perUser" Platform="x64"/>
  <MajorUpgrade Schedule="afterInstallInitialize" DowngradeErrorMessage="A newer version is installed."/>
  <MediaTemplate EmbedCab="yes"/>
  <Directory Id="TARGETDIR" Name="SourceDir">
   <Directory Id="ProgramMenuFolder"/>
   <Directory Id="LocalAppDataFolder"><Directory Id="Programs" Name="Programs">
    <Directory Id="INSTALLDIR" Name="$id.msi">$(DirectoryContent $Stage)</Directory>
   </Directory></Directory>
  </Directory>
  <Feature Id="Application" Level="1"><ComponentGroupRef Id="Payload"/></Feature>
 </Product>
</Wix>
"@
$refs = [regex]::Matches($xml, '<Component Id="(C[a-f0-9]+)"') | ForEach-Object { '<ComponentRef Id="' + $_.Groups[1].Value + '"/>' }
$xml = $xml.Replace('<ComponentGroupRef Id="Payload"/>', ($refs -join "`n"))
[IO.File]::WriteAllText("$PWD\setup.wxs", $xml)
& "$wix\candle.exe" -nologo setup.wxs
if ($LASTEXITCODE) { throw 'WiX compilation failed.' }
& "$wix\light.exe" -nologo -sval -out $Output setup.wixobj
if ($LASTEXITCODE) { throw 'WiX linking failed.' }

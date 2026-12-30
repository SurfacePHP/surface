# Linux SDK packages

These x86-64 packages ship the SDK and Studio. Local builds with a pinned
catalog also include the matching Composer archives and native libraries under
`share/surfacephp`. Use `surface plugin list` and `surface plugin add device`
from a new project. For
distributing your own app, use `surface build . --format deb` (or `rpm`,
`pacman`, `flatpak`, `appimage`) instead.

For native exports, set `SURFACE_APP_ID`, `SURFACE_APP_LABEL`,
`SURFACE_APP_VERSION` and `SURFACE_APP_BUILD` before `surface build`.
The launcher reads the ID and the runtime reads `app-info.json` beside
`surface.bin`. Keep these files with the application. A project's own
`app-info.json` stays in `app/` and has no effect on the runtime metadata.

## Install one format

Verify the files in the download directory with `sha256sum -c SHA256SUMS`.
Use the command for your distribution:

```sh
sudo apt install ./surfacephp-*.deb
sudo dnf install ./surfacephp-*.rpm
sudo pacman -U ./surfacephp-bin-*.pkg.tar.zst
```

Run `surface studio` or open **Surface Studio** from the applications menu.
Keep the terminal open while using the dashboard. Stop it with Ctrl+C.
If a previous ZIP installation shadows `/usr/bin/surface`, check `type -a surface`.

### Portable AppImage

```sh
chmod +x ./surfacephp-*.AppImage
./surfacephp-*.AppImage
```

The AppImage opens Studio by default and accepts CLI arguments such as
`--version` and `check ./Demo`. It requires Bash, unzip, coreutils, flock,
GTK 4 and WebKitGTK 6. Without FUSE, set `APPIMAGE_EXTRACT_AND_RUN=1`.

### Flatpak

```sh
flatpak install --user ./surfacephp-*.flatpak
flatpak run dev.surfacephp.Studio//stable studio
```

Requires GNOME Platform 51. The sandbox can access `~/SurfaceProjects` and
its own data. Create or import projects by absolute path there. To grant
another directory for one session, add `--filesystem=/absolute/path` before
the app ID. Host tools such as GitHub CLI, Zenity, Android SDK and signing
tools are not included in the sandbox. Use a native package for those workflows.

## Updates

The launcher checks the embedded ZIP against its manifest before first use,
then extracts it into `$XDG_CACHE_HOME/surfacephp/<sha256>` (normally under
`~/.cache`). Allow around 1 GiB for extraction. Each build has its own cache.
After closing Studio and MCP clients you can remove old cache directories.
Studio data lives separately in `~/.surfacephp/studio` or the Flatpak app's
data directory. Use your package manager or replace the AppImage to update
or roll back. Use the standard ZIP installation for `surface upgrade`.

## Build

Run as an unprivileged user on x86-64 Arch with makepkg, fakeroot, unzip, PHP with ext-zip, rsvg-convert,
nFPM 2.49.2, squashfs-tools, Flatpak and `org.gnome.Platform//51` installed.
Use a verified AppImage type 2 runtime and a freshly assembled SDK release:

```sh
APPIMAGE_RUNTIME=/path/to/runtime-x86_64 bash platform/linux/sdk/build.sh dist/release dist/linux-packages
```

The `aur/` directory contains a PKGBUILD, `.SRCINFO`, launcher, icon and desktop
entry. It references the tagged SDK ZIP, which must be public before the
recipe can be used remotely. The local build supplies the ZIP offline.
For a local catalog, `aur/` includes a checksummed companion ZIP required by
the local recipe. Keep this binary out of the AUR.
Keep packages and recipes private until the coordinated release.

# AppImage and Flatpak

Package a previously built standalone Linux SurfacePHP application (the directory
containing `surface`, `app/`, `lib/`, `sdk/` and the runtime binaries):

```sh
bash platform/linux/appimage-flatpak/package.sh appimage \
    ./todo.surface ./Todo.AppImage org.example.Todo 1.0.0 'Todo'
bash platform/linux/appimage-flatpak/package.sh flatpak \
    ./todo.surface ./Todo.flatpak org.example.Todo 1.0.0 'Todo'
```

The packager does not rebuild the application, overwrite existing output, or
install tools or runtimes. Both formats include the application's desktop
entry and a generic Surface icon.

## AppImage

Install `appimagetool` yourself or download the official executable for your
architecture from <https://github.com/AppImage/appimagetool/releases>, mark it
executable, and set `SURFACE_APPIMAGETOOL=/path/to/appimagetool`. Install
`rsvg-convert` or ImageMagick for the PNG thumbnail. For an offline build,
set `APPIMAGE_RUNTIME` to a verified type 2 runtime for the target architecture.
Without this variable, appimagetool may download the runtime while building.

```sh
./Todo.AppImage --check
./Todo.AppImage
# If FUSE is unavailable:
APPIMAGE_EXTRACT_AND_RUN=1 ./Todo.AppImage
```

The application uses the host's Linux C runtime, system graphics/audio
libraries and drivers. Web Mode also needs GTK 3 and WebKitGTK 4.1. Build the
standalone runtime on the oldest Linux distribution you intend to support;
packaging a binary does not make its glibc or other ABI requirements older.
AppImage has no built-in application sandbox.

## Flatpak

Requires the `flatpak` CLI and a compatible local runtime. The packager selects
the newest installed `org.gnome.Platform` branch. Web Mode also needs
WebKitGTK 4.1. To select a
specific installed branch:

```sh
SURFACE_FLATPAK_RUNTIME=org.gnome.Platform//51 \
    bash platform/linux/appimage-flatpak/package.sh flatpak \
    ./todo.surface ./Todo.flatpak org.example.Todo 1.0.0 'Todo'
flatpak install --user --bundle ./Todo.flatpak
flatpak run org.example.Todo --check
flatpak run org.example.Todo
```

The selected runtime must supply system library versions compatible with the
input binaries. No Flatpak SDK is needed for this packaging-only step; the
runtime is not included in the bundle and must be installed on the destination
machine. The bundle uses the `stable` branch.

Permissions: X11 and Wayland display sockets, shared IPC for X11, PulseAudio
audio, DRI graphics devices, and networking (including the PHP loopback server
for Web Mode). Host filesystem access is not granted. Applications needing
other desktop or device APIs may need additional sandbox permissions.

Both packages have read-only application files at runtime. Use writable
per-user data locations such as `$XDG_DATA_HOME` (or `$HOME/.local/share` when
unset); Web Mode frameworks must configure their writable cache/storage
directories accordingly. All native runtime resources, including NSH fonts,
must be part of the input bundle and resolvable independently of the build
machine's filesystem.

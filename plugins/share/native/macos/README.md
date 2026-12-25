`bash build.sh /absolute/path/libsurface_plugin_share.dylib` builds the v1 ABI
on macOS 11+; optionally set `SURFACE_MACOS_ARCH`.

`text` returns a request handle and presents the AppKit sharing picker on the
main thread after the PHP call returns, anchored to the active window.
Success indicates presentation, not completion of sharing.

`bash build.sh /absolute/path/libsurface_plugin_files.dylib` builds the v1 ABI
on macOS 11+; optionally set `SURFACE_MACOS_ARCH`.

`pick`, `pickMany` and `open` present the system open panel asynchronously
on the main thread and return null on cancellation. The PHP worker polls
the returned request handle. File reads run on a serial queue: up to 1 MiB
per selection or 64 KiB per streaming read. Close the handle after EOF.
Recognized MIME types and
image/audio/video/text wildcards are supported. A sandboxed app needs the
user-selected read-only file entitlement.

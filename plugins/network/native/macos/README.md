`bash build.sh /absolute/path/libsurface_plugin_network.dylib` builds the v1
ABI on macOS 11+; optionally set `SURFACE_MACOS_ARCH`.

`status` returns a request ID for `poll`. Network.framework supplies the
first path update, including `connected`, `expensive` and the active
transports. `internet`, `validated` and `metered` are unknown (`null`).
No endpoint is contacted. The monitor stops after five seconds without
an update, on completion, or when the host shuts down.

`bash build.sh /absolute/path/libsurface_plugin_location.dylib` builds the v1
ABI on macOS 11+; optionally set `SURFACE_MACOS_ARCH`.

`current` requests one Core Location fix, with a 60-second timeout. Use a signed
application bundle with both location purpose strings and, for App Sandbox,
the location entitlement. Request only after an explicit user action.

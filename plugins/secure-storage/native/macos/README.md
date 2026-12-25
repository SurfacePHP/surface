`bash build.sh /absolute/path/libsurface_plugin_secure_storage.dylib` builds
the v1 ABI on macOS 11+; optionally set `SURFACE_MACOS_ARCH`.

Generic-password Keychain items are scoped by application bundle identifier.
The app must have a bundle identifier and appropriate signing/Keychain access.
Locked or otherwise inaccessible items fail instead of opening authentication UI.
The v1 entry point returns a request handle. Poll on the PHP worker while
the application runs its main loop. Keychain calls use a separate serial queue.

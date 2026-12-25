`bash build.sh /absolute/path/libsurface_plugin_notifications.dylib` builds
the v1 ABI on macOS 11+; optionally set `SURFACE_MACOS_ARCH`.

`show` asynchronously requests authorization and submits an immediate
UserNotifications request. The PHP worker polls a request handle;
authorization denial returns false and scheduling errors deliver an error.
A signed, identified app bundle is required. Foreground banners and sound are
enabled by the plugin's delegate unless the host already has a delegate.
Actual presentation depends on system notification settings.

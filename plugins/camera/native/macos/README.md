`bash build.sh /absolute/path/libsurface_plugin_camera.dylib` builds the v1 ABI
on macOS 11+; optionally set `SURFACE_MACOS_ARCH`.

`isAvailable` checks AVFoundation video capture hardware. `capture` opens
the ImageKit camera sheet after permission, returning a private temporary
JPEG or false on cancellation. Requires NSCameraUsageDescription and, in
App Sandbox, the camera entitlement. Full resolution uses the picker output.
Thumbnails use a maximum edge of 640 pixels. Poll the returned request;
the permission prompt, sheet and encoding share a 240-second deadline.
Shutdown closes the pending sheet and discards any undelivered photo.

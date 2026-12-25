`bash build.sh /absolute/path/libsurface_plugin_permissions.dylib` builds the
v1 ABI on macOS 11+; optionally set `SURFACE_MACOS_ARCH`.

`status` queries camera, microphone and location authorization using native
frameworks. Android permission identifiers for these are accepted as aliases.
`shouldShowRationale` is false because macOS has no corresponding API.
`request` returns an asynchronous handle. Poll it from PHP while AppKit
processes the main queue. The plugin asks only when the current status is
undetermined. Include `NSCameraUsageDescription`, `NSMicrophoneUsageDescription`
or `NSLocationUsageDescription` as appropriate. A prompt expires after 120
seconds. Recheck status after interruption before requesting access again.

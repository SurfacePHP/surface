`bash build.sh /absolute/path/libsurface_plugin_biometrics.dylib` builds the v1
ABI on macOS 11+; optionally set `SURFACE_MACOS_ARCH`.

`isAvailable` checks LocalAuthentication's biometric-only policy. `authenticate`
uses the actual OS biometric prompt and returns a request handle immediately.
The main-thread host polls the handle while LocalAuthentication's callback
completes it. Cancellation returns false; other failures deliver an error.
Only one biometric authentication may be active at a time.

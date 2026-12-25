Desktop fingerprint only. Linux requires fprintd, D-Bus development headers, Zenity and an enrolled finger. Windows requires a reader allowing Windows Biometric Framework system pool access. Show a touch-reader prompt in your UI before authenticate. 30 second timeout. No PIN fallback. Sensor strength varies and is not certified by the plugin; do not rely on this as a hardware-backed security boundary.

Build with `cargo build --release --manifest-path native/windows/Cargo.toml`. Install the library in the SDK plugin cache for this target.

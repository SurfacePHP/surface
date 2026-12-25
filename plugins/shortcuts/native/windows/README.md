Packaged desktop apps: set creates an XDG launcher, Start Menu link or macOS .command under ~/Applications. Requires SDK feat/platform-bridges and unique SURFACE_APP_ID. IDs use up to 64 ASCII letters, digits, _ or -. take reads the process launch once. No taskbar pinning; pin returns false. Treat shortcut IDs as untrusted.

Build with `cargo build --release --manifest-path native/windows/Cargo.toml`. Install the library in the SDK plugin cache for this target.

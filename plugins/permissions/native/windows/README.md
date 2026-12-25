Windows 10 1903+: checks webcam, microphone, location and contacts via AppCapability. Declare the corresponding package capabilities. Request requires an interactive foreground app; some hosts or capabilities require a UI thread and may reject requests.

Build with `cargo build --release --manifest-path native/windows/Cargo.toml`. Install the library in the SDK plugin cache for this target.

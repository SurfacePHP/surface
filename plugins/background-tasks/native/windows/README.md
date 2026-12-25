Desktop: up to 256 one-shot deadlines stored under SURFACE_DATA_DIR or the user data directory keyed by SURFACE_APP_ID. Call drain on resume to consume expired IDs even after restart. Optional best-effort notifications run only while the scheduling process lives. No OS wakeup or background PHP.

Build with `cargo build --release --manifest-path native/windows/Cargo.toml`. Install the library in the SDK plugin cache for this target.

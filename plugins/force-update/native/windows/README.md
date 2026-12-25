Rebuild the desktop plugin for each release with SURFACE_APP_BUILD (positive integer) and SURFACE_UPDATE_URL (HTTPS download page) set at Cargo build time. Install this app-specific binary in the project plugin cache. check compares integer builds; openStore opens the configured page without installing anything.

Build with `cargo build --release --manifest-path native/windows/Cargo.toml`. Install the library in the SDK plugin cache for this target.

Desktop uses btleplug (BlueZ with D-Bus development files on Linux, CoreBluetooth on macOS, WinRT on Windows). Allow Bluetooth access in system settings. On macOS build with NSBluetoothAlwaysUsageDescription. authorize/requestEnable report adapter power; they cannot switch it on. Scan before connecting. connect waits for service discovery, scan results can include cached devices and connectable is unknown. One operation at a time.

Build with `cargo build --release --manifest-path native/windows/Cargo.toml`. Install the library in the SDK plugin cache for this target.

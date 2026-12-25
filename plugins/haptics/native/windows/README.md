Uses Windows VibrationDevice and SimpleHapticsController if the system exposes a supported device and waveform. Many desktop PCs lack compatible hardware; missing or denied hardware may return false or a platform error.

Build with `cargo xwin build --release --target x86_64-pc-windows-msvc`. Windows runtime behavior has not been tested.

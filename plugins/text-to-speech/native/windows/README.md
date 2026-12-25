Linux uses espeak-ng; macOS uses say; Windows uses System.Speech via Windows PowerShell. speak acknowledges launch. isSpeaking reports active playback or engine failure. stop interrupts the current utterance. Install the requested voice first.

Build with `cargo build --release --manifest-path native/windows/Cargo.toml`. Install the library in the SDK plugin cache for this target.

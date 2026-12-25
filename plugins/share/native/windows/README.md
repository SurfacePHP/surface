Linux opens the default email composer via xdg-email with text or attachments. Windows opens a mailto draft for text or a Simple MAPI dialog for attachments (requires a compatible mail client). The user chooses the recipient and confirms sending. No delivery receipt.

Build with `cargo build --release --manifest-path native/windows/Cargo.toml`. Install the library in the SDK plugin cache for this target.

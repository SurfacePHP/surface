Uses the Windows common file dialog. The MIME filter is based on recognized extensions; unsupported specific MIME types return an error. `pickMany` accepts 1–16 documents selected in the same folder. The combined size limit is 1 MiB. Cancellation returns null.

Build with `cargo xwin build --release --target x86_64-pc-windows-msvc`. Windows runtime behavior has not been tested.

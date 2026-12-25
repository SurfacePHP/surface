Uses Windows toast notifications. Requires the host to have a registered application identity; a bare unpackaged executable without notification registration can fail. No notification permission or desktop registration is performed by this DLL.

Build with `cargo xwin build --release --target x86_64-pc-windows-msvc`. Windows runtime behavior has not been tested.

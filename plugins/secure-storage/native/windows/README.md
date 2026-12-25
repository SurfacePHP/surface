Current-user DPAPI encrypts each entry before writing under the current user’s LOCALAPPDATA profile (inherited profile ACLs). Executable path and key hashes isolate app entries and bind DPAPI entropy; moving the executable changes its storage namespace. Writes replace entries atomically. This does not isolate against other processes running as the same Windows user.

Build with `cargo xwin build --release --target x86_64-pc-windows-msvc`. Windows runtime behavior has not been tested.

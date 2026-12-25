# Linux file picker

Uses Zenity for `pick` and `pickMany`, with KDialog as a single-file fallback.
Reads only the selected regular files, with a combined 1 MiB limit. The `file`
utility detects MIME types from the bytes. Restricted requests fail if detection
cannot establish a match. Both calls return an asynchronous request handle.
Cancellation resolves to `null`; the dialog times out after five minutes.

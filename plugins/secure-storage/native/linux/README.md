# Linux secure storage

Uses libsecret and the desktop Secret Service default collection. Build requires libsecret and GLib development libraries; runtime requires their shared libraries and a working Secret Service session. The host must supply an application-specific `SURFACE_APP_ID` or absolute `SURFACE_DATA_DIR`, used as a search namespace with a SHA-256 key digest. The value is held as a password by Secret Service; there is no file or plaintext fallback. Desktop keyring access policies and encryption at rest are controlled by the installed Secret Service provider.

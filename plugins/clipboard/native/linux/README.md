# Linux clipboard

Uses `wl-copy` and `wl-paste` on Wayland, or `xclip` on X11. A running graphical session and the corresponding helper are required. Writes return `true`; reads return UTF-8 text or `null` when Wayland reports no text format. Helper errors reject the request.

/// Called before starting any PHP, GTK or rendering threads.
pub(crate) fn configure_renderer() {
    use std::{env, fs, path::Path};

    if env::var("SURFACE_DISABLE_GPU").as_deref() == Ok("1") {
        let mut disabled = env::var_os("GDK_DISABLE").unwrap_or_default();
        if !disabled.is_empty() {
            disabled.push(",");
        }
        disabled.push("gl,vulkan");
        env::set_var("GDK_DISABLE", disabled);
        env::set_var("GSK_RENDERER", "cairo");
        return;
    }

    // NSH handles a loaded NVIDIA driver. An installed but inactive ICD can
    // also stall Vulkan enumeration, even on a machine running only Mesa.
    if [
        "GSK_RENDERER",
        "VK_DRIVER_FILES",
        "VK_ICD_FILENAMES",
        "VK_LOADER_DRIVERS_SELECT",
        "VK_LOADER_DRIVERS_DISABLE",
        "GDK_DISABLE",
        "DRI_PRIME",
        "__NV_PRIME_RENDER_OFFLOAD",
    ]
    .iter()
    .any(|key| env::var_os(key).is_some())
    {
        return;
    }

    // On a software X server GTK may load two graphics drivers and JIT
    // compile GL shaders just to paint a label. Keep NSH's own GPU views
    // available: they initialize their renderer on demand.
    if env::args_os()
        .nth(1)
        .is_some_and(|arg| !arg.as_encoded_bytes().starts_with(b"--"))
        && local_x11(
            env::var("DISPLAY").ok().as_deref(),
            env::var("GDK_BACKEND").ok().as_deref(),
            env::var_os("WAYLAND_DISPLAY").is_some() || env::var_os("WAYLAND_SOCKET").is_some(),
        )
        && has_direct_rendering() == Some(false)
    {
        env::set_var("GDK_DISABLE", "gl,vulkan");
        env::set_var("GSK_RENDERER", "cairo");
        return;
    }
    if !Path::new("/usr/share/vulkan/icd.d/nvidia_icd.json").is_file()
        || Path::new("/proc/driver/nvidia/version").exists()
        || Path::new("/dev/nvidiactl").exists()
    {
        return;
    }
    let Ok(devices) = fs::read_dir("/sys/class/drm") else {
        return;
    };
    let mut other_gpu = false;
    for device in devices.flatten() {
        let name = device.file_name();
        let Some(number) = name.to_str().and_then(|s| s.strip_prefix("card")) else {
            continue;
        };
        if number.parse::<u32>().is_err() {
            continue;
        }
        let Ok(vendor) = fs::read_to_string(device.path().join("device/vendor")) else {
            return;
        };
        match vendor.trim() {
            "0x10de" => return,
            "0x1002" | "0x8086" => other_gpu = true,
            _ => {}
        }
    }
    if other_gpu {
        // Before the PHP worker and GTK start; affects only this process and its children.
        env::set_var("GSK_RENDERER", "gl");
    }
}

fn local_x11(display: Option<&str>, backend: Option<&str>, wayland: bool) -> bool {
    display.is_some_and(|s| s.starts_with(':'))
        && (backend == Some("x11") || (backend.is_none() && !wayland))
}

fn has_direct_rendering() -> Option<bool> {
    use std::ffi::{c_char, c_int, c_void};
    use std::ptr::{null, null_mut};

    // Query extensions without requesting any device or initializing
    // Xlib. Do not make XCB a required build or runtime dependency on Wayland.
    type Connection = *mut c_void;
    #[repr(C)]
    struct Cookie {
        sequence: u32,
    }
    #[repr(C)]
    struct Reply {
        response_type: u8,
        pad: u8,
        sequence: u16,
        length: u32,
        present: u8,
        major_opcode: u8,
        first_event: u8,
        first_error: u8,
    }
    type Connect = unsafe extern "C" fn(*const c_char, *mut c_int) -> Connection;
    type Disconnect = unsafe extern "C" fn(Connection);
    type Query = unsafe extern "C" fn(Connection, u16, *const c_char) -> Cookie;
    type Read = unsafe extern "C" fn(Connection, Cookie, *mut *mut c_void) -> *mut Reply;
    unsafe extern "C" {
        fn free(ptr: *mut c_void);
    }
    // SAFETY: libxcb's public xcb.h and xproto.h ABI. Resolve all functions
    // before opening the connection. The reply is owned by the caller.
    unsafe {
        let lib = libloading::Library::new("libxcb.so.1").ok()?;
        let connect = lib.get::<Connect>(b"xcb_connect").ok()?;
        let disconnect = lib.get::<Disconnect>(b"xcb_disconnect").ok()?;
        let query = lib.get::<Query>(b"xcb_query_extension").ok()?;
        let read = lib.get::<Read>(b"xcb_query_extension_reply").ok()?;
        let connection = connect(null(), null_mut());
        if connection.is_null() {
            return None;
        }
        // Legacy DRI2 and proprietary GLX displays may also be accelerated.
        let mut present = Some(false);
        for name in [c"DRI3", c"DRI2", c"NV-GLX"] {
            let cookie = query(connection, name.to_bytes().len() as u16, name.as_ptr());
            let reply = read(connection, cookie, null_mut());
            present = reply.as_ref().map(|r| r.present != 0);
            free(reply.cast());
            if present != Some(false) {
                break;
            }
        }
        disconnect(connection);
        present
    }
}

#[cfg(test)]
#[test]
fn only_probe_an_unambiguous_local_x_display() {
    assert!(local_x11(Some(":1.0"), None, false));
    assert!(local_x11(Some(":42"), Some("x11"), true));
    assert!(!local_x11(Some(":0"), None, true));
    assert!(!local_x11(Some(":0"), Some("wayland,x11"), false));
    assert!(!local_x11(Some("localhost:10.0"), Some("x11"), false));
    assert!(!local_x11(None, None, false));
}


#![cfg_attr(target_os = "windows", windows_subsystem = "windows")]

#[cfg(target_os = "windows")]
fn main() {
    if let Err(error) = surface::packaged_windows_main() {
        use std::os::windows::ffi::OsStrExt;

        if std::env::args_os()
            .nth(1)
            .is_some_and(|arg| arg == "--check")
        {
            eprintln!("{error}");
            std::process::exit(1);
        }

        #[link(name = "user32")]
        extern "system" {
            fn MessageBoxW(
                window: *mut std::ffi::c_void,
                text: *const u16,
                caption: *const u16,
                flags: u32,
            ) -> i32;
        }

        let wide = |text: &str| {
            std::ffi::OsStr::new(text)
                .encode_wide()
                .chain(Some(0))
                .collect::<Vec<_>>()
        };
        let text = wide(&error);
        let caption = wide("SurfacePHP");
        unsafe {
            MessageBoxW(std::ptr::null_mut(), text.as_ptr(), caption.as_ptr(), 0x10);
        }
        std::process::exit(1);
    }
}

#[cfg(not(target_os = "windows"))]
fn main() {
    eprintln!("surface-app is the Windows packaged application launcher");
}

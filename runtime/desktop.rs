#[cfg(target_os = "linux")]
mod linux_renderer;

#[cfg(not(target_os = "android"))]
fn main() -> std::process::ExitCode {
    #[cfg(target_os = "linux")]
    linux_renderer::configure_renderer();
    surface::desktop_main()
}

#[cfg(target_os = "android")]
fn main() {}

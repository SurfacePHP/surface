mod abi;

use serde_json::{json, Value};
use std::{
    sync::{
        mpsc::{self, Receiver, TryRecvError},
        Mutex,
    },
    time::Instant,
};
type Reply = Result<Value, String>;
type Pending = Result<tempfile::TempPath, String>;
struct Job {
    id: String,
    start: Instant,
    rx: Receiver<Pending>,
    #[cfg(target_os = "linux")]
    cancel: tokio::sync::oneshot::Sender<()>,
}
static JOB: Mutex<Option<Job>> = Mutex::new(None);

#[no_mangle]
pub extern "C" fn surface_plugin_shutdown() {
    if let Some(job) = JOB.lock().unwrap_or_else(|e| e.into_inner()).take() {
        #[cfg(target_os = "linux")]
        {
            let _ = job.cancel.send(());
            let _ = job.rx.recv_timeout(std::time::Duration::from_secs(2));
        }
        #[cfg(not(target_os = "linux"))]
        drop(job);
    }
}

fn dispatch(op: &str, p: &Value) -> Reply {
    let mut slot = JOB.lock().map_err(|_| "worker unavailable")?;
    if op == "poll" {
        let job = slot
            .as_ref()
            .filter(|j| p["request"] == j.id)
            .ok_or("unknown request")?;
        let result = match job.rx.try_recv() {
            // A cancelled, abandoned or expired request must drop the temporary
            // file instead of publishing an unreachable screenshot.
            Ok(v) => v
                .and_then(|path| path.keep().map_err(|e| e.to_string()))
                .map(|v| json!({"done":true,"value":v})),
            Err(TryRecvError::Empty) if job.start.elapsed().as_secs() < 600 => {
                return Ok(json!({"done":false}))
            }
            _ => Err("worker interrupted or timed out".into()),
        };
        *slot = None;
        return result;
    }
    match op {
        "isProtected" => return Ok(json!(false)),
        "protect" => return Err("screenshot protection unsupported".into()),
        "watchRecording" | "nextRecordingChange" | "stopWatching" => {
            return Err("recording events require Android 15 or iOS".into())
        }
        "capture" => {}
        _ => return Err("unknown operation".into()),
    }
    if slot
        .as_ref()
        .is_some_and(|j| j.start.elapsed().as_secs() < 600)
    {
        return Err("busy".into());
    }
    static NEXT: std::sync::atomic::AtomicU64 = std::sync::atomic::AtomicU64::new(1);
    let id = NEXT
        .fetch_add(1, std::sync::atomic::Ordering::Relaxed)
        .to_string();
    let (tx, rx) = mpsc::channel();
    #[cfg(target_os = "linux")]
    let (cancel, wait) = tokio::sync::oneshot::channel();
    std::thread::Builder::new()
        .spawn(move || {
            let _ = tx.send(
                capture(
                    #[cfg(target_os = "linux")]
                    wait,
                )
                .map_err(|e| e.to_string()),
            );
        })
        .map_err(|_| "cannot spawn worker")?;
    *slot = Some(Job {
        id: id.clone(),
        rx,
        #[cfg(target_os = "linux")]
        cancel,
        start: Instant::now(),
    });
    Ok(json!({"request":id}))
}
type Outcome<T = Value> = Result<T, Box<dyn std::error::Error>>;
use std::path::PathBuf;
fn root() -> Outcome<PathBuf> {
    if let Some(dir) = std::env::var_os("SURFACE_DATA_DIR") {
        return Ok(dir.into());
    }
    let id = std::env::var("SURFACE_APP_ID")?;
    if id.is_empty()
        || id.starts_with('.')
        || !id
            .bytes()
            .all(|c| c.is_ascii_alphanumeric() || b".-_".contains(&c))
    {
        return Err("invalid app ID".into());
    }
    let base = if cfg!(windows) {
        PathBuf::from(std::env::var("APPDATA")?)
    } else if cfg!(target_os = "macos") {
        PathBuf::from(std::env::var("HOME")?).join("Library/Application Support")
    } else {
        std::env::var_os("XDG_DATA_HOME")
            .map(PathBuf::from)
            .unwrap_or(PathBuf::from(std::env::var("HOME")?).join(".local/share"))
    };
    Ok(base.join(id))
}

fn directory() -> Outcome<PathBuf> {
    let path = root()?.join(env!("CARGO_PKG_NAME"));
    if !path.is_absolute() {
        return Err("absolute app data directory required".into());
    }
    std::fs::create_dir_all(&path)?;
    #[cfg(unix)]
    {
        use std::os::unix::fs::PermissionsExt;
        std::fs::set_permissions(&path, std::fs::Permissions::from_mode(0o700))?;
    }
    Ok(path)
}

const MAX_BYTES: u64 = 32 * 1024 * 1024;

fn capture(
    #[cfg(target_os = "linux")] cancel: tokio::sync::oneshot::Receiver<()>,
) -> Outcome<tempfile::TempPath> {
    #[cfg(target_os = "linux")]
    let source = portal(cancel)?;
    let output = tempfile::Builder::new()
        .suffix(".png")
        .tempfile_in(directory()?)?
        .into_temp_path();
    #[cfg(target_os = "linux")]
    {
        use std::{io::Read, os::unix::fs::OpenOptionsExt};
        let source = std::fs::OpenOptions::new()
            .read(true)
            .custom_flags(libc::O_NONBLOCK)
            .open(source)?;
        let metadata = source.metadata()?;
        if !metadata.is_file() || metadata.len() > MAX_BYTES {
            return Err("screenshot is not a regular file or is too large".into());
        }
        // fs::copy would also inherit the portal's potentially public permissions.
        let mut destination = std::fs::OpenOptions::new().write(true).open(&output)?;
        if std::io::copy(&mut source.take(MAX_BYTES + 1), &mut destination)? != metadata.len() {
            return Err("screenshot changed during capture".into());
        }
    }
    #[cfg(target_os = "macos")]
    {
        if !std::process::Command::new("/usr/sbin/screencapture")
            .args(["-i", "-W", "-t", "png"])
            .arg(&output)
            .status()?
            .success()
        {
            return Err("capture cancelled".into());
        }
    }
    #[cfg(windows)]
    {
        let status=std::process::Command::new("powershell.exe").env("SURFACE_CAPTURE",&output).env("SURFACE_PID",std::process::id().to_string()).args(["-NoProfile","-NonInteractive","-Command",r#"
 $ErrorActionPreference='Stop'
 Add-Type -AssemblyName System.Drawing
 Add-Type 'using System; using System.Runtime.InteropServices; public class Screen { [DllImport("user32.dll")] public static extern bool GetWindowRect(IntPtr w, out System.Drawing.Rectangle r); [DllImport("user32.dll")] public static extern bool PrintWindow(IntPtr w,IntPtr d,uint f); }' -ReferencedAssemblies System.Drawing
 $w=(Get-Process -Id $env:SURFACE_PID).MainWindowHandle
 $r=New-Object Drawing.Rectangle
 if($w -eq 0 -or ![Screen]::GetWindowRect($w,[ref]$r)){exit 1}
 $b=New-Object Drawing.Bitmap ($r.Width-$r.X),($r.Height-$r.Y)
 $g=[Drawing.Graphics]::FromImage($b);$dc=$g.GetHdc()
 try {if(![Screen]::PrintWindow($w,$dc,2)){exit 2}} finally {$g.ReleaseHdc($dc);$g.Dispose()}
 $b.Save($env:SURFACE_CAPTURE,[Drawing.Imaging.ImageFormat]::Png);$b.Dispose()
 "#]).status()?;
        if !status.success() {
            return Err("window unavailable".into());
        }
    }
    if std::fs::metadata(&output)?.len() > MAX_BYTES {
        return Err("screenshot too large".into());
    }
    if validate_png(std::fs::File::open(&output)?).is_err() {
        return Err("invalid screenshot".into());
    }
    Ok(output)
}

fn validate_png(file: std::fs::File) -> Outcome<()> {
    let decoder = png::Decoder::new(std::io::BufReader::new(file));
    let mut reader = decoder.read_info()?;
    let n = reader
        .output_buffer_size()
        .filter(|n| *n <= 128 * 1024 * 1024)
        .ok_or("oversized PNG")?;
    let info = reader.info();
    if info.width > 16384 || info.height > 16384 || info.animation_control.is_some() {
        return Err("unsupported screenshot dimensions or animation".into());
    }
    reader.next_frame(&mut vec![0; n])?;
    reader.finish()?;
    Ok(())
}

#[cfg(target_os = "linux")]
fn portal(cancel: tokio::sync::oneshot::Receiver<()>) -> Outcome<PathBuf> {
    // The XDG request is scoped to a fresh bus connection. Closing that
    // connection also cancels a pending picker when the app is torn down.
    tokio::runtime::Builder::new_current_thread().enable_all().build()?.block_on(async {
        use std::time::Duration;
        let bus = tokio::time::timeout(Duration::from_secs(5), zbus::Connection::session()).await??;
        let result = tokio::select! {
            result = screenshot(&bus) => result,
            _ = cancel => Err("capture cancelled".into()),
            _ = tokio::time::sleep(Duration::from_secs(60)) => Err("screenshot request timed out".into()),
        };
        let _ = bus.close().await;
        result
    })
}

#[cfg(target_os = "linux")]
async fn screenshot(bus: &zbus::Connection) -> Outcome<PathBuf> {
    use futures_util::StreamExt;
    use std::collections::HashMap;
    use zbus::{
        zvariant::{OwnedObjectPath, OwnedValue, Value as Variant},
        Proxy,
    };
    const SERVICE: &str = "org.freedesktop.portal.Desktop";
    const ROOT: &str = "/org/freedesktop/portal/desktop";
    let sender = bus
        .unique_name()
        .ok_or("missing portal sender")?
        .as_str()
        .trim_start_matches(':')
        .replace('.', "_");
    let mut bytes = [0; 16];
    getrandom::fill(&mut bytes).map_err(|_| "cannot create request token")?;
    let token = format!("surface_{:032x}", u128::from_ne_bytes(bytes));
    let path = format!("{ROOT}/request/{sender}/{token}");
    let proxy = Proxy::new(bus, SERVICE, ROOT, "org.freedesktop.portal.Screenshot").await?;
    let request = Proxy::new(
        bus,
        SERVICE,
        path.as_str(),
        "org.freedesktop.portal.Request",
    )
    .await?;
    let mut responses = request.receive_signal("Response").await?;
    let options = HashMap::from([
        ("handle_token", Variant::from(token.as_str())),
        ("interactive", Variant::from(true)),
        ("modal", Variant::from(true)),
    ]);
    let actual: OwnedObjectPath = proxy.call("Screenshot", &("", options)).await?;
    if actual.as_str() != path {
        return Err("unexpected screenshot request".into());
    }
    let answer = responses.next().await.ok_or("screenshot portal closed")?;
    let (status, mut fields): (u32, HashMap<String, OwnedValue>) = answer.body().deserialize()?;
    match status {
        0 => {}
        1 => return Err("capture cancelled".into()),
        _ => return Err("screenshot request denied".into()),
    }
    let uri = String::try_from(fields.remove("uri").ok_or("missing screenshot file")?)?;
    let uri = url::Url::parse(&uri)?;
    if uri.scheme() != "file"
        || uri.host_str().is_some()
        || uri.query().is_some()
        || uri.fragment().is_some()
    {
        return Err("portal returned nonlocal file".into());
    }
    uri.to_file_path()
        .map_err(|_| "portal returned nonlocal file".into())
}

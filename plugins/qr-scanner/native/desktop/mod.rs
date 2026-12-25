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
struct Job {
    id: String,
    start: Instant,
    rx: Receiver<Reply>,
}
static JOB: Mutex<Option<Job>> = Mutex::new(None);
fn dispatch(op: &str, p: &Value) -> Reply {
    let mut slot = JOB.lock().map_err(|_| "worker unavailable")?;
    if op == "poll" {
        let job = slot
            .as_ref()
            .filter(|j| p["request"] == j.id)
            .ok_or("unknown request")?;
        let result = match job.rx.try_recv() {
            Ok(v) => v.map(|v| json!({"done":true,"value":v})),
            Err(TryRecvError::Empty) if job.start.elapsed().as_secs() < 600 => {
                return Ok(json!({"done":false}))
            }
            _ => Err("worker interrupted or timed out".into()),
        };
        *slot = None;
        return result;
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
    let op = op.to_owned();
    let p = p.clone();
    std::thread::Builder::new()
        .spawn(move || {
            let _ = tx.send(perform(&op, &p).map_err(|e| e.to_string()));
        })
        .map_err(|_| "cannot spawn worker")?;
    *slot = Some(Job {
        id: id.clone(),
        rx,
        start: Instant::now(),
    });
    Ok(json!({"request":id}))
}
type Outcome<T = Value> = Result<T, Box<dyn std::error::Error>>;

fn pick() -> Outcome<Option<std::path::PathBuf>> {
    #[cfg(target_os = "linux")]
    let output = {
        use std::os::unix::process::CommandExt;
        let mut dialog = std::process::Command::new("zenity");
        let parent = std::process::id();
        unsafe {
            dialog.pre_exec(move || {
                if libc::prctl(libc::PR_SET_PDEATHSIG, libc::SIGKILL) != 0 {
                    return Err(std::io::Error::last_os_error());
                }
                if libc::getppid() as u32 != parent {
                    return Err(std::io::Error::from_raw_os_error(libc::EINTR));
                }
                Ok(())
            });
        }
        let result = dialog
            .args([
                "--file-selection",
                "--title=Choose an image",
                "--timeout=300",
            ])
            .env("ZENITY_OK", "0")
            .env("ZENITY_CANCEL", "42")
            .env("ZENITY_ESC", "42")
            .env("ZENITY_ERROR", "43")
            .env("ZENITY_TIMEOUT", "44")
            .output()?;
        // GTK diagnostics on stderr are unrelated to the user's decision.
        match result.status.code() {
            Some(42) => return Ok(None),
            Some(44) => return Err("file picker timed out".into()),
            _ => result,
        }
    };
    #[cfg(target_os = "macos")]
    let output = std::process::Command::new("/usr/bin/osascript")
        .args([
            "-e",
            "try\nreturn POSIX path of (choose file)\non error number -128\nreturn \"\"\nend try",
        ])
        .output()?;
    #[cfg(windows)]
    let output=std::process::Command::new("powershell.exe").args(["-NoProfile","-STA","-Command",
        "[Console]::OutputEncoding=[Text.Encoding]::UTF8; Add-Type -AssemblyName System.Windows.Forms; $d=New-Object Windows.Forms.OpenFileDialog; if ($d.ShowDialog() -eq 'OK') { [Console]::Write($d.FileName) }"]).output()?;
    if !output.status.success() {
        return Err("file picker unavailable".into());
    }
    let path = String::from_utf8(output.stdout)?;
    let path = path.strip_suffix('\n').unwrap_or(&path);
    if path.is_empty() {
        return Ok(None);
    }
    let path = std::path::PathBuf::from(path);
    if !path.is_absolute() || !path.is_file() {
        return Err("invalid selection".into());
    }
    Ok(Some(path))
}

fn decode(path: &std::path::Path, all: bool) -> Outcome {
    if path.metadata()?.len() > 24 * 1024 * 1024 {
        return Err("image too large".into());
    }
    let mut reader = image::ImageReader::open(path)?.with_guessed_format()?;
    let mut limits = image::Limits::default();
    limits.max_image_width = Some(6000);
    limits.max_image_height = Some(6000);
    limits.max_alloc = Some(128 * 1024 * 1024);
    reader.limits(limits);
    let image = reader.decode()?.into_luma8();
    let (w, h) = image.dimensions();
    let kind = (!all).then_some(rxing::BarcodeFormat::QR_CODE);
    let code = rxing::helpers::detect_in_luma(image.into_raw(), w, h, kind)
        .map_err(|_| "code not found")?;
    Ok(json!(code.getText()))
}
fn perform(op: &str, p: &Value) -> Outcome {
    if op != "scan" {
        return Err("unknown operation".into());
    }
    let Some(path) = pick()? else {
        return Ok(Value::Null);
    };
    decode(&path, p["includeBarcodes"] == true)
}
#[test]
fn known_qr() {
    let bytes = include_bytes!("code.png");
    let image = image::load_from_memory(bytes).unwrap().into_luma8();
    let (w, h) = image.dimensions();
    let code =
        rxing::helpers::detect_in_luma(image.into_raw(), w, h, Some(rxing::BarcodeFormat::QR_CODE))
            .unwrap();
    assert_eq!(code.getText(), "SurfacePHP");
}

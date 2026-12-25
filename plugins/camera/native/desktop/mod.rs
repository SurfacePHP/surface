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

use std::process::{Command, ExitStatus, Stdio};

fn run(command: &mut Command, seconds: u64) -> Outcome<ExitStatus> {
    use wait_timeout::ChildExt;
    #[cfg(target_os = "linux")]
    {
        use std::os::unix::process::CommandExt;
        let parent = std::process::id();
        // The command must not keep the camera open after the app exits.
        unsafe {
            command.pre_exec(move || {
                if libc::prctl(libc::PR_SET_PDEATHSIG, libc::SIGKILL) != 0 {
                    return Err(std::io::Error::last_os_error());
                }
                if libc::getppid() as u32 != parent {
                    return Err(std::io::Error::from_raw_os_error(libc::EINTR));
                }
                Ok(())
            });
        }
    }
    let mut child = command
        .stdin(Stdio::null())
        .stdout(Stdio::null())
        .stderr(Stdio::null())
        .spawn()?;
    let result = child.wait_timeout(std::time::Duration::from_secs(seconds));
    if let Ok(Some(status)) = result {
        return Ok(status);
    }
    let _ = child.kill();
    let _ = child.wait();
    result?.ok_or("camera helper timeout".into())
}

fn valid_jpeg(path: &std::path::Path) -> bool {
    use zune_jpeg::{zune_core::options::DecoderOptions, JpegDecoder, JpegScale};
    let Ok(file) = std::fs::File::open(path) else {
        return false;
    };
    if !file.metadata().is_ok_and(|m| m.len() <= 32 * 1024 * 1024) {
        return false;
    }
    // Decode the complete stream at reduced resolution to catch malformed
    // and truncated frames without allocating a second full-size image.
    let options = DecoderOptions::default()
        .set_strict_mode(true)
        .set_max_width(8192)
        .set_max_height(8192)
        .jpeg_set_scale(JpegScale::Eighth);
    JpegDecoder::new_with_options(std::io::BufReader::new(file), options)
        .decode()
        .is_ok_and(|pixels| !pixels.is_empty())
}

fn source() -> Option<String> {
    if !run(Command::new("ffmpeg").arg("-version"), 5).is_ok_and(|v| v.success()) {
        return None;
    }
    #[cfg(target_os = "linux")]
    {
        use std::os::unix::fs::FileTypeExt;
        (0..32)
            .map(|n| format!("/dev/video{n}"))
            .find(|f| std::fs::metadata(f).is_ok_and(|m| m.file_type().is_char_device()))
    }
    #[cfg(windows)]
    {
        let output = Command::new("ffmpeg.exe")
            .args([
                "-hide_banner",
                "-list_devices",
                "true",
                "-f",
                "dshow",
                "-i",
                "dummy",
            ])
            .output()
            .ok()?;
        String::from_utf8_lossy(&output.stderr)
            .lines()
            .find_map(|line| {
                let (_, name) = line.strip_suffix(" (video)")?.split_once('"')?;
                Some(format!("video={}", name.strip_suffix('"')?))
            })
    }
}
fn confirm() -> Outcome<bool> {
    #[cfg(target_os = "linux")]
    let status = run(
        Command::new("zenity")
            .env("ZENITY_OK", "0")
            .env("ZENITY_CANCEL", "42")
            .env("ZENITY_ESC", "42")
            .env("ZENITY_ERROR", "43")
            .env("ZENITY_TIMEOUT", "44")
            .args([
                "--question",
                "--timeout=60",
                "--text=Capture one photo using your camera?",
            ]),
        65,
    )?;
    #[cfg(windows)]
    let status = run(Command::new("powershell.exe").args(["-NoProfile","-STA","-Command","$ErrorActionPreference='Stop'; Add-Type -AssemblyName System.Windows.Forms; if ([Windows.Forms.MessageBox]::Show('Capture one photo using your camera?', 'Camera', 'YesNo') -ne 'Yes') { exit 42 }"]), 65)?;
    match status.code() {
        Some(0) => Ok(true),
        Some(42) => Ok(false),
        Some(44) => Err("camera confirmation timed out".into()),
        _ => Err("camera confirmation unavailable".into()),
    }
}
fn perform(op: &str, p: &Value) -> Outcome {
    if op == "isAvailable" {
        return Ok(json!(source().is_some()));
    }
    if op != "capture" {
        return Err("invalid operation".into());
    }
    let device = source().ok_or("camera unavailable")?;
    if !confirm()? {
        return Ok(json!(false));
    }
    let dir = root()?;
    if !dir.is_absolute() {
        return Err("invalid app directory".into());
    }
    std::fs::create_dir_all(&dir)?;
    let file = tempfile::Builder::new()
        .suffix(".jpg")
        .tempfile_in(dir)?
        .into_temp_path();
    let mut c = Command::new("ffmpeg");
    c.args([
        "-hide_banner",
        "-loglevel",
        "error",
        "-nostdin",
        "-y",
        "-f",
        if cfg!(windows) { "dshow" } else { "v4l2" },
        "-i",
        &device,
        "-frames:v",
        "1",
        "-q:v",
        "2",
    ]);
    if p["fullResolution"] != true {
        c.args(["-vf", "scale='min(iw,640)':-2"]);
    }
    if !run(c.arg(&file), 20)?.success() || !valid_jpeg(&file) {
        return Err("capture failed".into());
    }
    Ok(json!(file.keep()?))
}

#[test]
fn bad_frame() {
    let file = tempfile::NamedTempFile::new().unwrap();
    assert!(!valid_jpeg(file.path()));
    std::fs::write(file.path(), b"\xff\xd8\xff\xe0partial").unwrap();
    assert!(!valid_jpeg(file.path()));
}
